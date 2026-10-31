<?php

declare(strict_types=1);

namespace Otus\Garage\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Application;
use Otus\Garage\Config;
use Otus\Garage\Repository;
use RuntimeException;
use Throwable;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

/**
 * Обрабатывает AJAX-запросы вкладок гаража через штатный роутер Битрикс.
 *
 * Вызывается через BX.ajax.runComponentAction('otus:garage', действие, {mode: 'ajax'}).
 * Проверки прав CRM и принадлежности автомобиля клиенту выполняет Repository.
 */
class OtusGarageAjaxController extends Controller
{
    /**
     * Разрешает только POST-запросы авторизованного пользователя с корректным CSRF-токеном.
     *
     * @return ActionFilter\Base[] Фильтры, выполняемые перед каждым действием контроллера.
     */
    protected function getDefaultPreFilters(): array
    {
        return [
            new ActionFilter\Authentication(),
            new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
            new ActionFilter\Csrf(),
        ];
    }

    /**
     * Возвращает страницу автомобилей контакта или контактов сделки с учётом прав CRM.
     *
     * @param int $contactId ID контакта; 0 при запросе из карточки сделки.
     * @param int $dealId ID сделки; при положительном значении определяет контекст вместо contactId.
     * @param int $after ID последнего загруженного автомобиля; 0 для первой страницы.
     *
     * @return array{items: array, next: int|null, selected: int, typeId: int, canAdd: bool}|null
     *     До 20 автомобилей, курсор следующей страницы, выбранная машина, тип CRM и право создания;
     *     null при ошибке, добавленной в коллекцию ошибок контроллера.
     */
    public function carsAction(int $contactId = 0, int $dealId = 0, int $after = 0): ?array
    {
        return $this->execute(fn(Repository $repo) => $repo->cars(max(0, $contactId), max(0, $dealId), max(0, $after)));
    }

    /**
     * Возвращает страницу доступных сделок выбранного автомобиля.
     *
     * @param int $carId ID автомобиля в смарт-процессе.
     * @param int $contactId ID контакта открытого гаража; 0 при запросе из карточки сделки.
     * @param int $dealId ID сделки, контакты которой определяют доступный гараж; 0 для карточки контакта.
     * @param int $page Номер страницы истории, начиная с 0.
     *
     * @return array{title: string, items: array, next: int|null}|null
     *     Заголовок окна, до 20 доступных сделок и номер следующей страницы;
     *     null при ошибке, добавленной в коллекцию ошибок контроллера.
     */
    public function historyAction(int $carId, int $contactId = 0, int $dealId = 0, int $page = 0): ?array
    {
        return $this->execute(fn(Repository $repo) => $repo->history(
            max(0, $carId),
            max(0, $contactId),
            max(0, $dealId),
            max(0, $page)
        ));
    }

    /**
     * Создаёт или обновляет автомобиль контакта через операцию CRM с проверкой прав и полей.
     *
     * @param int $contactId ID владельца-контакта.
     * @param array<string, mixed> $values Поля brand, model, number, year, color, mileage, externalId.
     *     При обновлении отсутствующие поля сохраняют прежние значения.
     * @param int $carId ID редактируемого автомобиля; 0 для создания нового.
     *
     * @return array<string, mixed>|null Публичные поля сохранённого автомобиля и право редактирования;
     *     null при ошибке, добавленной в коллекцию ошибок контроллера.
     */
    public function saveAction(int $contactId, array $values, int $carId = 0): ?array
    {
        return $this->execute(fn(Repository $repo) => $repo->save(max(0, $contactId), max(0, $carId), $values));
    }

    /**
     * Привязывает автомобиль клиента к сделке через операцию CRM с проверкой прав.
     *
     * @param int $dealId ID изменяемой сделки.
     * @param int $carId ID автомобиля одного из контактов сделки; 0 снимает привязку.
     *
     * @return array{selected: int}|null ID выбранного автомобиля либо 0 после снятия привязки;
     *     null при ошибке, добавленной в коллекцию ошибок контроллера.
     */
    public function linkAction(int $dealId, int $carId = 0): ?array
    {
        return $this->execute(fn(Repository $repo) => $repo->link(max(0, $dealId), max(0, $carId)));
    }

    /**
     * Подключает модули и выполняет действие от текущего пользователя.
     *
     * Сообщения RuntimeException добавляются в ошибки контроллера. Остальные исключения
     * записываются в журнал, а клиент получает общее локализованное сообщение.
     *
     * @param callable(Repository): array $operation Операция с репозиторием текущего пользователя.
     *
     * @return array<string, mixed>|null Результат операции либо null при обработанной ошибке.
     */
    private function execute(callable $operation): ?array
    {
        try {
            foreach (['crm', 'catalog'] as $module) {
                if (!Loader::includeModule($module)) {
                    throw new RuntimeException(Config::message('NOT_INSTALLED'));
                }
            }
            return $operation(new Repository((int)$this->getCurrentUser()->getId()));
        } catch (RuntimeException $error) {
            $this->addError(new Error($error->getMessage()));
        } catch (Throwable $error) {
            Application::getInstance()->getExceptionHandler()->writeToLog($error);
            $this->addError(new Error(Config::message('ERROR')));
        }
        return null;
    }
}
