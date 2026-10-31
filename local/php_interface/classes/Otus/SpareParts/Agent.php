<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Catalog\Access\Model\UserModel;
use Bitrix\Catalog\Config\State;
use Bitrix\Catalog\Model\Product;
use Bitrix\Catalog\MeasureTable;
use Bitrix\Catalog\ProductTable;
use Bitrix\Crm\Item;
use Bitrix\Crm\Currency;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\File;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;
use Bitrix\Main\GroupTable;
use Bitrix\Main\Web\Json;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * Выполняет порционное обновление остатков и автоматическую закупку при нулевом ответе источника.
 *
 * Состояние каждой позиции сохраняется в Option, чтобы повтор продолжал завершённые этапы.
 * Общая файловая блокировка исключает одновременные проходы этого агента; операции CRM,
 * каталога и уведомлений не объединены общей транзакцией. Источник, выбор получателя
 * и отправитель уведомлений передаются в конструктор для изолированных проверок.
 *
 * @see Settings::load()
 * @see QuantitySource
 */
class Agent
{
    /** @var string Вызов, сохраняемый в штатном расписании агентов Битрикс. */
    public const CALLBACK = '\\Otus\\SpareParts\\Agent::run();';

    /** @var string Пространство Option для состояний обработки товаров. */
    public const OPTION_MODULE = 'otus.spareparts';

    /**
     * Подготавливает агент и подключает необходимые модули Битрикс.
     *
     * @param array<string, mixed> $config Настройки из spare_parts.php.
     * @param QuantitySource $source Источник текущего количества запчастей.
     * @param RecipientSelector $recipients Правило выбора ответственного за закупку.
     * @param PurchaseNotifier $notifier Отправитель уведомления о завершённой закупке.
     *
     * @throws RuntimeException Если необходимый модуль не подключён.
     */
    public function __construct(
        private readonly array $config,
        private readonly QuantitySource $source = new RandomOrgClient(),
        private readonly RecipientSelector $recipients = new RecipientSelector(),
        private readonly PurchaseNotifier $notifier = new PurchaseNotifier(),
    ) {
        Loc::loadMessages(__FILE__);
        Settings::modules();
    }

    /**
     * Выполняет обработку при вызове штатным планировщиком агентов Битрикс.
     *
     * Записывает интервал следующего запуска в глобальный $pPERIOD.
     * Ошибки обработки сохраняет в журнале и назначает повтор через 300 секунд.
     *
     * @return string Строка вызова для сохранения агента в расписании.
     */
    public static function run(): string
    {
        global $pPERIOD;
        $pPERIOD = 300;
        try {
            $pPERIOD = (new self(Settings::load()))->execute()['next_interval'];
        } catch (Throwable $e) {
            self::log('agent', $e->getMessage());
        }
        return self::CALLBACK;
    }

