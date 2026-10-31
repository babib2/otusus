<?php

declare(strict_types=1);

namespace Activities\PreparePurchaseRequest;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Factory;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use RuntimeException;
use Throwable;

/**
 * Хранит зафиксированный состав заявки и состояние учёта в служебном поле CRM.
 *
 * Раздел snapshot содержит состав и участников согласования, accounting — план
 * изменения остатков и отметку о завершении учёта, если учёт уже начат.
 **/
class RequestStorage
{
    /** @var string Код одиночного строкового поля для служебных данных в формате JSON. **/
    public const FIELD_NAME = 'UF_OTUS_PURCHASE_DATA';

    /**
     * Читает служебные данные из поля заявки, проверяя структуру JSON.
     *
     * @param Item $item Элемент смарт-процесса с полем FIELD_NAME.
     * @return array<string, mixed> Состояние закупки с разделом snapshot или пустой массив для новой заявки.
     * @throws RuntimeException Если поле отсутствует или сохранённые данные повреждены.
     **/
    public static function read(Item $item): array
    {
        Loc::loadMessages(__FILE__);
        if (!$item->hasField(self::FIELD_NAME)) {
            throw new RuntimeException((string) Loc::getMessage('OTUS_PURCHASE_STORAGE_FIELD', [
                '#FIELD#' => self::FIELD_NAME,
            ]));
        }

        $value = $item->get(self::FIELD_NAME);
        if ($value === null || $value === '') {
            return [];
        }

        try {
            $state = is_string($value) ? Json::decode($value) : null;
        } catch (Throwable) {
            $state = null;
        }
        if (!is_array($state) || !is_array($state['snapshot'] ?? null)) {
            throw new RuntimeException((string) Loc::getMessage('OTUS_PURCHASE_STORAGE_CORRUPTED'));
        }

        return $state;
    }

    /**
     * Сохраняет служебные данные и остальные изменённые поля элемента через операцию CRM.
     *
     * Операция проверяет права указанного пользователя. Повторный запуск роботов
     * и бизнес-процессов отключён; после записи проверяется сохранённое значение поля.
     *
     * @param Factory $factory Фабрика типа смарт-процесса, которому принадлежит заявка.
     * @param Item $item Заявка с подготовленными изменениями полей, включая стадию при необходимости.
     * @param int $userId Идентификатор пользователя, от имени которого выполняется сохранение.
     * @param array<string, mixed> $state Полное состояние закупки с разделом snapshot и необязательным accounting.
     * @return void
     * @throws RuntimeException Если поле отсутствует, операция CRM завершилась ошибкой или запись не подтверждена.
     * @throws \Bitrix\Main\ArgumentException Если состояние нельзя преобразовать в JSON.
     **/
    public static function save(Factory $factory, Item $item, int $userId, array $state): void
    {
        Loc::loadMessages(__FILE__);
        if (!$item->hasField(self::FIELD_NAME)) {
            throw new RuntimeException((string) Loc::getMessage('OTUS_PURCHASE_STORAGE_FIELD', [
                '#FIELD#' => self::FIELD_NAME,
            ]));
        }

        $json = Json::encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $item->set(self::FIELD_NAME, $json);
        $context = clone Container::getInstance()->getContext();
        $context->setUserId($userId);
        $context->setScope(Context::SCOPE_AUTOMATION);

        $result = $factory->getUpdateOperation($item, $context)
            ->disableAutomation()
            ->disableBizProc()
            ->launch();
        if (!$result->isSuccess()) {
            throw new RuntimeException((string) Loc::getMessage('OTUS_PURCHASE_STORAGE_SAVE', [
                '#ERROR#' => implode('; ', $result->getErrorMessages()),
            ]));
        }

        $saved = $factory->getItem((int)$item->getId());
        if (!$saved || $saved->get(self::FIELD_NAME) !== $json) {
            throw new RuntimeException((string) Loc::getMessage('OTUS_PURCHASE_STORAGE_VERIFY'));
        }
    }

    /**
     * Восстанавливает запись состава из результатов подготовки ранее запущенного БП.
     *
     * Проверяет контрольную сумму и идентификатор состава, не записывая данные в CRM.
     * Остальные сведения проверяет сервис учёта перед изменением остатков.
     *
     * @param string $id Идентификатор зафиксированного состава из результата SnapshotId.
     * @param string $json Состав и контекст согласования из результата SnapshotJson.
     * @param string $hash Контрольная сумма SHA-256 из результата SnapshotHash.
     * @param string $text Текстовое описание товаров из результата ProductsText.
     * @return array<string, mixed> Запись состава или пустой массив при несовпадении либо повреждении данных.
     **/
    public static function fromOutputs(string $id, string $json, string $hash, string $text): array
    {
        if ($json === '' || $hash === '' || !hash_equals($hash, hash('sha256', $json))) {
            return [];
        }
        try {
            $data = Json::decode($json);
        } catch (Throwable) {
            return [];
        }
        if (!is_array($data) || ($data['snapshotId'] ?? null) !== $id) {
            return [];
        }

        return [
            'ID' => $id,
            'WORKFLOW_ID' => $data['workflowId'] ?? '',
            'DOCUMENT_ID' => $data['documentId'][2] ?? '',
            'ENTITY_TYPE_ID' => $data['entityTypeId'] ?? 0,
            'ITEM_ID' => $data['itemId'] ?? 0,
            'INITIATOR_ID' => $data['initiatorId'] ?? 0,
            'APPROVER_ID' => $data['approverId'] ?? 0,
            'EXECUTION_USER_ID' => $data['executionUserId'] ?? 0,
            'DRAFT_STAGE_ID' => $data['draftStageId'] ?? '',
            'WAITING_STAGE_ID' => $data['waitingStageId'] ?? '',
            'SNAPSHOT_JSON' => $json,
            'SNAPSHOT_HASH' => $hash,
            'PRODUCTS_TEXT' => $text,
            'CREATED_AT' => $data['createdAt'] ?? '',
        ];
    }
}
