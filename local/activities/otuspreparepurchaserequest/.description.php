<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

Loc::loadMessages(__FILE__);

$arActivityDescription = [
    'NAME' => Loc::getMessage('OTUS_PPR_NAME'),
    'DESCRIPTION' => Loc::getMessage('OTUS_PPR_DESCRIPTION'),
    'TYPE' => ['activity'],
    'CLASS' => 'OtusPreparePurchaseRequest',
    'JSCLASS' => 'BizProcActivity',
    'CATEGORY' => [
        'ID' => 'document',
        'OWN_ID' => 'otus_procurement',
        'OWN_NAME' => Loc::getMessage('OTUS_PPR_CATEGORY'),
    ],
    'FILTER' => [
        'INCLUDE' => [
            ['crm', Bitrix\Crm\Integration\BizProc\Document\Dynamic::class],
        ],
    ],
    'RETURN' => [
        'Success' => ['NAME' => Loc::getMessage('OTUS_PPR_SUCCESS'), 'TYPE' => 'bool'],
        'ErrorText' => ['NAME' => Loc::getMessage('OTUS_PPR_ERROR_TEXT'), 'TYPE' => 'string'],
        'ProductsText' => ['NAME' => Loc::getMessage('OTUS_PPR_PRODUCTS_TEXT'), 'TYPE' => 'text'],
        'SnapshotId' => ['NAME' => Loc::getMessage('OTUS_PPR_SNAPSHOT_ID'), 'TYPE' => 'string'],
        'SnapshotJson' => ['NAME' => Loc::getMessage('OTUS_PPR_SNAPSHOT_JSON'), 'TYPE' => 'text'],
        'SnapshotHash' => ['NAME' => Loc::getMessage('OTUS_PPR_SNAPSHOT_HASH'), 'TYPE' => 'string'],
        'EntityTypeId' => ['NAME' => Loc::getMessage('OTUS_PPR_ENTITY_TYPE_ID'), 'TYPE' => 'int'],
        'ItemId' => ['NAME' => Loc::getMessage('OTUS_PPR_ITEM_ID'), 'TYPE' => 'int'],
    ],
];
