<?php

declare(strict_types=1);

use Activities\AccountPurchaseRequest\AccountingService;
use Activities\PreparePurchaseRequest\RequestStorage;
use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Main\Application;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

require_once dirname(__DIR__) . '/otuspreparepurchaserequest/RequestStorage.php';
require_once __DIR__ . '/AccountingService.php';

Loc::loadMessages(__FILE__);

/**
 * Учитывает подготовленную закупку только внутри положительной ветки штатного согласования.
 *
 * Передаёт сервису идентификатор сохранённого состава и подтверждение решения согласующего.
 * Уведомления и переход в финальную стадию выполняются следующими действиями шаблона.
 *
 * @property string $Title Заголовок действия в конструкторе.
 * @property string $SnapshotId Идентификатор состава из результатов действия подготовки заявки.
 * @property int|string|array|null $ExecutionUser Пользователь, от имени которого сервис изменяет остатки и данные CRM.
 * @property-read bool $Success Признак успешно выполненного или ранее завершённого учёта.
 * @property-read string $ErrorText Сообщение об ошибке или пустая строка при успехе.
 * @property-read bool $AlreadyAccounted Признак возврата ранее сохранённого результата без повторного увеличения
 * остатков.
 * @property-read string $ProductsText Текстовое представление согласованного состава заявки.
 * @property-read string $StockChangesText Описание изменений остатков по товарам.
 * @property-read int $EntityTypeId Идентификатор типа смарт-процесса; ноль при ошибке.
 * @property-read int $ItemId Идентификатор заявки; ноль при ошибке.
 **/
class CBPOtusAccountPurchaseRequest extends BaseActivity
{
    /** @var list<string> Модули, необходимые для выполнения действия. **/
    protected static $requiredModules = ['crm', 'catalog', 'iblock'];

    /**
     * Определяет два входных параметра и результаты учёта закупки.
     *
     * @param string $name Уникальное имя действия внутри шаблона бизнес-процесса.
     **/
    public function __construct($name)
    {
        parent::__construct($name);
        $this->arProperties = [
            'Title' => '',
            'SnapshotId' => '',
            'ExecutionUser' => null,
            'Success' => false,
            'ErrorText' => '',
            'AlreadyAccounted' => false,
            'ProductsText' => '',
            'StockChangesText' => '',
            'EntityTypeId' => 0,
            'ItemId' => 0,
        ];

        $types = [
            'Success' => FieldType::BOOL,
            'ErrorText' => FieldType::STRING,
            'AlreadyAccounted' => FieldType::BOOL,
            'ProductsText' => FieldType::TEXT,
            'StockChangesText' => FieldType::TEXT,
            'EntityTypeId' => FieldType::INT,
            'ItemId' => FieldType::INT,
        ];
        $this->SetPropertiesTypes(array_map(static fn(string $type): array => ['Type' => $type], $types));
    }

    /**
     * Сбрасывает прежние результаты и возвращает ошибку без продолжения учёта при неверной настройке.
     *
     * Следующее условие шаблона должно проверить Success перед уведомлением и сменой стадии:
     * статус завершения действия возвращается и при успешно обработанной ошибке.
     *
     * @return int Статус CBPActivityExecutionStatus::Closed.
     **/
    public function execute()
    {
        foreach (['ErrorText', 'ProductsText', 'StockChangesText'] as $key) {
            $this->setProperty($key, '');
        }
        foreach (['Success', 'AlreadyAccounted'] as $key) {
            $this->setProperty($key, false);
        }
        foreach (['EntityTypeId', 'ItemId'] as $key) {
            $this->setProperty($key, 0);
        }

        try {
            if (!static::checkModules()) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_APR_MODULES_ERROR'));
            }
            $this->prepareProperties();
            $this->internalExecute();
        } catch (RuntimeException $exception) {
            $this->reportFailure($exception->getMessage());
        } catch (Throwable $exception) {
            Application::getInstance()->getExceptionHandler()->writeToLog($exception);
            $this->reportFailure((string)Loc::getMessage('OTUS_APR_UNEXPECTED_ERROR'));
        }

