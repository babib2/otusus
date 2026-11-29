<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

global $USER;

if (!Loader::includeModule('otus.crmrecords') || !Loader::includeModule('crm'))
{
	return;
}

$typeId = (int)($arParams['ENTITY_TYPE_ID'] ?? 0);
$entityId = (int)($arParams['ENTITY_ID'] ?? 0);
if (!$USER->IsAuthorized() || $typeId <= 0 || $entityId <= 0
	|| !Container::getInstance()->getUserPermissions()->item()->canRead($typeId, $entityId))
{
	ShowError(Loc::getMessage('OTUS_CRMRECORDS_ACCESS_DENIED'));
	return;
}

// Оба значения приведены к int перед подстановкой в SQL.
$records = Application::getConnection()->query("
	SELECT ID, TITLE, DESCRIPTION, DATE_CREATE
	FROM otus_crm_record
	WHERE ENTITY_TYPE_ID = {$typeId} AND ENTITY_ID = {$entityId}
	ORDER BY ID DESC
");

$arResult['GRID_ID'] = 'OTUS_CRM_RECORDS_' . $typeId . '_' . $entityId;
$arResult['ROWS'] = [];
while ($record = $records->fetch())
{
	$arResult['ROWS'][] = [
		'id' => $record['ID'],
		'columns' => [
			'ID' => (int)$record['ID'],
			'TITLE' => htmlspecialcharsbx($record['TITLE']),
			'DESCRIPTION' => nl2br(htmlspecialcharsbx((string)$record['DESCRIPTION'])),
			'DATE_CREATE' => htmlspecialcharsbx((string)$record['DATE_CREATE']),
		],
	];
}

$this->IncludeComponentTemplate();
