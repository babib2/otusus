<?php

declare(strict_types=1);

use Activities\PreparePurchaseRequest\PreparationService;
use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\FieldType;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

require_once __DIR__ . '/RequestStorage.php';
require_once __DIR__ . '/PreparationService.php';

Loc::loadMessages(__FILE__);

/**
 * Подготавливает текущую заявку смарт-процесса к согласованию сотрудником.
 *
 * Сохраняет состав заявки через сервис подготовки и предоставляет его последующим действиям БП.
 * Пользователи и коды полей задаются в настройках действия; результаты доступны через подстановки БП.
 *
 * @property string $Title Заголовок действия в конструкторе.
 * @property int|string|array|null $Initiator Пользователь, запустивший заявку, или выражение его выбора.
 * @property int|string|array|null $Approver Выбранный согласующий или выражение его выбора.
 * @property int|string|array|null $ExecutionUser Пользователь, от имени которого сервис обновляет CRM.
 * @property string $DraftStageId Код стадии, с которой разрешена новая подача заявки.
 * @property string $WaitingStageId Код стадии ожидания согласования.
 * @property string $RejectionReasonField Код поля причины отказа; пустая строка отключает его очистку.
 * @property-read bool $Success Признак успешной подготовки заявки.
 * @property-read string $ErrorText Сообщение об ошибке или пустая строка при успехе.
 * @property-read string $ProductsText Состав заявки в удобном для согласующего виде.
 * @property-read string $SnapshotId Идентификатор сохранённого состава для действия учёта закупки.
 * @property-read string $SnapshotJson Сохранённые товары, количества и участники в формате JSON.
 * @property-read string $SnapshotHash Контрольная сумма сохранённого состава.
 * @property-read int $EntityTypeId Идентификатор типа смарт-процесса; ноль при ошибке.
 * @property-read int $ItemId Идентификатор заявки; ноль при ошибке.
 **/
class CBPOtusPreparePurchaseRequest extends BaseActivity
{
    /** @var list<string> Модули, необходимые для выполнения действия. **/
    protected static $requiredModules = ['crm', 'catalog', 'iblock'];

    /**
     * Определяет настраиваемые входные параметры и сохраняемые результаты действия.
     *
     * @param string $name Уникальное имя действия внутри шаблона бизнес-процесса.
     **/
    public function __construct($name)
    {
        parent::__construct($name);

        $this->arProperties = [
            'Title' => '',
            'Initiator' => '{=Template:TargetUser}',
            'Approver' => null,
            'ExecutionUser' => null,
            'DraftStageId' => '',
            'WaitingStageId' => '',
            'RejectionReasonField' => '',
            'Success' => false,
            'ErrorText' => '',
            'ProductsText' => '',
            'SnapshotId' => '',
            'SnapshotJson' => '',
            'SnapshotHash' => '',
            'EntityTypeId' => 0,
            'ItemId' => 0,
        ];

        $types = [
            'Success' => FieldType::BOOL,
            'EntityTypeId' => FieldType::INT,
            'ItemId' => FieldType::INT,
            'ProductsText' => FieldType::TEXT,
            'SnapshotJson' => FieldType::TEXT,
        ];
        foreach (['ErrorText', 'SnapshotId', 'SnapshotHash'] as $key) {
            $types[$key] = FieldType::STRING;
        }
        $this->SetPropertiesTypes(array_map(static fn(string $type): array => ['Type' => $type], $types));
    }

