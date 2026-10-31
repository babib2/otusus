<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Im\Model\MessageTable;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

/**
 * Доставляет через IM Битрикс уведомление ответственному за завершённую автоматическую закупку.
 *
 * Поиск по тегу операции позволяет повторить доставку после сбоя без создания второго
 * уже сохранённого сообщения. Решение о моменте отправки и сохранение ID выполняет Agent.
 *
 * @see Agent
 */
class PurchaseNotifier
{
    /**
     * Отправляет ответственному уведомление о закупке 10 единиц со ссылкой на заявку.
     *
     * Сначала ищет существующее уведомление по NOTIFY_TAG операции.
     * При повторе возвращает его ID, чтобы не отправлять уже сохранённое сообщение снова.
     *
     * @param array<string, mixed> $row Данные завершённой закупки: ID операции, ENTITY_TYPE_ID,
     *     ITEM_ID, BUYER_ID, EXECUTION_USER_ID, PRODUCT_NAME и SYNC_DATE.
     *
     * @return int ID созданного или ранее сохранённого уведомления.
     *
     * @throws RuntimeException Если API уведомлений не подтвердило отправку.
     */
    public function send(array $row): int
    {
        Loc::loadMessages(__FILE__);
        $tag = 'OTUS|SPARE_PARTS|' . $row['ID'];
        // После сбоя между отправкой и записью ID находим уже сохранённое сообщение.
        $existing = MessageTable::getList([
            'select' => ['ID'], 'filter' => ['=NOTIFY_TAG' => $tag], 'limit' => 1,
        ])->fetch();
        if ($existing) {
            return (int)$existing['ID'];
        }
        $url = '/crm/type/' . (int)$row['ENTITY_TYPE_ID'] . '/details/' . (int)$row['ITEM_ID'] . '/';
        $name = str_replace(['[', ']'], ['(', ')'], (string)$row['PRODUCT_NAME']);
        $message = (string)Loc::getMessage('OTUS_SP_NOTIFY_MESSAGE', [
            '#NAME#' => $name,
            '#URL#' => $url,
            '#ITEM_ID#' => (int)$row['ITEM_ID'],
            '#DATE#' => $row['SYNC_DATE'],
        ]);
        $id = \CIMNotify::Add([
            'TO_USER_ID' => (int)$row['BUYER_ID'],
            'FROM_USER_ID' => (int)$row['EXECUTION_USER_ID'],
            'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
            'NOTIFY_MODULE' => 'crm',
            'NOTIFY_EVENT' => 'default',
            'NOTIFY_TAG' => $tag,
            'NOTIFY_MESSAGE' => $message,
        ]);
        if (!$id) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_NOTIFY_FAILED'));
        }
        return (int)$id;
    }
}
