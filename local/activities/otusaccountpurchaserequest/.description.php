<?php

declare(strict_types=1);

use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

Loc::loadMessages(__FILE__);

$arActivityDescription = [
    'NAME' => Loc::getMessage('OTUS_APR_NAME'),
    'DESCRIPTION' => Loc::getMessage('OTUS_APR_DESCRIPTION'),
    'TYPE' => ['activity'],
    'CLASS' => 'OtusAccountPurchaseRequest',
    'JSCLASS' => 'BizProcActivity',
    'CATEGORY' => [
        'ID' => 'document',
        'OWN_ID' => 'otus_procurement',
        'OWN_NAME' => Loc::getMessage('OTUS_APR_CATEGORY'),
    ],
    'FILTER' => [
        'INCLUDE' => [
            ['crm', Bitrix\Crm\Integration\BizProc\Document\Dynamic::class],
        ],
    ],
    'RETURN' => [
        'Success' => ['NAME' => Loc::getMessage('OTUS_APR_SUCCESS'), 'TYPE' => 'bool'],
        'ErrorText' => ['NAME' => Loc::getMessage('OTUS_APR_ERROR_TEXT'), 'TYPE' => 'string'],
        'AlreadyAccounted' => ['NAME' => Loc::getMessage('OTUS_APR_ALREADY_ACCOUNTED'), 'TYPE' => 'bool'],
        'ProductsText' => ['NAME' => Loc::getMessage('OTUS_APR_PRODUCTS_TEXT'), 'TYPE' => 'text'],
        'StockChangesText' => ['NAME' => Loc::getMessage('OTUS_APR_STOCK_CHANGES_TEXT'), 'TYPE' => 'text'],
        'EntityTypeId' => ['NAME' => Loc::getMessage('OTUS_APR_ENTITY_TYPE_ID'), 'TYPE' => 'int'],
        'ItemId' => ['NAME' => Loc::getMessage('OTUS_APR_ITEM_ID'), 'TYPE' => 'int'],
    ],
];
