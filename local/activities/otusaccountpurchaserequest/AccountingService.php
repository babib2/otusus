<?php

declare(strict_types=1);

namespace Activities\AccountPurchaseRequest;

use Activities\PreparePurchaseRequest\RequestStorage;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Catalog\Access\AccessController;
use Bitrix\Catalog\Access\ActionDictionary;
use Bitrix\Catalog\Access\Model\UserModel;
use Bitrix\Catalog\Config\State;
use Bitrix\Catalog\Model\Product;
use Bitrix\Catalog\ProductTable;
use Bitrix\Crm\Integration\BizProc\Document\Dynamic;
use Bitrix\Crm\Item;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Factory;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;
use RuntimeException;
use Throwable;

/**
 * Увеличивает количество товаров по согласованному снимку в простом режиме учёта каталога.
 * План и результат хранятся в служебном поле заявки.
 * При последовательных запусках повтор продолжает незавершённый учёт без двойного начисления.
 * Уже записанные изменения при частичном сбое не откатываются.
 * Уведомления и финальную стадию устанавливают следующие действия бизнес-процесса.
 **/
class AccountingService
{
    /**
     * Учитывает закупку или возвращает сохранённый результат без повторного увеличения.
     *
     * @param array{0:string, 1:string, 2:string} $documentId Полный идентификатор документа БП: модуль, провайдер
     * и элемент.
     * @param string $workflowId Идентификатор текущего экземпляра бизнес-процесса.
     * @param string $snapshotId Идентификатор состава, возвращённый действием «Подготовить заявку».
     * @param int $executionUserId ID пользователя, от имени которого проверяются права и сохраняются данные заявки.
     * @param array{taskId:int, approverId:int, activityName:string} $proof Подтверждение родительского действия
     * согласования.
     * @param array<string, mixed> $preparedSnapshot Состав из результатов старого БП; используется только при
     * пустом служебном поле.
     * @return array{AlreadyAccounted:bool, ProductsText:string, StockChangesText:string, EntityTypeId:int, ItemId:int}
     * @throws RuntimeException При неверном контексте, данных, согласовании, правах или ошибке учёта и сохранения.
     **/
    public function account(
        array $documentId,
        string $workflowId,
        string $snapshotId,
        int $executionUserId,
        array $proof,
        array $preparedSnapshot = []
    ): array {
        Loc::loadMessages(__FILE__);
        foreach (['crm', 'catalog', 'iblock', 'bizproc'] as $module) {
            if (!Loader::includeModule($module)) {
                throw $this->error('MODULE', ['#MODULE#' => $module]);
            }
        }
        [$entityTypeId, $itemId] = $this->parseDocument($documentId);
        if (
            $workflowId === '' || strlen($workflowId) > 64
            || !preg_match('/^[a-f0-9]{64}$/D', $snapshotId)
            || !hash_equals(hash('sha256', "$entityTypeId:$itemId:$workflowId"), $snapshotId)
            || $executionUserId <= 0
            || !is_int($proof['taskId'] ?? null) || $proof['taskId'] <= 0
            || !is_int($proof['approverId'] ?? null) || $proof['approverId'] <= 0
            || !is_string($proof['activityName'] ?? null)
            || $proof['activityName'] === '' || strlen($proof['activityName']) > 128
        ) {
            throw $this->error('CONTEXT');
        }

        $factory = Container::getInstance()->getFactory($entityTypeId);
        $item = $factory ? $factory->getItem($itemId) : null;
        if (!$item || !$factory->isStagesEnabled()) {
            throw $this->error('ITEM');
        }
        $state = RequestStorage::read($item);
        if ($state === [] && $preparedSnapshot !== []) {
            $state['snapshot'] = $preparedSnapshot;
        }
        $snapshot = $state['snapshot'] ?? [];
        $data = $this->validateSnapshot(
            is_array($snapshot) ? $snapshot : [],
            $documentId,
            $workflowId,
            $snapshotId,
            $executionUserId,
            $proof
        );
        $identity = [
            'ID' => $snapshotId, 'ENTITY_TYPE_ID' => $entityTypeId, 'ITEM_ID' => $itemId,
            'WORKFLOW_ID' => $workflowId, 'DOCUMENT_ID' => $documentId[2],
            'SNAPSHOT_HASH' => $snapshot['SNAPSHOT_HASH'],
            'APPROVER_ID' => $proof['approverId'], 'EXECUTION_USER_ID' => $executionUserId,
            'APPROVAL_TASK_ID' => $proof['taskId'], 'APPROVAL_ACTIVITY' => $proof['activityName'],
        ];
        $products = $this->aggregateProducts($data['products']);
        $existing = $state['accounting'] ?? null;
        $changes = null;
        if ($existing !== null) {
            if (!is_array($existing)) {
                throw $this->error('RECEIPT');
            }
            foreach ($identity as $key => $value) {
                if ((string)($existing[$key] ?? '') !== (string)$value) {
                    throw $this->error('ALREADY_OTHER');
                }
            }
            $changes = $this->readPlan($existing, $products);
            if ($existing['status'] === 'completed') {
                return $this->toOutput($existing, true);
            }
        }

        $this->validateApproval($workflowId, $proof);
        $users = array_values(array_unique([$executionUserId, $proof['approverId']]));
        if (UserTable::getCount(['@ID' => $users, '=ACTIVE' => 'Y']) !== count($users)) {
            throw $this->error('USER');
        }
        if (State::isEnabledInventoryManagement() || State::isExternalCatalog()) {
            throw $this->error('INVENTORY');
        }
        $stage = $factory->getStageFromCategory((int)$item->getCategoryId(), $data['waitingStageId']);
        if (
            !$stage
            || PhaseSemantics::isFinal($stage->getSemantics())
            || $item->getStageId() !== $data['waitingStageId']
        ) {
            throw $this->error('STAGE');
        }
        $permissions = Container::getInstance()->getUserPermissions($executionUserId)->item();
        if (
            !$permissions->canReadItem($item) || !$permissions->canUpdateItem($item)
            || !(new AccessController($executionUserId))->check(ActionDictionary::ACTION_PRODUCT_EDIT)
        ) {
            throw $this->error('ACCESS');
        }
        return $this->apply($factory, $item, $state, $identity, $products, $changes);
    }

