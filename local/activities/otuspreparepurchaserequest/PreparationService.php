<?php

namespace Activities\PreparePurchaseRequest;

use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Catalog\ProductTable;
use Bitrix\Crm\Integration\BizProc\Document\Dynamic;
use Bitrix\Crm\Item;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;
use RuntimeException;

/**
 * Проверяет заявку на закупку, фиксирует её состав и переводит на стадию согласования.
 *
 * Состав хранится в служебном поле заявки. Остатки каталога и товарные строки не изменяются.
 **/
class PreparationService
{
    /**
     * Подготавливает текущий документ смарт-процесса или возвращает состав, уже сохранённый этим экземпляром БП.
     *
     * @param array{0:string, 1:string, 2:string} $documentId Модуль, класс провайдера и идентификатор документа
     * Dynamic.
     * @param string $workflowId Идентификатор экземпляра БП, которому принадлежит подготовка.
     * @param int $initiatorId Идентификатор сотрудника, запустившего заявку.
     * @param int $approverId Идентификатор выбранного согласующего.
     * @param int $executionUserId Идентификатор пользователя, с правами которого сохраняется заявка.
     * @param string $draftStageId Код стадии, с которой разрешена первая подготовка.
     * @param string $waitingStageId Код стадии ожидания согласования в том же направлении.
     * @param string $rejectionReasonField Код поля причины отказа для очистки; пустая строка отключает очистку.
     * @return array{SnapshotId:string, SnapshotJson:string, SnapshotHash:string,
     *     ProductsText:string, EntityTypeId:int, ItemId:int} Дополнительные результаты действия подготовки.
     * @throws RuntimeException При некорректных данных, конфликте обработки или ошибке сохранения.
     **/
    public function prepare(
        array $documentId,
        string $workflowId,
        int $initiatorId,
        int $approverId,
        int $executionUserId,
        string $draftStageId,
        string $waitingStageId,
        string $rejectionReasonField = ''
    ): array {
        Loc::loadMessages(__FILE__);
        $this->loadModules();
        [$entityTypeId, $itemId] = $this->parseDocumentId($documentId);

        if (
            $workflowId === ''
            || strlen($workflowId) > 64
            || $draftStageId === ''
            || $waitingStageId === ''
            || $draftStageId === $waitingStageId
            || strlen($draftStageId) > 255
            || strlen($waitingStageId) > 255
        ) {
            throw $this->error('OTUS_PREPARE_INVALID_CONFIGURATION');
        }

        $this->validateUsers([$initiatorId, $approverId, $executionUserId]);

        $factory = Container::getInstance()->getFactory($entityTypeId);
        $item = $factory ? $factory->getItem($itemId) : null;
        if (!$factory || !$item) {
            throw $this->error('OTUS_PREPARE_ITEM_NOT_FOUND');
        }
        $this->validateStages($factory, $item, $draftStageId, $waitingStageId);
        $this->validateReasonField($factory, $item, $rejectionReasonField);

        $snapshotId = hash('sha256', $entityTypeId . ':' . $itemId . ':' . $workflowId);
        $expected = [
            'ID' => $snapshotId,
            'WORKFLOW_ID' => $workflowId,
            'DOCUMENT_ID' => $documentId[2],
            'ENTITY_TYPE_ID' => $entityTypeId,
            'ITEM_ID' => $itemId,
            'INITIATOR_ID' => $initiatorId,
            'APPROVER_ID' => $approverId,
            'EXECUTION_USER_ID' => $executionUserId,
            'DRAFT_STAGE_ID' => $draftStageId,
            'WAITING_STAGE_ID' => $waitingStageId,
            'REJECTION_REASON_FIELD' => $rejectionReasonField,
        ];
        $state = RequestStorage::read($item);
        if (!empty($state['accounting'])) {
            throw $this->error('OTUS_PREPARE_ALREADY_ACCOUNTED');
        }
        $existing = $state['snapshot'] ?? [];
        if (($existing['WORKFLOW_ID'] ?? null) === $workflowId) {
            $this->validateExistingSnapshot($existing, $expected, $item);
            return $this->toOutput($existing);
        }
        if ($existing && WorkflowInstanceTable::exists((string)$existing['WORKFLOW_ID'])) {
            throw $this->error('OTUS_PREPARE_ALREADY_PROCESSING');
        }
        if ($item->getStageId() !== $draftStageId) {
            throw $this->error('OTUS_PREPARE_NOT_DRAFT');
        }

        $products = $this->readProducts($item);
        $createdAt = (new DateTime())->format(DATE_ATOM);
        $snapshotJson = Json::encode([
            'version' => 1,
            'snapshotId' => $snapshotId,
            'documentId' => $documentId,
            'entityTypeId' => $entityTypeId,
            'itemId' => $itemId,
            'workflowId' => $workflowId,
            'initiatorId' => $initiatorId,
            'approverId' => $approverId,
            'executionUserId' => $executionUserId,
            'draftStageId' => $draftStageId,
            'waitingStageId' => $waitingStageId,
            'title' => (string)$item->getTitle(),
            'createdAt' => $createdAt,
            'products' => $products,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $record = $expected + [
            'SNAPSHOT_JSON' => $snapshotJson,
            'SNAPSHOT_HASH' => hash('sha256', $snapshotJson),
            'PRODUCTS_TEXT' => $this->formatProducts($products),
            'CREATED_AT' => $createdAt,
        ];
        $this->savePreparation($factory, $item, $record);
        return $this->toOutput($record);
    }

    /**
     * Подключает только модули, используемые действием подготовки заявки.
     *
     * @return void
     * @throws RuntimeException Если один из необходимых модулей недоступен.
     **/
    private function loadModules(): void
    {
        foreach (['crm', 'catalog', 'iblock', 'bizproc'] as $moduleId) {
            if (!Loader::includeModule($moduleId)) {
                throw $this->error('OTUS_PREPARE_MODULE_UNAVAILABLE', ['#MODULE#' => $moduleId]);
            }
        }
    }

    /**
     * Принимает только сохранённый документ смарт-процесса с провайдером Dynamic.
     *
     * @param array{0:string, 1:string, 2:string} $documentId Полный идентификатор документа БП.
     * @return array{0:int, 1:int} Идентификаторы типа смарт-процесса и его элемента.
     * @throws RuntimeException Если документ не является сохранённым элементом смарт-процесса.
     **/
    private function parseDocumentId(array $documentId): array
    {
        if (
            count($documentId) !== 3
            || ($documentId[0] ?? null) !== 'crm'
            || ($documentId[1] ?? null) !== Dynamic::class
            || !is_string($documentId[2] ?? null)
            || !preg_match('/^DYNAMIC_([1-9][0-9]*)_([1-9][0-9]*)$/D', $documentId[2], $matches)
        ) {
            throw $this->error('OTUS_PREPARE_INVALID_DOCUMENT');
        }

        $entityTypeId = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $itemId = filter_var($matches[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$entityTypeId || !$itemId || !\CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)) {
            throw $this->error('OTUS_PREPARE_INVALID_DOCUMENT');
        }

        return [$entityTypeId, $itemId];
    }

    /**
     * Требует существующую активную учётную запись для каждого участника и пользователя выполнения.
     *
     * @param non-empty-list<int> $userIds Идентификаторы проверяемых пользователей; повторения допустимы.
     * @return void
     * @throws RuntimeException Если идентификатор некорректен, пользователь отсутствует или неактивен.
     **/
    private function validateUsers(array $userIds): void
    {
        if (min($userIds) <= 0) {
            throw $this->error('OTUS_PREPARE_INVALID_USER');
        }

        $uniqueIds = array_values(array_unique($userIds));
        $activeCount = UserTable::getCount(['@ID' => $uniqueIds, '=ACTIVE' => 'Y']);
        if ($activeCount !== count($uniqueIds)) {
            throw $this->error('OTUS_PREPARE_INVALID_USER');
        }
    }

    /**
     * Отклоняет финальные стадии и стадии другого направления до их неявной корректировки средствами D7.
     *
     * @param Factory $factory Фабрика смарт-процесса с настройками стадий.
     * @param Item $item Заявка, направление которой определяет допустимые стадии.
     * @param string $draftStageId Код стадии черновика.
     * @param string $waitingStageId Код стадии ожидания согласования.
     * @return void
     * @throws RuntimeException Если стадии отключены либо указанные стадии отсутствуют или являются финальными.
     **/
    private function validateStages(
        Factory $factory,
        Item $item,
        string $draftStageId,
        string $waitingStageId
    ): void {
        if (!$factory->isStagesEnabled()) {
            throw $this->error('OTUS_PREPARE_INVALID_STAGE');
        }

        foreach ([$draftStageId, $waitingStageId] as $stageId) {
            $stage = $factory->getStageFromCategory((int)$item->getCategoryId(), $stageId);
            if (!$stage || PhaseSemantics::isFinal($stage->getSemantics())) {
                throw $this->error('OTUS_PREPARE_INVALID_STAGE');
            }
        }
    }

    /**
     * Разрешает очищать только существующее одиночное строковое пользовательское поле.
     *
     * @param Factory $factory Фабрика для получения описаний пользовательских полей.
     * @param Item $item Заявка, в которой проверяется наличие поля.
     * @param string $fieldName Код поля причины отказа; пустая строка означает, что поле не используется.
     * @return void
     * @throws RuntimeException Если непустой код не соответствует допустимому полю.
     **/
    private function validateReasonField(Factory $factory, Item $item, string $fieldName): void
    {
        if ($fieldName === '') {
            return;
        }

        if (!preg_match('/^UF_[A-Z0-9_]+$/D', $fieldName) || !$item->hasField($fieldName)) {
            throw $this->error('OTUS_PREPARE_INVALID_REASON_FIELD');
        }

        foreach ($factory->getUserFields() as $field) {
            if (($field['FIELD_NAME'] ?? '') === $fieldName) {
                if (($field['USER_TYPE_ID'] ?? '') === 'string' && ($field['MULTIPLE'] ?? 'N') === 'N') {
                    return;
                }
                break;
            }
        }

        throw $this->error('OTUS_PREPARE_INVALID_REASON_FIELD');
    }

    /**
     * Проверяет владельца и совпадение входных параметров перед возвратом ранее сохранённого неизменяемого результата.
     *
     * @param array<string, mixed> $record Сохранённая запись состава, включая SNAPSHOT_JSON и SNAPSHOT_HASH.
     * @param array<string, int|string> $expected Ожидаемые идентификаторы, участники, стадии и поле причины отказа.
     * @param Item $item Заявка для проверки текущей стадии.
     * @return void
     * @throws RuntimeException Если параметры изменились, стадия не соответствует ожидаемой или состав повреждён.
     **/
    private function validateExistingSnapshot(array $record, array $expected, Item $item): void
    {
        foreach ($expected as $name => $value) {
            if ((string)($record[$name] ?? '') !== (string)$value) {
                throw $this->error('OTUS_PREPARE_RETRY_MISMATCH');
            }
        }

        if ($item->getStageId() !== $expected['WAITING_STAGE_ID']) {
            throw $this->error('OTUS_PREPARE_RETRY_STAGE_MISMATCH');
        }

        if (!hash_equals((string)$record['SNAPSHOT_HASH'], hash('sha256', (string)$record['SNAPSHOT_JSON']))) {
            throw $this->error('OTUS_PREPARE_SNAPSHOT_DAMAGED');
        }
    }

    /**
     * Собирает проверенные материальные товары каталога в стабильном порядке товарных строк.
     *
     * @param Item $item Заявка с товарными строками для проверки и фиксации.
     * @return list<array{rowId:int, productId:int, name:string, quantity:float,
     *     measureCode:int, measureName:string}> Проверенные строки, отсортированные по идентификатору строки.
     * @throws RuntimeException Если строк нет, количества некорректны или товары недоступны для учёта.
     **/
    private function readProducts(Item $item): array
    {
        $products = [];
        foreach ($item->getProductRows() ?? [] as $row) {
            $data = $row->toArray();
            $productId = (int)($data['PRODUCT_ID'] ?? 0);
            $rawQuantity = $data['QUANTITY'] ?? null;
            if (
                $productId <= 0
                || !is_numeric($rawQuantity)
                || !is_finite((float)$rawQuantity)
                || (float)$rawQuantity <= 0
            ) {
                throw $this->error('OTUS_PREPARE_INVALID_PRODUCT_ROW');
            }

            $products[] = [
                'rowId' => (int)($data['ID'] ?? 0),
                'productId' => $productId,
                'name' => (string)($data['PRODUCT_NAME'] ?? ''),
                'quantity' => (float)$rawQuantity,
                'measureCode' => (int)($data['MEASURE_CODE'] ?? 0),
                'measureName' => (string)($data['MEASURE_NAME'] ?? ''),
            ];
        }

        if ($products === []) {
            throw $this->error('OTUS_PREPARE_NO_PRODUCTS');
        }

        $productIds = array_values(array_unique(array_column($products, 'productId')));
        $catalogProducts = ProductTable::getList([
            'select' => ['ID'],
            'filter' => [
                '@ID' => $productIds,
                '@TYPE' => [ProductTable::TYPE_PRODUCT, ProductTable::TYPE_OFFER],
            ],
        ])->fetchAll();
        $activeElements = ElementTable::getList([
            'select' => ['ID'],
            'filter' => ['@ID' => $productIds, '=ACTIVE' => 'Y'],
        ])->fetchAll();

        if (count($catalogProducts) !== count($productIds) || count($activeElements) !== count($productIds)) {
            throw $this->error('OTUS_PREPARE_INVALID_CATALOG_PRODUCT');
        }

        usort($products, static fn(array $left, array $right): int => $left['rowId'] <=> $right['rowId']);
        return $products;
    }

    /**
     * Форматирует количества и названия без добавления разметки интерфейса в текст согласования.
     *
     * @param list<array{rowId:int, productId:int, name:string, quantity:float,
     *     measureCode:int, measureName:string}> $products Проверенные товарные строки заявки.
     * @return string Текст для задания согласования, по одной позиции на строку.
     **/
    private function formatProducts(array $products): string
    {
        $lines = [];
        foreach ($products as $product) {
            $name = trim((string)preg_replace('/[\r\n\t]+/u', ' ', $product['name']));
            $measure = trim((string)preg_replace('/[\r\n\t]+/u', ' ', $product['measureName']));
            if ($name === '') {
                $name = (string)Loc::getMessage('OTUS_PREPARE_PRODUCT_FALLBACK', [
                    '#ID#' => $product['productId'],
                ]);
            }
            $lines[] = (string)Loc::getMessage('OTUS_PREPARE_PRODUCT_LINE', [
                '#NAME#' => $name,
                '#QUANTITY#' => (string)$product['quantity'],
                '#MEASURE#' => $measure,
            ]);
        }

        return implode("\n", $lines);
    }

    /**
     * Сохраняет состав, стадию ожидания и очищенную причину отказа одной операцией CRM.
     *
     * @param Factory $factory Фабрика типа смарт-процесса заявки.
     * @param Item $item Заявка, которую нужно передать на согласование.
     * @param array<string, mixed> $record Запись состава с кодами стадии и поля причины отказа, пользователем
     * выполнения.
     * @return void
     * @throws RuntimeException Если сохранение служебных данных или изменение стадии не подтверждено.
     **/
    private function savePreparation(Factory $factory, Item $item, array $record): void
    {
        $item->setStageId($record['WAITING_STAGE_ID']);
        if ($record['REJECTION_REASON_FIELD'] !== '') {
            $item->set($record['REJECTION_REASON_FIELD'], '');
        }
        RequestStorage::save($factory, $item, (int)$record['EXECUTION_USER_ID'], ['snapshot' => $record]);
        $savedItem = $factory->getItem((int)$record['ITEM_ID']);
        if (!$savedItem || $savedItem->getStageId() !== $record['WAITING_STAGE_ID']) {
            throw $this->error('OTUS_PREPARE_STAGE_NOT_CHANGED');
        }
    }
    /**
     * Преобразует поля сохранённой записи в объявленные результаты действия.
     *
     * @param array<string, mixed> $record Проверенная запись зафиксированного состава заявки.
     * @return array{SnapshotId:string, SnapshotJson:string, SnapshotHash:string,
     *     ProductsText:string, EntityTypeId:int, ItemId:int} Результаты для следующих действий БП.
     **/
    private function toOutput(array $record): array
    {
        return [
            'SnapshotId' => (string)$record['ID'],
            'SnapshotJson' => (string)$record['SNAPSHOT_JSON'],
            'SnapshotHash' => (string)$record['SNAPSHOT_HASH'],
            'ProductsText' => (string)$record['PRODUCTS_TEXT'],
            'EntityTypeId' => (int)$record['ENTITY_TYPE_ID'],
            'ItemId' => (int)$record['ITEM_ID'],
        ];
    }

    /**
     * Создаёт локализованную ошибку проверки; технические исключения обрабатываются в классе действия.
     *
     * @param string $messageCode Полный код сообщения из языкового файла сервиса.
     * @param array<string, int|float|string> $replacements Значения для подстановки вместо маркеров сообщения.
     * @return RuntimeException Исключение с текстом для журнала и результата ErrorText.
     **/
    private function error(string $messageCode, array $replacements = []): RuntimeException
    {
        return new RuntimeException((string)Loc::getMessage($messageCode, $replacements));
    }
}
