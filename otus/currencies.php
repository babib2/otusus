<?php

use Bitrix\Main\Localization\Loc;

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/header.php';

/** @var CMain $APPLICATION */
Loc::loadMessages(__FILE__);
$APPLICATION->SetTitle(Loc::getMessage('OTUS_CURRENCIES_TITLE'));

$APPLICATION->IncludeComponent(
	'otus:currency.rate',
	'',
	[
		'CURRENCY' => 'USD',
	]
);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/footer.php';