    /**
     * Проверяет полный идентификатор сохранённого элемента смарт-процесса.
     *
     * @param array<int, mixed> $documentId Идентификатор документа, переданный средой выполнения БП.
     * @return array{0:int, 1:int} ID типа смарт-процесса и ID его элемента.
     * @throws RuntimeException Если документ не относится к сохранённому элементу смарт-процесса.
     **/
    private function parseDocument(array $documentId): array
    {
        if (
            count($documentId) !== 3 || ($documentId[0] ?? null) !== 'crm'
            || ($documentId[1] ?? null) !== Dynamic::class || !is_string($documentId[2] ?? null)
            || !preg_match('/^DYNAMIC_([1-9][0-9]*)_([1-9][0-9]*)$/D', $documentId[2], $matches)
        ) {
            throw $this->error('DOCUMENT');
        }
        $type = filter_var($matches[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $id = filter_var($matches[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$type || !$id || !\CCrmOwnerType::isPossibleDynamicTypeId($type)) {
            throw $this->error('DOCUMENT');
        }
        return [$type, $id];
    }

    /**
     * Сверяет содержимое и контрольную сумму снимка с документом, экземпляром БП и участниками.
     *
     * @param array<string, mixed> $record Сохранённая запись состава с JSON, контрольной суммой и метаданными.
     * @param array{0:string, 1:string, 2:string} $documentId Полный идентификатор текущего документа.
     * @param string $workflowId Ожидаемый экземпляр бизнес-процесса.
     * @param string $snapshotId Ожидаемый идентификатор сохранённого состава.
     * @param int $userId Ожидаемый пользователь выполнения технических действий.
     * @param array<string, int|string> $proof Данные согласования с ID выбранного согласующего в approverId.
     * @return array<string, mixed> Расшифрованный состав с проверенными метаданными и строками товаров.
     * @throws RuntimeException При повреждении снимка, неподдерживаемом формате или несовпадении контекста.
     **/
    private function validateSnapshot(
        array $record,
        array $documentId,
        string $workflowId,
        string $snapshotId,
        int $userId,
        array $proof
    ): array {
        if (
            !$record || !hash_equals(
                (string) ($record['SNAPSHOT_HASH'] ?? ''),
                hash('sha256', (string) ($record['SNAPSHOT_JSON'] ?? ''))
            )
        ) {
            throw $this->error('SNAPSHOT');
        }
        try {
            $data = Json::decode($record['SNAPSHOT_JSON']);
        } catch (Throwable) {
            throw $this->error('SNAPSHOT');
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['documentId'] ?? null) !== $documentId) {
            throw $this->error('SNAPSHOT');
        }
        [$type, $id] = $this->parseDocument($documentId);
        $expected = [
            'ID' => ['snapshotId', $snapshotId], 'WORKFLOW_ID' => ['workflowId', $workflowId],
            'ENTITY_TYPE_ID' => ['entityTypeId', $type], 'ITEM_ID' => ['itemId', $id],
            'EXECUTION_USER_ID' => ['executionUserId', $userId], 'APPROVER_ID' => ['approverId', $proof['approverId']],
        ];
        foreach ($expected as $column => [$key, $value]) {
            if (($data[$key] ?? null) !== $value || (string)($record[$column] ?? '') !== (string)$value) {
                throw $this->error('CONTEXT');
            }
        }
        if (
            ($record['DOCUMENT_ID'] ?? null) !== $documentId[2]
            || !is_int($data['initiatorId'] ?? null) || $data['initiatorId'] <= 0
            || (int)($record['INITIATOR_ID'] ?? 0) !== $data['initiatorId']
            || !is_string($data['draftStageId'] ?? null) || $data['draftStageId'] === ''
            || !is_string($data['waitingStageId'] ?? null) || $data['waitingStageId'] === ''
            || $data['draftStageId'] === $data['waitingStageId']
            || ($record['DRAFT_STAGE_ID'] ?? null) !== $data['draftStageId']
            || ($record['WAITING_STAGE_ID'] ?? null) !== $data['waitingStageId']
            || !is_array($data['products'] ?? null) || $data['products'] === []
        ) {
            throw $this->error('SNAPSHOT');
        }
        return $data;
    }

    /**
     * Проверяет сохранённое задание и положительный голос единственного выбранного согласующего.
     *
     * @param string $workflowId Экземпляр БП, которому должно принадлежать завершённое задание.
     * @param array<string, int|string> $proof ID задания, имя действия и ID согласующего: taskId, activityName,
     * approverId.
     * @return void
     * @throws RuntimeException Если положительное решение выбранного сотрудника не подтверждено или задание
     * делегировано.
     **/
    private function validateApproval(string $workflowId, array $proof): void
    {
        $task = TaskTable::getByPrimary($proof['taskId'])->fetch();
        $votes = TaskUserTable::getList(['filter' => ['=TASK_ID' => $proof['taskId']]])->fetchAll();
        if (
            !$task || $task['WORKFLOW_ID'] !== $workflowId || $task['ACTIVITY'] !== 'ApproveActivity'
            || $task['ACTIVITY_NAME'] !== $proof['activityName'] || (int)$task['STATUS'] !== \CBPTaskStatus::CompleteYes
            || count($votes) !== 1 || (int)$votes[0]['USER_ID'] !== $proof['approverId']
            || (int)$votes[0]['STATUS'] !== \CBPTaskUserStatus::Yes
            || !in_array((int)$votes[0]['ORIGINAL_USER_ID'], [0, $proof['approverId']], true)
        ) {
            throw $this->error('APPROVAL');
        }
    }

    /**
     * Объединяет одинаковые товары; количество берётся исключительно из сохранённого состава заявки.
     *
     * @param array<array-key, mixed> $rows Товарные строки расшифрованного снимка для проверки и суммирования.
     * @return array<int, array<string, mixed>> Товары по ID с суммарным количеством quantity типа float,
     * упорядоченные по ID.
     * @throws RuntimeException При неверных товарах, количествах, несовместимых единицах или потере точности суммы.
     **/
    private function aggregateProducts(array $rows): array
    {
        $products = [];
        foreach ($rows as $row) {
            if (
                !is_array($row) || !is_int($row['productId'] ?? null) || $row['productId'] <= 0
                || !is_numeric($row['quantity'] ?? null)
                || !is_finite((float) $row['quantity']) || (float) $row['quantity'] <= 0
                || !is_string($row['name'] ?? null)
                || !is_int($row['measureCode'] ?? null) || !is_string($row['measureName'] ?? null)
            ) {
                throw $this->error('PRODUCTS');
            }
            $id = $row['productId'];
            if (!isset($products[$id])) {
                $products[$id] = $row;
                $products[$id]['quantity'] = (float)$row['quantity'];
            } else {
                if ($products[$id]['measureCode'] !== $row['measureCode']) {
                    throw $this->error('MEASURE');
                }
                $products[$id]['quantity'] = $this->addQuantity($products[$id]['quantity'], (float)$row['quantity']);
            }
        }
        ksort($products, SORT_NUMERIC);
        return $products;
    }

    /**
     * Проверяет редактирование элемента каталога от явного пользователя, не меняя глобальную авторизацию.
     *
     * @param array<string, mixed> $element Элемент каталога с полями ID и IBLOCK_ID.
     * @param int $userId ID пользователя, чьи простые или расширенные права инфоблока проверяются.
     * @return void
     * @throws RuntimeException Если у пользователя нет права редактировать элемент каталога.
     **/
    private function validateElementAccess(array $element, int $userId): void
    {
        if (UserModel::createFromId($userId)->isAdmin()) {
            return;
        }
        $iblockId = (int)$element['IBLOCK_ID'];
        $rights = \CIBlock::GetArrayByID($iblockId, 'RIGHTS_MODE') === 'E'
            ? \CIBlockElementRights::GetUserOperations((int)$element['ID'], $userId)
            : \CIBlockRights::LetterToOperations(\CIBlock::GetPermission($iblockId, $userId));
        if (!isset($rights['element_edit'])) {
            throw $this->error('ACCESS');
        }
    }

    /**
     * Проверяет сохранённый план, чтобы повтор мог продолжить только те же согласованные изменения.
     *
     * @param array<string, mixed> $record План или результат учёта из служебного поля заявки.
     * @param array<int, array<string, mixed>> $products Согласованные товары, объединённые по ID.
     * @return array<int, array{productId:int, before:float, quantity:float, after:float, reserved:float,
     * name:string, measureName:string}> План изменений по ID товара.
     * @throws RuntimeException При повреждении плана, расхождении с согласованными товарами или недопустимой
     * точности расчёта.
     **/
    private function readPlan(array $record, array $products): array
    {
        if (
            !in_array($record['status'] ?? null, ['pending', 'completed'], true)
            || !is_string($record['STOCK_CHANGES_JSON'] ?? null)
            || !is_string($record['STOCK_CHANGES_HASH'] ?? null)
            || !hash_equals($record['STOCK_CHANGES_HASH'], hash('sha256', $record['STOCK_CHANGES_JSON']))
            || !is_string($record['PRODUCTS_TEXT'] ?? null) || !is_string($record['STOCK_CHANGES_TEXT'] ?? null)
        ) {
            throw $this->error('RECEIPT');
        }
        try {
            $rows = Json::decode($record['STOCK_CHANGES_JSON']);
        } catch (Throwable) {
            throw $this->error('RECEIPT');
        }
        if (!is_array($rows) || count($rows) !== count($products)) {
            throw $this->error('RECEIPT');
        }
        $changes = [];
        foreach ($rows as $change) {
            if (!is_array($change) || !is_int($change['productId'] ?? null)) {
                throw $this->error('RECEIPT');
            }
            $id = $change['productId'];
            if (!isset($products[$id]) || isset($changes[$id])) {
                throw $this->error('RECEIPT');
            }
            foreach (['before', 'quantity', 'after', 'reserved'] as $field) {
                if (!is_numeric($change[$field] ?? null) || !is_finite((float)$change[$field])) {
                    throw $this->error('RECEIPT');
                }
                $change[$field] = (float)$change[$field];
            }
            if (
                $change['quantity'] !== $products[$id]['quantity']
                || !$this->sameQuantity($change['after'], $this->addQuantity($change['before'], $change['quantity']))
                || ($change['name'] ?? null) !== $products[$id]['name']
                || ($change['measureName'] ?? null) !== $products[$id]['measureName']
            ) {
                throw $this->error('RECEIPT');
            }
            $changes[$id] = $change;
        }
        ksort($changes, SORT_NUMERIC);
        return $changes;
    }

    /**
     * Читает товары и проверяет их доступность, количества и права пользователя.
     *
     * @param list<int> $ids ID всех товаров, участвующих в учёте заявки.
     * @param int $userId ID пользователя для проверки права редактирования элементов каталога.
     * @return array<int, array<string, mixed>> Строки каталога по ID с типом, текущим количеством и резервом.
     * @throws RuntimeException Если товар отсутствует, неактивен, имеет неподдерживаемый тип или недоступен для
     * изменения.
     **/
    private function readProducts(array $ids, int $userId): array
    {
        $catalogRows = ProductTable::getList([
            'select' => ['ID', 'TYPE', 'QUANTITY', 'QUANTITY_RESERVED'],
            'filter' => ['@ID' => $ids], 'order' => ['ID' => 'ASC'],
        ])->fetchAll();
        $elements = ElementTable::getList([
            'select' => ['ID', 'IBLOCK_ID', 'ACTIVE'],
            'filter' => ['@ID' => $ids], 'order' => ['ID' => 'ASC'],
        ])->fetchAll();
        if (count($catalogRows) !== count($ids) || count($elements) !== count($ids)) {
            throw $this->error('PRODUCT_MISSING');
        }
        foreach ($elements as $element) {
            if ($element['ACTIVE'] !== 'Y') {
                throw $this->error('PRODUCT_MISSING');
            }
            $this->validateElementAccess($element, $userId);
        }
        $products = [];
        foreach ($catalogRows as $row) {
            if (
                !in_array((int)$row['TYPE'], [ProductTable::TYPE_PRODUCT, ProductTable::TYPE_OFFER], true)
                || !is_numeric($row['QUANTITY']) || !is_finite((float)$row['QUANTITY'])
                || !is_numeric($row['QUANTITY_RESERVED']) || !is_finite((float)$row['QUANTITY_RESERVED'])
            ) {
                throw $this->error('PRODUCT_MISSING');
            }
            $products[(int)$row['ID']] = $row;
        }
        return $products;
    }

    /**
     * Сохраняет план до изменений и продолжает его после частичного сбоя.
     * Рассчитано на последовательную работу: чужое изменение количества требует проверки вручную.
     *
     * @param Factory $factory Фабрика текущего смарт-процесса для сохранения служебного поля.
     * @param Item $item Заявка, содержащая согласованный состав и, при повторе, незавершённый план.
     * @param array<string, mixed> $state Текущее содержимое служебного поля с секциями snapshot и accounting.
     * @param array<string, int|string> $identity Идентификаторы заявки, состава, экземпляра БП и подтверждённого
     * согласования.
     * @param array<int, array<string, mixed>> $products Согласованные товары с суммарными количествами по ID.
     * @param array<int, array<string, mixed>>|null $changes Проверенный план из readPlan(); null — первый учёт,
     * план ещё нужно создать.
     * @return array<string, bool|int|string> Результаты завершённого учёта в формате account().
     * @throws RuntimeException При конфликте остатков, недостатке прав, ошибке записи товаров или служебных данных.
     **/
    private function apply(
        Factory $factory,
        Item $item,
        array $state,
        array $identity,
        array $products,
        ?array $changes
    ): array {
        $userId = (int)$identity['EXECUTION_USER_ID'];
        $ids = array_keys($products);
        $current = $this->readProducts($ids, $userId);
        if ($changes === null) {
            $changes = [];
            foreach ($products as $id => $product) {
                $before = (float)$current[$id]['QUANTITY'];
                $changes[$id] = [
                    'productId' => $id, 'before' => $before, 'quantity' => $product['quantity'],
                    'after' => $this->addQuantity($before, $product['quantity']),
                    'reserved' => (float)$current[$id]['QUANTITY_RESERVED'], 'name' => $product['name'],
                    'measureName' => $product['measureName'],
                ];
            }
            $json = Json::encode(
                array_values($changes),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
            );
            $state['accounting'] = $identity + [
                'status' => 'pending', 'STOCK_CHANGES_JSON' => $json, 'STOCK_CHANGES_HASH' => hash('sha256', $json),
                'PRODUCTS_TEXT' => (string)$state['snapshot']['PRODUCTS_TEXT'],
                'STOCK_CHANGES_TEXT' => $this->formatChanges($changes), 'CREATED_AT' => date(DATE_ATOM),
            ];
            RequestStorage::save($factory, $item, $userId, $state);
        }

        foreach ($changes as $id => $change) {
            $quantity = (float)$current[$id]['QUANTITY'];
            if (
                (!$this->sameQuantity($quantity, $change['before'])
                    && !$this->sameQuantity($quantity, $change['after']))
                || !$this->sameQuantity((float)$current[$id]['QUANTITY_RESERVED'], $change['reserved'])
            ) {
                throw $this->error('VERIFY');
            }
        }
        foreach ($changes as $id => $change) {
            if ($this->sameQuantity((float)$current[$id]['QUANTITY'], $change['after'])) {
                continue;
            }
            Product::clearCacheItem($id);
            $result = Product::update($id, ['QUANTITY' => $change['after']]);
            if (!$result->isSuccess()) {
                throw $this->error('UPDATE', ['#ID#' => $id, '#ERROR#' => implode('; ', $result->getErrorMessages())]);
            }
        }
        foreach ($this->readProducts($ids, $userId) as $id => $row) {
            if (
                !$this->sameQuantity((float)$row['QUANTITY'], $changes[$id]['after'])
                || !$this->sameQuantity((float)$row['QUANTITY_RESERVED'], $changes[$id]['reserved'])
            ) {
                throw $this->error('VERIFY');
            }
        }
        $state['accounting']['status'] = 'completed';
        RequestStorage::save($factory, $item, $userId, $state);
        return $this->toOutput($state['accounting'], false);
    }

    /**
     * Складывает количества, отклоняя переполнение и потерю точности прироста.
     *
     * @param float $before Исходный остаток или уже накопленная сумма одинаковых товаров.
     * @param float $quantity Положительное количество, которое нужно прибавить.
     * @return float Итоговое количество с различимым и достаточно точным приростом.
     * @throws RuntimeException Если итог не увеличился, переполнен или прирост нельзя представить с требуемой
     * точностью.
     **/
    private function addQuantity(float $before, float $quantity): float
    {
        $after = $before + $quantity;
        if (
            !is_finite($after) || $after <= $before || $this->sameQuantity($before, $after)
            || abs(($after - $before) - $quantity) > max(abs($quantity) * 1.0e-9, PHP_FLOAT_MIN)
        ) {
            throw $this->error('PRECISION');
        }
        return $after;
    }

    /**
     * Сравнивает количества с допуском на погрешность представления числа типа DOUBLE.
     *
     * @param float $left Проверяемое количество, например прочитанный остаток.
     * @param float $right Эталонное количество, относительно которого рассчитывается допуск.
     * @return bool True, если проверяемое число конечно и разница укладывается в допуск.
     **/
    private function sameQuantity(float $left, float $right): bool
    {
        return is_finite($left) && abs($left - $right) <= max(abs($right) * PHP_FLOAT_EPSILON * 4, PHP_FLOAT_MIN);
    }

    /**
     * Готовит читаемое описание плана изменения остатков для сохранения и последующего результата.
     *
     * @param array<int, array<string, mixed>> $changes Проверенный план с названиями, единицами и количествами до
     * и после учёта.
     * @return string Описание каждого товара на отдельной строке: название, ID, исходное количество, прирост и итог.
     **/
    private function formatChanges(array $changes): string
    {
        $lines = [];
        foreach ($changes as $change) {
            $name = trim((string)preg_replace('/[\r\n\t]+/u', ' ', $change['name']));
            $measure = trim((string)preg_replace('/[\r\n\t]+/u', ' ', $change['measureName']));
            $lines[] = (string)Loc::getMessage('OTUS_ACCOUNT_LINE', [
                '#ID#' => $change['productId'], '#NAME#' => $name,
                '#BEFORE#' => $change['before'], '#QUANTITY#' => $change['quantity'],
                '#AFTER#' => $change['after'], '#MEASURE#' => $measure,
            ]);
        }
        return implode("\n", $lines);
    }

    /**
     * Формирует результаты, объявленные в описании действия.
     *
     * @param array<string, mixed> $record Сохранённое подтверждение учёта с текстами и идентификаторами заявки.
     * @param bool $alreadyAccounted Признак возврата ранее завершённого учёта без новых изменений товаров.
     * @return array<string, bool|int|string> Результаты в формате account(): признаки, описания товаров и ID документа.
     **/
    private function toOutput(array $record, bool $alreadyAccounted): array
    {
        return [
            'AlreadyAccounted' => $alreadyAccounted, 'ProductsText' => (string)$record['PRODUCTS_TEXT'],
            'StockChangesText' => (string)$record['STOCK_CHANGES_TEXT'],
            'EntityTypeId' => (int)$record['ENTITY_TYPE_ID'], 'ItemId' => (int)$record['ITEM_ID'],
        ];
    }

    /**
     * Создаёт локализованную ошибку для результата действия и журнала бизнес-процесса.
     *
     * @param string $code Суффикс ключа сообщения после OTUS_ACCOUNT_.
     * @param array<string, int|float|string> $replacements Подстановки для сообщения, например #ID# или #ERROR#.
     * @return RuntimeException Исключение с русским сообщением; сам метод его не выбрасывает.
     **/
    private function error(string $code, array $replacements = []): RuntimeException
    {
        return new RuntimeException((string)Loc::getMessage('OTUS_ACCOUNT_' . $code, $replacements));
    }
}
