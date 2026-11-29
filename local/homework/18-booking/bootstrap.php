<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    return;
}

require_once __DIR__ . '/Booking.php';
require_once __DIR__ . '/ProceduresProperty.php';

\Bitrix\Main\EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnIBlockPropertyBuildList',
    [\Otus\Booking18\ProceduresProperty::class, 'getUserTypeDescription']
);

// Подключаем JS и для пустого списка: строки могут появиться после AJAX-обновления.
\Bitrix\Main\EventManager::getInstance()->addEventHandler('main', 'OnProlog', static function () {
    global $APPLICATION, $USER;
    if ($USER->IsAdmin()
        && preg_match('~^/services/lists/(\d+)/~', $APPLICATION->GetCurPage(), $match)
        && \Bitrix\Main\Loader::includeModule('iblock')
        && \CIBlock::GetArrayByID((int)$match[1], 'CODE') === \Otus\Booking18\Booking::CODES['doctors']
    ) {
        \Otus\Booking18\ProceduresProperty::loadAssets();
    }
});
