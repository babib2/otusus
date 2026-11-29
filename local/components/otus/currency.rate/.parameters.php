<?php

use Bitrix\Currency\CurrencyManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loc::loadMessages(__FILE__);

if (!Loader::includeModule('currency'))
{
	return;
}

$arComponentParameters = [
	'PARAMETERS' => [
		'CURRENCY' => [
			'PARENT' => 'BASE',
			'NAME' => Loc::getMessage('OTUS_CURRENCY_RATE_CURRENCY'),
			'TYPE' => 'LIST',
			'MULTIPLE' => 'N',
			'ADDITIONAL_VALUES' => 'N',
			'VALUES' => CurrencyManager::getCurrencyList(),
			'DEFAULT' => CurrencyManager::getBaseCurrency(),
		],
	],
];
