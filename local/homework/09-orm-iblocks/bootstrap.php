<?php

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	http_response_code(404);
	exit;
}

Loc::loadMessages(__DIR__ . '/messages.php');

if (!Loader::includeModule('iblock'))
{
	throw new RuntimeException(Loc::getMessage('OTUS_HW09_NO_IBLOCK'));
}

Loader::registerNamespace('Otus\Homework09', __DIR__ . '/lib');
