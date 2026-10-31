<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Im\Model\MessageTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime;
use RuntimeException;
use Throwable;

/**
 * Отправляет ответственному за незакрытый заказ уведомление о заблокированной попытке.
 *
 * Очередь существует в памяти текущего PHP-запроса. Отложенная отправка позволяет уведомлению
 * сохраниться после отката операции CRM. Повторная доставка ограничивается по сделке и получателю.
 *
 * @see OpenOrderGuard::check()
 */
final class OpenOrderNotifier
{
    /**
     * Ожидающие отправки уведомления, сгруппированные по паре «сделка:ответственный».
     *
     * @var array<string, array{0: int, 1: int}> Значение содержит ID сделки и ID её ответственного.
     */
    private static array $pending = [];

    /**
     * @var bool Зарегистрированы ли фоновая задача Битрикс и обработчик завершения текущего PHP-запроса.
     */
    private static bool $scheduled = false;

    /**
     * Откладывает отправку до завершения запроса, чтобы откат создания сделки не удалил уведомление.
     *
     * Повторное добавление той же пары ID заменяет запись в очереди. Обработчики отправки
     * регистрируются один раз: фоновая задача для штатного эпилога и shutdown для вызовов PHP API без него.
     * Этот метод не отправляет сообщение и не подтверждает его доставку.
     *
     * @param int $dealId ID существующей незакрытой сделки, вызвавшей запрет сохранения.
     * @param int $responsibleId ID ответственного за существующую, а не создаваемую сделку.
     *
     * @return void
     *
     * @see self::flush()
     */
    public static function queue(int $dealId, int $responsibleId): void
    {
        self::$pending[$dealId . ':' . $responsibleId] = [$dealId, $responsibleId];
        if (!self::$scheduled) {
            self::$scheduled = true;
            Application::getInstance()->addBackgroundJob([self::class, 'flush']);
            // Обрабатывает также вызовы PHP API без штатного эпилога Битрикс.
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /**
     * Отправляет очередь после завершения операций CRM и записывает ошибки доставки в журнал.
     *
     * Очередь очищается перед отправкой. Ошибка отдельного сообщения не прерывает обработку остальных;
     * неотправленное сообщение автоматически обратно в очередь не помещается.
     * Повторный вызов не отправляет уже обработанные элементы очереди.
     * При ручном вызове операции CRM и их транзакции должны быть завершены.
     *
     * @return void
     *
     * @see self::send()
     */
    public static function flush(): void
    {
        $pending = self::$pending;
        self::$pending = [];
        foreach ($pending as [$dealId, $responsibleId]) {
            try {
                self::send($dealId, $responsibleId);
            } catch (Throwable $error) {
                Application::getInstance()->getExceptionHandler()->writeToLog($error);
            }
        }
    }

    /**
     * Уведомляет владельца существующей сделки; повторные попытки в течение минуты не дублируют сообщение.
     *
     * Ищет недавнее сообщение по NOTIFY_TAG, содержащему ID сделки и ответственного.
     * При отсутствии такого сообщения отправляет системное уведомление через API IM со ссылкой на заказ.
     * Метод выполняет отправку сразу; для обработчиков сохранения следует использовать queue().
     * Актуальность стадии и назначение ответственного проверяются вызывающим кодом.
     *
     * @param int $dealId ID существующей незакрытой сделки.
     * @param int $responsibleId ID ответственного именно за существующую сделку.
     *
     * @return int ID созданного или недавно отправленного уведомления.
     *
     * @throws RuntimeException Если модуль IM недоступен, ответственный не задан или отправка не подтверждена.
     *
     * @see self::queue()
     */
    public static function send(int $dealId, int $responsibleId): int
    {
        if ($responsibleId <= 0 || !Loader::includeModule('im')) {
            throw new RuntimeException(Config::message('OPEN_ORDER_NOTIFY_FAILED'));
        }
        $tag = 'OTUS|GARAGE|OPEN_ORDER|' . $dealId . '|' . $responsibleId;
        $existing = MessageTable::getList([
            'select' => ['ID'],
            'filter' => [
                '=NOTIFY_TAG' => $tag,
                '>DATE_CREATE' => DateTime::createFromTimestamp(time() - 60),
            ],
            'limit' => 1,
        ])->fetch();
        if ($existing) {
            return (int) $existing['ID'];
        }
        $id = (int) \CIMNotify::Add([
            'TO_USER_ID' => $responsibleId,
            'FROM_USER_ID' => 0,
            'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
            'NOTIFY_MODULE' => 'crm',
            'NOTIFY_EVENT' => 'default',
            'NOTIFY_TAG' => $tag,
            'NOTIFY_MESSAGE' => Config::message('OPEN_ORDER_NOTIFICATION', [
                '#ID#' => $dealId,
                '#URL#' => '/crm/deal/details/' . $dealId . '/',
            ]),
        ]);
        if ($id <= 0) {
            throw new RuntimeException(Config::message('OPEN_ORDER_NOTIFY_FAILED'));
        }
        return $id;
    }
}