        return CBPActivityExecutionStatus::Closed;
    }

    /**
     * Передаёт текущий документ, идентификатор состава и подтверждение штатного согласования сервису учёта.
     *
     * @return ErrorCollection Пустая коллекция после успешного заполнения результатов действия.
     * @throws RuntimeException Если параметры или согласование некорректны либо учёт выполнить не удалось.
     **/
    protected function internalExecute(): ErrorCollection
    {
        $documentId = $this->getDocumentId();
        if (!is_array($documentId)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_APR_DOCUMENT_ERROR'));
        }

        $snapshotId = $this->SnapshotId;
        if (!is_string($snapshotId) || trim($snapshotId) === '') {
            throw new RuntimeException((string)Loc::getMessage('OTUS_APR_SNAPSHOT_ERROR'));
        }

        $proof = $this->getApprovalProof();
        $result = (new AccountingService())->account(
            $documentId,
            (string)$this->getWorkflowInstanceId(),
            trim($snapshotId),
            $this->resolveExecutionUser(),
            $proof,
            $this->getPreparedSnapshot(trim($snapshotId))
        );

        foreach (['AlreadyAccounted', 'ProductsText', 'StockChangesText', 'EntityTypeId', 'ItemId'] as $key) {
            $this->setProperty($key, $result[$key]);
        }
        $this->setProperty('Success', true);

        return new ErrorCollection();
    }

    /**
     * Восстанавливает состав из результатов подготовки в дереве текущего бизнес-процесса.
     *
     * Обеспечивает совместимость с активными БП, запущенными до перехода на служебное поле CRM.
     *
     * @param string $snapshotId Идентификатор состава, с которым должен совпасть результат подготовки.
     * @return array<string, mixed> Восстановленная запись состава или пустой массив, если подходящий результат
     * отсутствует либо повреждён.
     **/
    private function getPreparedSnapshot(string $snapshotId): array
    {
        foreach ($this->getRootActivity()->walkRecursive() as $activity) {
            if (
                $activity instanceof CBPOtusPreparePurchaseRequest
                && $activity->getRawProperty('SnapshotId') === $snapshotId
                && CBPHelper::getBool($activity->getRawProperty('Success'))
            ) {
                return RequestStorage::fromOutputs(
                    $snapshotId,
                    (string)$activity->getRawProperty('SnapshotJson'),
                    (string)$activity->getRawProperty('SnapshotHash'),
                    (string)$activity->getRawProperty('ProductsText')
                );
            }
        }

        return [];
    }

    /**
     * Проверяет ближайший штатный блок согласования, его положительную ветку и фактический результат.
     * Сервис дополнительно сверяет задание и голос сотрудника с сохранённым составом заявки.
     *
     * @return array{taskId: positive-int, activityName: string, approverId: positive-int} Задание, имя блока
     * согласования и фактически проголосовавший пользователь.
     * @throws RuntimeException Если действие выполняется вне положительной ветки или результат согласования не
     * подтверждён.
     **/
    private function getApprovalProof(): array
    {
        $child = $this;
        for ($parent = $this->parent; $parent !== null; $child = $parent, $parent = $parent->parent) {
            if (!$parent instanceof CBPApproveActivity) {
                continue;
            }

            $branches = $parent->collectNestedActivities();
            if (
                ($branches[0] ?? null) !== $child
                || $parent->getOutputPortId() !== 0
                || $parent->executionStatus !== CBPActivityExecutionStatus::Executing
            ) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_APR_APPROVAL_BRANCH_ERROR'));
            }

            $approvers = $parent->getRawProperty('UserApprovers');
            $taskId = $parent->getRawProperty('TaskId');
            $activityName = $parent->getName();
            if (
                !is_array($approvers)
                || count($approvers) !== 1
                || $parent->getRawProperty('UserRejecters') !== []
                || $parent->getRawProperty('ApprovedCount') !== 1
                || $parent->getRawProperty('NotApprovedCount') !== 0
                || $parent->getRawProperty('TotalCount') !== 1
                || $parent->getRawProperty('VotedCount') !== 1
                || $parent->getRawProperty('IsTimeout') !== 0
                || !is_int($taskId)
                || $taskId <= 0
                || $activityName === ''
            ) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_APR_APPROVAL_RESULT_ERROR'));
            }

            $approver = reset($approvers);
            if (
                !is_string($approver)
                || !preg_match('/^user_([1-9][0-9]*)$/D', $approver, $matches)
                || $parent->getRawProperty('LastApprover') !== $approver
            ) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_APR_APPROVAL_RESULT_ERROR'));
            }

            return [
                'taskId' => $taskId,
                'activityName' => $activityName,
                'approverId' => (int)$matches[1],
            ];
        }

        throw new RuntimeException((string)Loc::getMessage('OTUS_APR_APPROVAL_BRANCH_ERROR'));
    }

    /**
     * Определяет ровно одного пользователя выполнения и отклоняет неоднозначные группы.
     *
     * @return positive-int Идентификатор пользователя, указанного в настройке ExecutionUser.
     * @throws RuntimeException Если пользователь не определён или выбрано несколько пользователей.
     **/
    private function resolveExecutionUser(): int
    {
        $users = array_values(array_unique(array_map(
            'intval',
            (array)CBPHelper::ExtractUsers($this->ExecutionUser, $this->getDocumentId(), false)
        )));
        if (count($users) !== 1 || $users[0] <= 0) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_APR_SINGLE_USER_ERROR'));
        }

        return $users[0];
    }

    /**
     * Сохраняет понятное сообщение в результатах и журнале текущего бизнес-процесса.
     *
     * @param string $message Понятное пользователю сообщение об ошибке.
     * @return void
     **/
    private function reportFailure(string $message): void
    {
        $this->setProperty('Success', false);
        $this->setProperty('ErrorText', $message);
        $this->logError($message);
    }

    /**
     * Возвращает штатному конструктору путь к файлу действия.
     *
     * @return string Абсолютный путь к текущему файлу действия.
     **/
    protected static function getFileName(): string
    {
        return __FILE__;
    }

    /**
     * Формирует настройки без чтения заявок, каталога или изменения структуры БД.
     *
     * @param PropertiesDialog|null $dialog Диалог конструктора; параметр сохраняет контракт BaseActivity и здесь
     * не используется.
     * @return array<string, array<string, mixed>> Описание входных параметров SnapshotId и ExecutionUser.
     **/
    public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
    {
        return [
            'SnapshotId' => [
                'Name' => Loc::getMessage('OTUS_APR_SNAPSHOT_ID'),
                'FieldName' => 'snapshot_id',
                'Type' => FieldType::STRING,
                'Required' => true,
            ],
            'ExecutionUser' => [
                'Name' => Loc::getMessage('OTUS_APR_EXECUTION_USER'),
                'FieldName' => 'execution_user',
                'Type' => FieldType::USER,
                'Required' => true,
            ],
        ];
    }
}