    /**
     * Выполняет подготовку и записывает сведения об ошибках в результаты и журнал БП.
     *
     * Перед созданием задания согласования следующее условие должно проверить Success:
     * статус завершения действия возвращается и при успешно обработанной ошибке.
     *
     * @return int Статус CBPActivityExecutionStatus::Closed.
     **/
    public function execute()
    {
        foreach (['ErrorText', 'ProductsText', 'SnapshotId', 'SnapshotJson', 'SnapshotHash'] as $key) {
            $this->setProperty($key, '');
        }
        $this->setProperty('Success', false);
        $this->setProperty('EntityTypeId', 0);
        $this->setProperty('ItemId', 0);

        try {
            if (!static::checkModules()) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_PPR_MODULES_ERROR'));
            }
            $this->prepareProperties();
            $this->internalExecute();
        } catch (RuntimeException $exception) {
            $this->reportFailure($exception->getMessage());
        } catch (Throwable $exception) {
            Application::getInstance()->getExceptionHandler()->writeToLog($exception);
            $this->reportFailure((string)Loc::getMessage('OTUS_PPR_UNEXPECTED_ERROR'));
        }

        return CBPActivityExecutionStatus::Closed;
    }

    /**
     * Проверяет выбранных пользователей и передаёт сохранение данных сервису CRM.
     *
     * @return ErrorCollection Пустая коллекция после успешного заполнения результатов действия.
     * @throws RuntimeException Если параметры, документ или данные заявки некорректны либо сохранение не удалось.
     **/
    protected function internalExecute(): ErrorCollection
    {
        $documentId = $this->getDocumentId();
        if (!is_array($documentId)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_PPR_DOCUMENT_ERROR'));
        }

        $result = (new PreparationService())->prepare(
            $documentId,
            (string)$this->getWorkflowInstanceId(),
            $this->resolveUser($this->Initiator, 'OTUS_PPR_INITIATOR'),
            $this->resolveUser($this->Approver, 'OTUS_PPR_APPROVER'),
            $this->resolveUser($this->ExecutionUser, 'OTUS_PPR_EXECUTION_USER'),
            $this->readString($this->DraftStageId),
            $this->readString($this->WaitingStageId),
            $this->readString($this->RejectionReasonField)
        );

        foreach (['ProductsText', 'SnapshotId', 'SnapshotJson', 'SnapshotHash', 'EntityTypeId', 'ItemId'] as $key) {
            $this->setProperty($key, $result[$key]);
        }
        $this->setProperty('Success', true);

        return new ErrorCollection();
    }

    /**
     * Определяет по выражению ровно одного сотрудника; группа не должна давать неоднозначный результат.
     *
     * @param mixed $value Значение пользовательского параметра, обрабатываемое штатным помощником БП.
     * @param string $labelKey Код локализованного названия параметра для сообщения об ошибке.
     * @return positive-int Идентификатор единственного выбранного пользователя.
     * @throws RuntimeException Если пользователь не определён или выбрано несколько пользователей.
     **/
    private function resolveUser($value, string $labelKey): int
    {
        $users = array_values(array_unique(array_map(
            'intval',
            (array)CBPHelper::ExtractUsers($value, $this->getDocumentId(), false)
        )));

        if (count($users) !== 1 || $users[0] <= 0) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_PPR_SINGLE_USER_ERROR', [
                '#FIELD#' => Loc::getMessage($labelKey),
            ]));
        }

        return $users[0];
    }

    /**
     * Нормализует строковый код стадии или поля, отклоняя значения других типов.
     *
     * @param mixed $value Значение настройки; допускается строка или null.
     * @return string Строка без пробелов по краям; для null возвращается пустая строка.
     * @throws RuntimeException Если настройка содержит значение другого типа.
     **/
    private function readString($value): string
    {
        if ($value !== null && !is_string($value)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_PPR_SETTINGS_ERROR'));
        }

        return trim($value ?? '');
    }

    /**
     * Сохраняет ошибку в дополнительных результатах и журнале выполнения бизнес-процесса.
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
     * Указывает штатному механизму отображения формы Битрикс путь к файлу реализации действия.
     *
     * @return string Абсолютный путь к текущему файлу действия.
     **/
    protected static function getFileName(): string
    {
        return __FILE__;
    }

    /**
     * Формирует штатную форму конструктора со стадиями и строковыми полями текущей сущности.
     *
     * @param PropertiesDialog|null $dialog Диалог настроек с типом документа; может отсутствовать при проверке
     * параметров.
     * @return array<string, array<string, mixed>> Описание входных параметров в формате BaseActivity.
     **/
    public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
    {
        [$stageOptions, $fieldOptions] = static::getEntityOptions($dialog);

        return [
            'Initiator' => [
                'Name' => Loc::getMessage('OTUS_PPR_INITIATOR'),
                'FieldName' => 'initiator',
                'Type' => FieldType::USER,
                'Required' => true,
                'Default' => '{=Template:TargetUser}',
            ],
            'Approver' => [
                'Name' => Loc::getMessage('OTUS_PPR_APPROVER'),
                'FieldName' => 'approver',
                'Type' => FieldType::USER,
                'Required' => true,
            ],
            'ExecutionUser' => [
                'Name' => Loc::getMessage('OTUS_PPR_EXECUTION_USER'),
                'FieldName' => 'execution_user',
                'Type' => FieldType::USER,
                'Required' => true,
            ],
            'DraftStageId' => [
                'Name' => Loc::getMessage('OTUS_PPR_DRAFT_STAGE'),
                'FieldName' => 'draft_stage_id',
                'Type' => FieldType::SELECT,
                'Options' => $stageOptions,
                'Required' => true,
                'AllowSelection' => false,
            ],
            'WaitingStageId' => [
                'Name' => Loc::getMessage('OTUS_PPR_WAITING_STAGE'),
                'FieldName' => 'waiting_stage_id',
                'Type' => FieldType::SELECT,
                'Options' => $stageOptions,
                'Required' => true,
                'AllowSelection' => false,
            ],
            'RejectionReasonField' => [
                'Name' => Loc::getMessage('OTUS_PPR_REASON_FIELD'),
                'FieldName' => 'rejection_reason_field',
                'Type' => FieldType::SELECT,
                'Options' => $fieldOptions,
                'AllowSelection' => false,
            ],
        ];
    }

    /**
     * Получает варианты выбора для текущего шаблона без изменения записей CRM и структуры БД.
     *
     * @param PropertiesDialog|null $dialog Диалог, из которого определяется тип смарт-процесса.
     * @return array{0: array<string, string>, 1: array<string, string>} Подписи нефинальных стадий и
     * немножественных строковых полей по их кодам.
     **/
    private static function getEntityOptions(?PropertiesDialog $dialog): array
    {
        $stageOptions = ['' => (string)Loc::getMessage('OTUS_PPR_SELECT_STAGE')];
        $fieldOptions = ['' => (string)Loc::getMessage('OTUS_PPR_SKIP_REASON')];
        $documentType = $dialog ? $dialog->getDocumentType() : [];

        if (!preg_match('/^DYNAMIC_(\d+)$/D', (string)($documentType[2] ?? ''), $matches)) {
            return [$stageOptions, $fieldOptions];
        }

        $factory = Container::getInstance()->getFactory((int)$matches[1]);
        if ($factory === null) {
            return [$stageOptions, $fieldOptions];
        }

        foreach ($factory->getCategories() as $category) {
            foreach ($factory->getStages($category->getId()) as $stage) {
                if (in_array($stage->getSemantics(), ['S', 'F'], true)) {
                    continue;
                }
                $stageOptions[$stage->getStatusId()] = sprintf(
                    '%s / %s [%s]',
                    $category->getName(),
                    $stage->getName(),
                    $stage->getStatusId()
                );
            }
        }

        foreach ($factory->getUserFields() as $name => $field) {
            if (($field['USER_TYPE_ID'] ?? '') !== 'string' || ($field['MULTIPLE'] ?? 'N') === 'Y') {
                continue;
            }
            $label = $field['EDIT_FORM_LABEL'] ?? $field['LIST_COLUMN_LABEL'] ?? $name;
            if (!is_string($label) || $label === '') {
                $label = $name;
            }
            $fieldOptions[$name] = sprintf('%s [%s]', $label, $name);
        }

        return [$stageOptions, $fieldOptions];
    }
}
