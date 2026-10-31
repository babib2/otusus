<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\File;
use RuntimeException;

/**
 * Не допускает второй заказ по автомобилю, пока у него есть незакрытая сделка.
 *
 * Используется обработчиками сохранения после проверки доступа к автомобилю и его владельцу.
 * Поиск охватывает все воронки и не ограничивается правами инициатора операции.
 *
 * @see Events::beforeDeal()
 * @see OpenOrderNotifier::queue()
 */
final class OpenOrderGuard
{
    /**
     * Открытые файлы блокировок, удерживаемые до завершения PHP-запроса.
     *
     * @var array<int, File> Ключ — ID автомобиля; значение — файл с удерживаемой блокировкой flock.
     */
    private static array $locks = [];

    /**
     * Проверяет незакрытые сделки и ставит уведомления их ответственным в очередь отправки.
     *
     * Финальными считаются стадии с семантикой SUCCESS или FAILURE. Проверяются обе формы
     * CRM-привязки: числовой ID и ID с префиксом типа. Изменяемая сделка исключается из поиска.
     * Перед чтением захватывается блокировка; она остаётся до завершения запроса и при отказе.
     * Метод не сохраняет сделки и не проверяет права инициатора — это обязанность вызывающего кода.
     *
     * @param int $carId Положительный ID существующего автомобиля, уже проверенного вызывающим кодом.
     * @param int $excludeDealId ID изменяемой сделки, исключаемой из поиска; 0 при создании.
     *
     * @return void При отсутствии конфликта разрешает вызывающему коду продолжить сохранение.
     *
     * @throws RuntimeException Если есть незакрытый заказ или автомобиль сейчас обрабатывает другой запрос.
     * @throws \Bitrix\Main\IO\FileOpenException Если файл блокировки невозможно открыть.
     *
     * @see OpenOrderNotifier::queue() Отправка выполняется после завершения операции CRM.
     */
    public static function check(int $carId, int $excludeDealId = 0): void
    {
        self::lock($carId);
        $factory = Container::getInstance()->getFactory(\CCrmOwnerType::Deal);
        $orders = $factory->getItems([
            'select' => ['ID', 'ASSIGNED_BY_ID'],
            'filter' => [
                '@' . Config::DEAL_CAR => [
                    (string) $carId,
                    \CCrmOwnerTypeAbbr::ResolveByTypeID(Config::typeId()) . '_' . $carId,
                ],
                '!@STAGE_SEMANTIC_ID' => [PhaseSemantics::SUCCESS, PhaseSemantics::FAILURE],
                '!ID' => $excludeDealId,
            ],
            'order' => ['ID' => 'ASC'],
        ]);
        if (!$orders) {
            return;
        }

        foreach ($orders as $order) {
            OpenOrderNotifier::queue($order->getId(), $order->getAssignedById());
        }
        throw new RuntimeException(Config::message('OPEN_ORDER_EXISTS'));
    }

    /**
     * Не позволяет двум PHP-процессам одновременно проверить и сохранить заказы одного автомобиля.
     *
     * Захват неблокирующий: при занятом файле метод сразу выбрасывает исключение.
     * Повторный вызов для того же автомобиля внутри запроса использует уже удерживаемую блокировку.
     * Обработчик завершения запроса закрывает файлы, освобождая блокировки.
     * Файл не удаляется: стабильный inode нужен всем процессам. ОС снимает блокировку при завершении процесса.
     * На нескольких узлах портала каталог var должен находиться на общем хранилище с поддержкой flock.
     *
     * @param int $carId ID проверяемого автомобиля.
     *
     * @return void После возврата блокировка автомобиля удерживается текущим запросом.
     *
     * @throws RuntimeException Если блокировка занята другим запросом.
     * @throws \Bitrix\Main\IO\FileOpenException Если файл блокировки невозможно открыть.
     */
    private static function lock(int $carId): void
    {
        if (isset(self::$locks[$carId])) {
            return;
        }
        $path = dirname(__DIR__, 3) . '/var/garage-orders';
        Directory::createDirectory($path);
        $file = new File($path . '/' . $carId . '.lock');
        if (!flock($file->open('c'), LOCK_EX | LOCK_NB)) {
            $file->close();
            throw new RuntimeException(Config::message('OPEN_ORDER_BUSY'));
        }
        if (!self::$locks) {
            register_shutdown_function(static function (): void {
                foreach (self::$locks as $lockedFile) {
                    $lockedFile->close();
                }
                self::$locks = [];
            });
        }
        self::$locks[$carId] = $file;
    }
}
