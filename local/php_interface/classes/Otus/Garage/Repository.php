<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Crm\Item;
use Bitrix\Crm\Format\Money;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Main\UserTable;
use RuntimeException;

/**
 * Читает и изменяет данные гаража через API CRM в контексте заданного сотрудника.
 *
 * Списки сущностей отбираются с проверкой прав, а сохранение выполняется через операции CRM Factory.
 * Методы формирования данных не добавляют HTML-разметку; экранирование при выводе выполняет интерфейс.
 */
final class Repository
{
    /**
     * Закрепляет пользователя запроса для проверок прав и контекста операций CRM.
     *
     * @param int $userId Положительный ID сотрудника, от имени которого выполняются операции.
     *
     * @throws RuntimeException Если ID пользователя не положительный.
     */
    public function __construct(private readonly int $userId)
    {
        if ($userId <= 0) {
            throw new RuntimeException(Config::message('DENIED'));
        }
    }

    /**
     * Читает одну сущность через фабрику CRM с проверкой права просмотра.
     *
     * @param int $type ID типа сущности CRM.
     * @param int $id ID запрашиваемой записи.
     *
     * @return Item Доступная пользователю сущность.
     *
     * @throws RuntimeException Если запись отсутствует, тип не поддерживается или нет права просмотра.
     */
    public function readable(int $type, int $id): Item
    {
        $factory = Container::getInstance()->getFactory($type);
        $items = $id > 0 && $factory ? $factory->getItemsFilteredByPermissions([
            'filter' => ['=ID' => $id], 'limit' => 1,
        ], $this->userId) : [];
        if (!$items) {
            throw new RuntimeException(Config::message('DENIED'));
        }
        return $items[0];
    }

    /**
     * Возвращает доступный контакт для проверки владельца автомобиля и заголовка истории.
     *
     * @param int $id ID контакта CRM.
     *
     * @return Item Контакт, доступный пользователю репозитория.
     *
     * @throws RuntimeException Если контакт отсутствует или недоступен.
     */
    public function contact(int $id): Item
    {
        return $this->readable(\CCrmOwnerType::Contact, $id);
    }

    /**
     * Соединяет непустые имя, отчество и фамилию контакта через пробел.
     *
     * Значения не экранируются: при выводе строка должна обрабатываться как текст, а не HTML.
     *
     * @param Item $contact Сущность контакта с полями NAME, SECOND_NAME и LAST_NAME.
     *
     * @return string Имя контакта либо пустая строка, если все составляющие отсутствуют.
     */
    public static function contactName(Item $contact): string
    {
        return trim(implode(' ', array_filter([
            $contact->get('NAME'), $contact->get('SECOND_NAME'), $contact->get('LAST_NAME'),
        ], static fn($value) => $value !== null && $value !== '')));
    }

    /**
     * Определяет контакты открытой карточки и выбранный в сделке автомобиль.
     *
     * Положительный dealId имеет приоритет над contactId. В этом случае проверяется доступ к сделке;
     * доступ к каждому её контакту проверяют вызывающие методы при работе с гаражом.
     *
     * @param int $contactId ID контакта для вкладки гаража.
     * @param int $dealId ID сделки для вкладки выбора автомобиля; 0 для карточки контакта.
     *
     * @return array{0: list<int>, 1: int} ID контактов и ID выбранного автомобиля либо 0 при отсутствии выбора.
     *
     * @throws RuntimeException Если карточка недоступна или у сделки нет контактов.
     */
    public function context(int $contactId, int $dealId): array
    {
        if ($dealId > 0) {
            $deal = $this->readable(\CCrmOwnerType::Deal, $dealId);
            $ids = array_values(array_unique(array_map('intval', $deal->getContactIds())));
            if (!$ids) {
                throw new RuntimeException(Config::message('CONTACT_REQUIRED'));
            }
            return [$ids, Config::referenceId($deal->get(Config::DEAL_CAR), Config::typeId())];
        }
        $this->contact($contactId);
        return [[$contactId], 0];
    }

