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