    /**
     * Проверяет настройки, режим каталога и права технического исполнителя.
     *
     * Проверяет поддержку товаров и стадий смарт-процессом, выбранное направление
     * и наличие поля автоматической заявки.
     *
     * @return void
     *
     * @throws RuntimeException Если настройки или права не позволяют выполнить обработку.
     */
    public function validate(): void
    {
        if (State::isEnabledInventoryManagement() || State::isExternalCatalog()) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_INVENTORY'));
        }
        foreach (
            ['entity_type_id', 'execution_user_id', 'buyer_group_id', 'head_group_id',
            'batch_size', 'time_budget_seconds', 'retry_seconds'] as $key
        ) {
            if (!isset($this->config[$key]) || !is_int($this->config[$key]) || $this->config[$key] <= 0) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_SETTING', ['#KEY#' => $key]));
            }
        }
        ProductSelector::validate($this->config['product_ids'] ?? null);
        if (!isset($this->config['category_id']) || !is_int($this->config['category_id']) || $this->config['category_id'] < 0) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_SETTING', ['#KEY#' => 'category_id']));
        }
        foreach (['buyer_group_id', 'head_group_id'] as $key) {
            // Группа «Все пользователи» — системная группа Битрикс, а не группа закупщиков.
            if ($this->config[$key] === 2 || !GroupTable::getCount(['=ID' => $this->config[$key], '=ACTIVE' => 'Y'])) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_SETTING', ['#KEY#' => $key]));
            }
        }
        if (!is_string($this->config['timezone'] ?? null) || !in_array($this->config['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_SETTING', ['#KEY#' => 'timezone']));
        }
        foreach (['draft_stage', 'success_stage', 'automatic_field'] as $key) {
            if (!is_string($this->config[$key] ?? null) || $this->config[$key] === '') {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_SETTING', ['#KEY#' => $key]));
            }
        }
        $actor = $this->config['execution_user_id'];
        if (
            !UserTable::getCount(['=ID' => $actor, '=ACTIVE' => 'Y'])
            || !(new AccessController($actor))->check(ActionDictionary::ACTION_PRODUCT_EDIT)
        ) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_CATALOG_ACCESS'));
        }
        $factory = Container::getInstance()->getFactory($this->config['entity_type_id']);
        if (!$factory || !\CCrmOwnerType::isPossibleDynamicTypeId($this->config['entity_type_id'])
            || !$factory->isStagesEnabled() || !$factory->isLinkWithProductsEnabled()
            || !$factory->getCategory($this->config['category_id'])) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_FACTORY'));
        }
        $draft = $factory->getStageFromCategory($this->config['category_id'], $this->config['draft_stage']);
        $success = $factory->getStageFromCategory($this->config['category_id'], $this->config['success_stage']);
        if (
            !$draft || !$success
            || in_array($draft->getSemantics(), ['S', 'F'], true) || $success->getSemantics() !== 'S'
        ) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_STAGES'));
        }
        $probe = $factory->createItem();
        $probe->setCategoryId($this->config['category_id']);
        $probe->setStageId($this->config['draft_stage']);
        if (!Container::getInstance()->getUserPermissions($actor)->item()->canAddItem($probe)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_CREATE_ACCESS'));
        }
        if (!$probe->hasField($this->config['automatic_field'])) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_AUTO_FIELD'));
        }
        $autoField = \CUserTypeEntity::GetList([], [
            'ENTITY_ID' => $factory->getUserFieldEntityId(), 'FIELD_NAME' => $this->config['automatic_field'],
        ])->Fetch();
        if (!$autoField || $autoField['USER_TYPE_ID'] !== 'boolean' || $autoField['MULTIPLE'] !== 'N') {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_AUTO_FIELD'));
        }
    }

    /**
     * Обрабатывает порцию запчастей с учётом даты, времени выполнения и повторов.
     *
     * Завершённые за текущую дату товары пропускает. Ошибки отдельных операций
     * возвращает в errors; занятая блокировка обозначается признаком busy.
     * Ошибки общей подготовки могут быть переданы вызывающему коду.
     *
     * @return array{
     *     attempted: int,
     *     errors: list<array{product_id: int, message: string}>,
     *     next_interval: int,
     *     date?: string,
     *     busy?: bool
     * } Результат прохода; next_interval задан в секундах, date — в формате Y-m-d.
     *
     * @throws RuntimeException Если проверка настроек или прав не пройдена.
     * @throws \Bitrix\Main\IO\FileOpenException Если не удалось открыть файл блокировки.
     * @throws \Bitrix\Main\ArgumentException Если сохранённое состояние содержит некорректный JSON.
     */
    public function execute(): array
    {
        $this->validate();
        return self::exclusive(function (): array {
            $today = (new DateTimeImmutable('now', new DateTimeZone($this->config['timezone'])))->format('Y-m-d');
            $start = microtime(true);
            $attempted = 0;
            $errors = [];
            $productIds = $this->productIds();
            foreach ($productIds as $id) {
                $row = self::state($this->config['entity_type_id'], $id);
                if (($row['STATE'] ?? '') === 'DONE' && $row['SYNC_DATE'] === $today) {
                    continue;
                }
                if (
                    $attempted >= $this->config['batch_size']
                    || microtime(true) - $start >= $this->config['time_budget_seconds']
                ) {
                    break;
                }
                // Старую начатую закупку завершаем, не подменяя её новым ответом.
                if ($row && $row['SYNC_DATE'] !== $today && in_array($row['STATE'], ['NEW', 'FETCHED'], true)) {
                    if (!$this->findRequest($row)) {
                        $row = [];
                    }
                }
                if (!$row || ($row['SYNC_DATE'] !== $today && $row['STATE'] === 'DONE')) {
                    $row = [
                        'ID' => self::operationId($today, $id), 'SYNC_DATE' => $today,
                        'PRODUCT_ID' => $id, 'ENTITY_TYPE_ID' => $this->config['entity_type_id'],
                        'STATE' => 'NEW', 'RANDOM_QUANTITY' => null, 'ITEM_ID' => 0,
                        'ATTEMPTS' => 0, 'RETRY_AT' => 0,
                    ];
                }
                if (($row['RETRY_AT'] ?? 0) > time()) {
                    continue;
                }
                $attempted++;
                try {
                    $row['ATTEMPTS']++;
                    $row['LAST_ERROR'] = '';
                    $row['RETRY_AT'] = 0;
                    $this->save($row);
                    $this->process($row);
                } catch (Throwable $e) {
                    $row['LAST_ERROR'] = mb_substr($e->getMessage(), 0, 2000);
                    $row['RETRY_AT'] = time() + $this->config['retry_seconds'];
                    $this->save($row);
                    $errors[] = ['product_id' => $id, 'message' => $row['LAST_ERROR']];
                    self::log((string)$id, $row['LAST_ERROR']);
                }
            }
            $unfinished = false;
            foreach ($productIds as $id) {
                $row = self::state($this->config['entity_type_id'], $id);
                if (($row['STATE'] ?? '') !== 'DONE' || $row['SYNC_DATE'] !== $today) {
                    $unfinished = true;
                }
            }
            return [
                'attempted' => $attempted, 'errors' => $errors, 'date' => $today,
                'next_interval' => $unfinished ? $this->config['retry_seconds'] : 86400,
            ];
        }) ?? ['attempted' => 0, 'errors' => [], 'next_interval' => 60, 'busy' => true];
    }

    /**
     * Возвращает актуальный список товаров для прохода или диагностики без изменения остатков.
     *
     * По умолчанию выбирает весь каталог CRM; product_ids ограничивает выборку только явно.
     * Пустой каталог допустим. Права на изменение каждой позиции проверяются при обработке.
     *
     * @return list<int> ID активных товаров и предложений либо заданный список ID.
     */
    public function productIds(): array
    {
        return ProductSelector::ids($this->config['product_ids'] ?? null);
    }

    /**
     * Продолжает обработку одной запчасти с сохранённого этапа.
     *
     * Получает остаток, при нуле оформляет закупку 10 единиц и завершает заявку.
     * Этап APPLIED выполняет только доставку уведомления. После успешных шагов
     * сохраняет состояние через Option; общей транзакции у последовательности нет.
     *
     * @param array<string, mixed> $row Состояние операции, изменяемое по ссылке.
     *
     * @return void
     *
     * @throws RuntimeException Если ответ источника, товар, заявка или результат операции некорректны.
     */
    private function process(array &$row): void
    {
        if ($row['STATE'] === 'APPLIED') {
            $this->notify($row);
            return;
        }
        $product = $this->readProduct((int)$row['PRODUCT_ID']);
        if ($row['STATE'] === 'NEW') {
            $quantity = $this->source->fetch();
            if ($quantity < 0 || $quantity > 10) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_QUANTITY'));
            }
            $row['RANDOM_QUANTITY'] = $quantity;
            $row['STATE'] = 'FETCHED';
            $this->save($row);
        }
        $quantity = $row['RANDOM_QUANTITY'];
        if (!is_int($quantity) || $quantity < 0 || $quantity > 10) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_NO_RESPONSE'));
        }
        if ($quantity > 0) {
            $this->writeQuantity((int)$row['PRODUCT_ID'], $quantity);
            $row['STATE'] = 'DONE';
            $this->save($row);
            return;
        }
        $item = $this->findRequest($row);
        if (!$item) {
            if (!empty($row['ITEM_ID'])) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_REQUEST_MISSING'));
            }
            $this->writeQuantity((int)$row['PRODUCT_ID'], 0);
            $item = $this->createRequest($row, $product, $this->recipients->select($this->config));
        }
        $this->verifyRequest($item, (int)$row['PRODUCT_ID']);
        $row['ITEM_ID'] = (int)$item->getId();
        $row['BUYER_ID'] = (int)$item->getAssignedById();
        $row['EXECUTION_USER_ID'] = $this->config['execution_user_id'];
        $row['PRODUCT_NAME'] = $product['NAME'];
        if ($item->getStageId() !== $this->config['success_stage']) {
            if ($row['STATE'] !== 'STOCKED') {
                $row['STATE'] = 'REQUESTED';
                $this->save($row);
                $this->writeQuantity((int)$row['PRODUCT_ID'], 10);
                $row['STATE'] = 'STOCKED';
                $this->save($row);
            }
            $item->setStageId($this->config['success_stage']);
            $factory = Container::getInstance()->getFactory($this->config['entity_type_id']);
            $this->requireSuccess($factory->getUpdateOperation($item, $this->context())
                ->disableAutomation()->disableBizProc()->launch());
            if ($factory->getItem((int)$item->getId())?->getStageId() !== $this->config['success_stage']) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_STAGE_VERIFY'));
            }
        }
        $row['STATE'] = 'APPLIED';
        $this->save($row);
        $this->notify($row);
    }

    /**
     * Создаёт автозаявку в начальной стадии с одной товарной строкой на 10 единиц.
     *
     * Сохраняет идентификатор операции в XML_ID и назначает выбранного сотрудника.
     * Операция CRM выполняется от технического исполнителя с отключёнными роботами и БП.
     *
     * @param array<string, mixed> $row Состояние операции с ID и датой SYNC_DATE.
     * @param array<string, mixed> $product Данные товара с ID, NAME и MEASURE.
     * @param int $buyerId ID ответственного закупщика или начальника.
     *
     * @return Item Созданная заявка, повторно прочитанная через CRM Factory.
     *
     * @throws RuntimeException Если товарная строка или заявка не сохранена.
     */
    protected function createRequest(array $row, array $product, int $buyerId): Item
    {
        $factory = Container::getInstance()->getFactory($this->config['entity_type_id']);
        $item = $factory->createItem();
        $item->setTitle(mb_substr((string)Loc::getMessage('OTUS_SP_AGENT_TITLE', [
            '#NAME#' => $product['NAME'], '#DATE#' => $row['SYNC_DATE'],
        ]), 0, 255));
        $item->setCategoryId($this->config['category_id']);
        $item->setStageId($this->config['draft_stage']);
        $item->setAssignedById($buyerId);
        $item->setCreatedBy($this->config['execution_user_id']);
        $item->set('XML_ID', 'otus.random.' . $row['ID']);
        $item->set($this->config['automatic_field'], 1);
        $item->setCurrencyId(Currency::getBaseCurrencyId());
        $measure = MeasureTable::getByPrimary((int) $product['MEASURE'])->fetch();
        $this->requireSuccess($item->setProductRowsFromArrays([[
            'PRODUCT_ID' => (int)$product['ID'], 'PRODUCT_NAME' => $product['NAME'], 'QUANTITY' => 10,
            'PRICE' => 0, 'MEASURE_CODE' => (int)($measure['CODE'] ?? 796),
            'MEASURE_NAME' => (string)($measure['SYMBOL_RUS'] ?? Loc::getMessage('OTUS_SP_AGENT_MEASURE')),
        ]]));
        $this->requireSuccess($factory->getAddOperation($item, $this->context())
            ->disableAutomation()->disableBizProc()->launch());
        return $factory->getItem((int)$item->getId());
    }

    /**
     * Находит ранее созданную заявку по XML_ID операции.
     *
     * @param array<string, mixed> $row Состояние операции с ключом ID.
     *
     * @return Item|null Найденная заявка или null, если заявка ещё не создана.
     *
     * @throws RuntimeException Если одному идентификатору соответствуют несколько заявок.
     */
    private function findRequest(array $row): ?Item
    {
        $items = Container::getInstance()->getFactory($this->config['entity_type_id'])->getItems([
            'filter' => ['=XML_ID' => 'otus.random.' . $row['ID']], 'limit' => 2,
        ]);
        if (count($items) > 1) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_DUPLICATE'));
        }
        return $items[0] ?? null;
    }

    /**
     * Проверяет, что найденную автозаявку можно продолжить.
     *
     * Сверяет направление, признак автозаявки, допустимую стадию
     * и единственную товарную строку с нужной запчастью в количестве 10 единиц.
     *
     * @param Item $item Проверяемая заявка смарт-процесса.
     * @param int $productId ID запчасти, для которой оформлена закупка.
     *
     * @return void
     *
     * @throws RuntimeException Если параметры заявки отличаются от ожидаемых.
     */
    private function verifyRequest(Item $item, int $productId): void
    {
        if (
            (int)$item->getCategoryId() !== $this->config['category_id']
            || !(int)$item->get($this->config['automatic_field']) || count($item->getProductRows()) !== 1
            || !in_array($item->getStageId(), [$this->config['draft_stage'], $this->config['success_stage']], true)
        ) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_ROWS_CHANGED'));
        }
        foreach ($item->getProductRows() as $line) {
            if ((int)$line->getProductId() !== $productId || (float)$line->getQuantity() !== 10.0) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_ROWS_CHANGED'));
            }
        }
    }

    /**
     * Формирует контекст операций CRM от имени технического исполнителя.
     *
     * @return Context Контекст с execution_user_id и областью выполнения автоматизации.
     */
    private function context(): Context
    {
        return (new Context())->setUserId($this->config['execution_user_id'])->setScope(Context::SCOPE_AUTOMATION);
    }

    /**
     * Читает данные каталога и элемента инфоблока через API Битрикс.
     *
     * Допускает активный обычный товар или конкретное торговое предложение
     * и проверяет право технического исполнителя на его редактирование.
     *
     * @param int $id ID товара или торгового предложения.
     *
     * @return array<string, mixed> Объединённые поля товара каталога и элемента инфоблока.
     *
     * @throws RuntimeException Если товар отсутствует, не подходит для обработки или недоступен.
     */
    private function readProduct(int $id): array
    {
        $product = ProductTable::getByPrimary($id)->fetch();
        $element = ElementTable::getByPrimary($id)->fetch();
        if (!$product || !$element || $element['ACTIVE'] !== 'Y' || !in_array((int)$product['TYPE'], [1, 4], true)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_PRODUCT_INVALID', ['#ID#' => $id]));
        }
        $actor = $this->config['execution_user_id'];
        if (!UserModel::createFromId($actor)->isAdmin()) {
            $rights = \CIBlock::GetArrayByID((int)$element['IBLOCK_ID'], 'RIGHTS_MODE') === 'E'
                ? \CIBlockElementRights::GetUserOperations($id, $actor)
                : \CIBlockRights::LetterToOperations(\CIBlock::GetPermission((int)$element['IBLOCK_ID'], $actor));
            if (!isset($rights['element_edit'])) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_PRODUCT_ACCESS', ['#ID#' => $id]));
            }
        }
        return $product + $element;
    }

    /**
     * Устанавливает абсолютный остаток товара через API каталога.
     *
     * После записи проверяет количество и сохранение прежнего резерва.
     *
     * @param int $productId ID товара или торгового предложения.
     * @param int $quantity Новое количество: ответ источника или 10 после закупки.
     *
     * @return void
     *
     * @throws RuntimeException Если обновление не выполнено или проверка результата не пройдена.
     */
    protected function writeQuantity(int $productId, int $quantity): void
    {
        Product::clearCacheItem($productId);
        $before = ProductTable::getByPrimary($productId)->fetch();
        $this->requireSuccess(Product::update($productId, ['QUANTITY' => $quantity]));
        $after = ProductTable::getByPrimary($productId)->fetch();
        if (
            (float)$after['QUANTITY'] !== (float)$quantity
            || (float)$after['QUANTITY_RESERVED'] !== (float)$before['QUANTITY_RESERVED']
        ) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_AGENT_STOCK_VERIFY'));
        }
    }

    /**
     * Доставляет уведомление и сохраняет завершение обработки.
     *
     * @param array<string, mixed> $row Состояние завершённой закупки; по ссылке получает NOTIFICATION_ID и STATE=DONE.
     *
     * @return void
     *
     * @throws RuntimeException Если отправитель не смог доставить уведомление.
     */
    private function notify(array &$row): void
    {
        $row['NOTIFICATION_ID'] = $this->notifier->send($row);
        $row['STATE'] = 'DONE';
        $this->save($row);
    }

    /**
     * Формирует устойчивый идентификатор проверки товара за конкретную дату.
     *
     * @param string $day Дата в формате Y-m-d в часовом поясе проекта.
     * @param int $productId ID товара или торгового предложения.
     *
     * @return string SHA-256 от источника, даты и ID товара в шестнадцатеричном виде.
     */
    public static function operationId(string $day, int $productId): string
    {
        return hash('sha256', 'random.org:' . $day . ':' . $productId);
    }

    /**
     * Формирует имя настройки, в которой хранится последнее состояние товара.
     *
     * @param int $entityTypeId ID типа сущности смарт-процесса закупок.
     * @param int $productId ID товара или торгового предложения.
     *
     * @return string Ключ вида product_<entityTypeId>_<productId> для Option.
     */
    public static function optionName(int $entityTypeId, int $productId): string
    {
        return 'product_' . $entityTypeId . '_' . $productId;
    }

    /**
     * Загружает последнее состояние обработки товара из Option.
     *
     * @param int $entityTypeId ID типа сущности смарт-процесса закупок.
     * @param int $productId ID товара или торгового предложения.
     *
     * @return array<string, mixed> Состояние операции или пустой массив при отсутствии записи.
     *
     * @throws \Bitrix\Main\ArgumentException Если сохранённый JSON не удалось разобрать.
     */
    public static function state(int $entityTypeId, int $productId): array
    {
        return Json::decode(Option::get(self::OPTION_MODULE, self::optionName($entityTypeId, $productId), '[]', ''));
    }

    /**
     * Сохраняет состояние товара как JSON через API настроек Битрикс.
     *
     * @param array<string, mixed> $row Состояние операции с ENTITY_TYPE_ID и PRODUCT_ID.
     *
     * @return void
     *
     * @throws \Bitrix\Main\ArgumentException Если состояние не удалось преобразовать в JSON.
     */
    protected function save(array $row): void
    {
        Option::set(
            self::OPTION_MODULE,
            self::optionName((int) $row['ENTITY_TYPE_ID'], (int) $row['PRODUCT_ID']),
            Json::encode($row)
        );
    }

    /**
     * Выполняет операцию под общей файловой блокировкой на одном сервере.
     *
     * Не ожидает освобождения занятого файла. После выполнения или исключения
     * освобождает блокировку и закрывает файл; исключения операции передаёт выше.
     *
     * @template T
     * @param callable(): T $work Операция, которую нельзя выполнять параллельно.
     *
     * @return T|null Результат операции или null, если блокировку получить не удалось.
     *
     * @throws \Bitrix\Main\IO\FileOpenException Если файл блокировки не удалось открыть.
     */
    public static function exclusive(callable $work): mixed
    {
        $path = dirname(__DIR__, 3) . '/var/spare-parts';
        Directory::createDirectory($path);
        $file = new File($path . '/agent.lock');
        $handle = $file->open('c');
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                return $work();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            $file->close();
        }
    }

    /**
     * Записывает ошибку обработки запчастей в системный журнал Битрикс.
     *
     * @param string $id ID товара либо строка agent для общей ошибки запуска.
     * @param string $message Описание ошибки; сохраняются первые 2000 символов.
     *
     * @return void
     */
    private static function log(string $id, string $message): void
    {
        \CEventLog::Add([
            'SEVERITY' => 'ERROR', 'AUDIT_TYPE_ID' => 'OTUS_SPARE_PARTS_SYNC',
            'MODULE_ID' => 'main', 'ITEM_ID' => $id, 'DESCRIPTION' => mb_substr($message, 0, 2000),
        ]);
    }

    /**
     * Преобразует неуспешный результат API Битрикс в исключение.
     *
     * @param \Bitrix\Main\Result $result Результат операции каталога или CRM.
     *
     * @return void
     *
     * @throws RuntimeException Если результат содержит ошибки; сообщения объединяются через точку с запятой.
     */
    private function requireSuccess(\Bitrix\Main\Result $result): void
    {
        if (!$result->isSuccess()) {
            throw new RuntimeException(implode('; ', $result->getErrorMessages()));
        }
    }
}