    /**
     * Возвращает до 20 доступных автомобилей контакта или контактов сделки по возрастанию ID.
     *
     * Недоступные контакты сделки исключаются. Курсор по ID позволяет продолжать выборку
     * без смещения строк при добавлении новых записей. Право создания возвращается только для карточки контакта.
     *
     * @param int $contactId ID контакта; 0 при выборе автомобилей по сделке.
     * @param int $dealId ID сделки; 0 для гаража контакта.
     * @param int $after ID последнего показанного автомобиля; 0 для первой страницы.
     *
     * @return array{items: array, next: int|null, selected: int, typeId: int, canAdd: bool}
     *     Машины, курсор следующей страницы, выбранный автомобиль, тип CRM и право создания.
     *
     * @throws RuntimeException Если контекст недоступен, у сделки нет контактов или гараж не установлен.
     */
    public function cars(int $contactId, int $dealId = 0, int $after = 0): array
    {
        [$ids, $selected] = $this->context($contactId, $dealId);
        $allowed = [];
        foreach ($ids as $id) {
            try {
                $this->contact($id);
                $allowed[] = (string)$id;
                $allowed[] = 'C_' . $id;
            } catch (RuntimeException) {
                // Недоступные контакты не раскрываются через список автомобилей сделки.
            }
        }
        $factory = $this->factory();
        $items = $allowed ? $factory->getItemsFilteredByPermissions([
            'filter' => ['@' . Config::OWNER => $allowed, '>ID' => max(0, $after)],
            'order' => ['ID' => 'ASC'], 'limit' => 21,
        ], $this->userId) : [];
        $more = count($items) > 20;
        $items = array_slice($items, 0, 20);
        return [
            'items' => array_map([$this, 'carData'], $items),
            'next' => $more ? end($items)->getId() : null,
            'selected' => $selected, 'typeId' => Config::typeId(),
            'canAdd' => $dealId === 0 && Container::getInstance()->getUserPermissions($this->userId)
                ->checkAddPermissions(Config::typeId()),
        ];
    }

    /**
     * Формирует данные автомобиля для ответа контроллера и вычисляет право редактирования.
     *
     * Сам метод не проверяет право чтения: вызывающий код должен передать уже разрешённую сущность.
     *
     * @param Item $item Сущность автомобиля из смарт-процесса гаража.
     *
     * @return array<string, mixed> id, title, ownerId, canEdit и поля из Config::FIELDS.
     */
    public function carData(Item $item): array
    {
        $result = ['id' => $item->getId(), 'title' => $item->getTitle(),
            'ownerId' => Config::referenceId($item->get(Config::OWNER), \CCrmOwnerType::Contact),
            'canEdit' => Container::getInstance()->getUserPermissions($this->userId)->checkUpdatePermissions(
                Config::typeId(),
                $item->getId(),
                $item->getCategoryId()
            )];
        foreach (Config::FIELDS as $key => $field) {
            $result[$key] = $item->get($field);
        }
        return $result;
    }

    /**
     * Проверяет доступ к автомобилю, его владельцу и принадлежность открытому гаражу или контактам сделки.
     *
     * @param int $id ID автомобиля.
     * @param int $contactId ID контакта открытого гаража; 0 при использовании сделки.
     * @param int $dealId ID сделки, определяющей допустимых владельцев; 0 для карточки контакта.
     *
     * @return Item Проверенная сущность автомобиля.
     *
     * @throws RuntimeException Если контекст недоступен, машина недоступна или принадлежит другому клиенту.
     */
    public function car(int $id, int $contactId, int $dealId = 0): Item
    {
        [$ids] = $this->context($contactId, $dealId);
        $item = $this->readable(Config::typeId(), $id);
        $owner = Config::referenceId($item->get(Config::OWNER), \CCrmOwnerType::Contact);
        if (!in_array($owner, $ids, true)) {
            throw new RuntimeException(Config::message('DENIED'));
        }
        $this->contact($owner);
        return $item;
    }

