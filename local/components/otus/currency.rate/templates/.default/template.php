<?php

use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

/** @var array $arResult */
Loc::loadMessages(__FILE__);
?>
<p class="otus-currency-rate">
	<?= htmlspecialcharsbx(Loc::getMessage('OTUS_CURRENCY_RATE_VALUE', [
		'#AMOUNT_CNT#' => (string)$arResult['AMOUNT_CNT'],
		'#CURRENCY#' => $arResult['CURRENCY'],
		'#AMOUNT#' => (string)$arResult['AMOUNT'],
		'#BASE_CURRENCY#' => $arResult['BASE_CURRENCY'],
	])) ?>
</p>
