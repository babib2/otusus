<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Localization\Loc;

/** @var CMain $APPLICATION */
/** @var CBitrixComponent $component */
/** @var array $arResult */

$APPLICATION->IncludeComponent('bitrix:main.ui.grid', '', [
	'GRID_ID' => $arResult['GRID_ID'],
	'COLUMNS' => [
		['id' => 'ID', 'name' => Loc::getMessage('OTUS_CRMRECORDS_ID'), 'default' => true],
		['id' => 'TITLE', 'name' => Loc::getMessage('OTUS_CRMRECORDS_TITLE'), 'default' => true],
		['id' => 'DESCRIPTION', 'name' => Loc::getMessage('OTUS_CRMRECORDS_DESCRIPTION'), 'default' => true],
		['id' => 'DATE_CREATE', 'name' => Loc::getMessage('OTUS_CRMRECORDS_DATE_CREATE'), 'default' => true],
	],
	'ROWS' => $arResult['ROWS'],
	'TOTAL_ROWS_COUNT' => count($arResult['ROWS']),
	'SHOW_TOTAL_COUNTER' => true,
	'SHOW_PAGINATION' => false,
	'SHOW_PAGESIZE' => false,
	'ALLOW_SORT' => false,
	'SHOW_ROW_CHECKBOXES' => false,
	'SHOW_CHECK_ALL_CHECKBOXES' => false,
	'SHOW_ACTION_PANEL' => false,
	'SHOW_SELECTED_COUNTER' => false,
	'SHOW_ROW_ACTIONS_MENU' => false,
	'STUB' => empty($arResult['ROWS']) ? ['title' => Loc::getMessage('OTUS_CRMRECORDS_EMPTY')] : null,
], $component, ['HIDE_ICONS' => 'Y']);