    /**
     * Создаёт или изменяет автомобиль через операцию CRM с проверкой прав и пользовательских полей.
     *
     * Обрабатывает только ключи Config::FIELDS; неизвестные ключи игнорируются.
     * При обновлении отсутствующие ключи сохраняют прежние значения. Название собирается из марки и модели.
     *
     * @param int $contactId ID владельца-контакта, доступного пользователю.
     * @param int $id ID существующего автомобиля; 0 для создания.
     * @param array<string, mixed> $values Поля brand, model, number, year, color, mileage, externalId.
     *     Значения известных полей должны быть скалярными или null; содержимое проверяет операция CRM.
     *
     * @return array<string, mixed> Публичные данные сохранённого автомобиля из carData().
     *
     * @throws RuntimeException Если нет доступа, поля некорректны или операция CRM завершилась ошибкой.
     *
     * @see ValidateVehicle::process()
     */
    public function save(int $contactId, int $id, array $values): array
    {
        $this->contact($contactId);
        $factory = $this->factory();
        $item = $id ? $this->car($id, $contactId) : $factory->createItem();
        $item->set(Config::OWNER, (string)$contactId);
        foreach (Config::FIELDS as $key => $field) {
            if (array_key_exists($key, $values)) {
                if (!is_scalar($values[$key]) && $values[$key] !== null) {
                    throw new RuntimeException(Config::message('METHOD'));
                }
                $item->set($field, $values[$key]);
            }
        }
        // Базовое обязательное TITLE проверяется CRM до действий beforeSave.
        $item->setTitle(trim(
            (string) $item->get(Config::FIELDS['brand']) . ' ' . (string) $item->get(Config::FIELDS['model'])
        ));
        $context = (new Context())->setUserId($this->userId);
        $operation = $id ? $factory->getUpdateOperation($item, $context) : $factory->getAddOperation($item, $context);
        $result = $operation->launch();
        if (!$result->isSuccess()) {
            throw new RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return $this->carData($item);
    }

    /**
     * Привязывает автомобиль клиента к сделке или снимает существующую привязку через операцию CRM.
     *
     * При сохранении применяются обработчики CRM, включая контроль незакрытых заказов.
     *
     * @param int $dealId ID изменяемой сделки.
     * @param int $carId ID автомобиля одного из контактов сделки; 0 снимает привязку.
     *
     * @return array{selected: int} ID сохранённого автомобиля либо 0 после снятия привязки.
     *
     * @throws RuntimeException Если нет доступа, машина другого клиента или сохранение сделки запрещено.
     */
    public function link(int $dealId, int $carId): array
    {
        $deal = $this->readable(\CCrmOwnerType::Deal, $dealId);
        if ($carId > 0) {
            $this->car($carId, 0, $dealId);
        }
        $deal->set(Config::DEAL_CAR, $carId ? (string)$carId : '');
        $operation = Container::getInstance()->getFactory(\CCrmOwnerType::Deal)->getUpdateOperation(
            $deal,
            (new Context())->setUserId($this->userId)
        );
        $result = $operation->launch();
        if (!$result->isSuccess()) {
            throw new RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return ['selected' => $carId];
    }

    /**
     * Возвращает страницу истории автомобиля, отбирая сделки с учётом прав пользователя.
     *
     * На странице до 20 записей в порядке убывания даты создания и ID. Для каждой сделки
     * возвращаются ссылка, дата, стадия, ответственный и его профиль, сумма с валютой и запчасти.
     * Заголовок окна содержит автомобиль, номер и имя его текущего владельца.
     *
     * @param int $carId ID автомобиля, историю которого нужно получить.
     * @param int $contactId ID контакта открытого гаража; 0 для карточки сделки.
     * @param int $dealId ID сделки для проверки контекста; 0 для карточки контакта.
     * @param int $page Неотрицательный номер страницы, начиная с 0.
     *
     * @return array{title: string, items: array, next: int|null} Заголовок, сделки и следующая страница либо null.
     *
     * @throws RuntimeException Если автомобиль, владелец или контекст недоступны либо машина другого клиента.
     */
    public function history(int $carId, int $contactId, int $dealId = 0, int $page = 0): array
    {
        $car = $this->car($carId, $contactId, $dealId);
        $owner = $this->contact(Config::referenceId($car->get(Config::OWNER), \CCrmOwnerType::Contact));
        $factory = Container::getInstance()->getFactory(\CCrmOwnerType::Deal);
        $items = $factory->getItemsFilteredByPermissions([
            'filter' => ['@' . Config::DEAL_CAR => [
                (string) $carId,
                \CCrmOwnerTypeAbbr::ResolveByTypeID(Config::typeId()) . '_' . $carId,
            ]],
            'order' => ['CREATED_TIME' => 'DESC', 'ID' => 'DESC'],
            'offset' => max(0, $page) * 20, 'limit' => 21,
        ], $this->userId);
        $more = count($items) > 20;
        $items = array_slice($items, 0, 20);
        $ids = array_map(static fn(Item $item) => $item->getId(), $items);
        $users = [];
        $userIds = array_unique(array_filter(array_map(static fn(Item $item) => $item->getAssignedById(), $items)));
        if ($userIds) {
            $rows = UserTable::getList([
                'filter' => ['@ID' => $userIds],
                'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'LOGIN'],
            ]);
            while ($row = $rows->fetch()) {
                $users[(int)$row['ID']] = trim($row['NAME'] . ' ' . $row['LAST_NAME']) ?: $row['LOGIN'];
            }
        }
        $parts = $this->parts($ids);
        $rows = [];
        foreach ($items as $item) {
            $assigned = $item->getAssignedById();
            $rows[] = [
                'id' => $item->getId(), 'title' => $item->getTitle(),
                'url' => '/crm/deal/details/' . $item->getId() . '/',
                'created' => $item->getCreatedTime()?->toString(),
                'stage' => $factory->getStageFromCategory(
                    $item->getCategoryId(),
                    $item->getStageId()
                )?->getName() ?? '',
                'assigned' => $users[$assigned] ?? '',
                'profile' => $assigned > 0 ? '/company/personal/user/' . $assigned . '/' : '',
                'amount' => html_entity_decode(
                    strip_tags(Money::format($item->getOpportunity(), $item->getCurrencyId())),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ),
                'parts' => $parts[$item->getId()] ?? [],
            ];
        }
        return [
            'title' => Config::message('POPUP_TITLE', ['#CAR#' => $car->getTitle(),
                '#NUMBER#' => (string)$car->get(Config::FIELDS['number']), '#CONTACT#' => self::contactName($owner)]),
            'items' => $rows, 'next' => $more ? $page + 1 : null,
        ];
    }

    /**
     * Собирает товарные строки обычных товаров и предложений каталога, исключая услуги и удалённые товары.
     *
     * Права на сделки здесь повторно не проверяются: ID должны поступать из разрешённой выборки history().
     * Строки сохраняют порядок SORT и ID; одинаковые товары не объединяются.
     *
     * @param list<int> $dealIds ID сделок, право просмотра которых уже проверено.
     *
     * @return array<int, list<array{name: string, quantity: float, measure: string|null}>>
     *     Запчасти по ID сделки; сделки без подходящих строк в результат не включаются.
     */
    private function parts(array $dealIds): array
    {
        if (!$dealIds) {
            return [];
        }
        $rows = \Bitrix\Crm\ProductRowTable::getList([
            'filter' => ['=OWNER_TYPE' => 'D', '@OWNER_ID' => $dealIds],
            'select' => ['OWNER_ID', 'PRODUCT_ID', 'PRODUCT_NAME', 'QUANTITY', 'MEASURE_NAME'],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ])->fetchAll();
        $ids = array_unique(array_filter(array_column($rows, 'PRODUCT_ID')));
        $products = $ids ? \Bitrix\Catalog\ProductTable::getList([
            'filter' => ['@ID' => $ids, '@TYPE' => [1, 4]], 'select' => ['ID'],
        ])->fetchAll() : [];
        $allowed = array_fill_keys(array_column($products, 'ID'), true);
        $parts = [];
        foreach ($rows as $row) {
            if (isset($allowed[$row['PRODUCT_ID']])) {
                $parts[(int)$row['OWNER_ID']][] = [
                    'name' => $row['PRODUCT_NAME'], 'quantity' => (float)$row['QUANTITY'],
                    'measure' => $row['MEASURE_NAME'],
                ];
            }
        }
        return $parts;
    }

    /**
     * Получает фабрику установленного смарт-процесса автомобилей из контейнера CRM.
     *
     * @return \Bitrix\Crm\Service\Factory Фабрика типа, заданного в Config::typeId().
     *
     * @throws RuntimeException Если фабрика настроенного типа недоступна.
     */
    private function factory(): \Bitrix\Crm\Service\Factory
    {
        $factory = Container::getInstance()->getFactory(Config::typeId());
        if (!$factory) {
            throw new RuntimeException(Config::message('NOT_INSTALLED'));
        }
        return $factory;
    }
}
