<?php

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Otus\CrmRecords\Tabs;

Loc::loadMessages(dirname(__DIR__) . '/include.php');

/** Устанавливает и удаляет учебный модуль. */
class otus_crmrecords extends CModule
{
	public $MODULE_ID = 'otus.crmrecords';

	/** Загружает название и версию модуля. */
	public function __construct()
	{
		$arModuleVersion = [];
		require __DIR__ . '/version.php';
		$this->MODULE_VERSION = $arModuleVersion['VERSION'];
		$this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
		$this->MODULE_NAME = Loc::getMessage('OTUS_CRMRECORDS_MODULE_NAME');
		$this->MODULE_DESCRIPTION = Loc::getMessage('OTUS_CRMRECORDS_MODULE_DESCRIPTION');
		$this->PARTNER_NAME = Loc::getMessage('OTUS_CRMRECORDS_PARTNER_NAME');
		$this->PARTNER_URI = 'https://otus.ru';
	}

	/**
	 * Создаёт таблицу, копирует компонент и подключает событие CRM.
	 *
	 * @return bool
	 */
	public function DoInstall(): bool
	{
		global $APPLICATION, $USER;

		if (!$USER->IsAdmin())
		{
			return false;
		}
		if (!Loader::includeModule('crm'))
		{
			$APPLICATION->ThrowException(Loc::getMessage('OTUS_CRMRECORDS_CRM_REQUIRED'));
			return false;
		}

		$connection = Application::getConnection();
		if (!$connection->isTableExists('otus_crm_record'))
		{
			$connection->queryExecute("
				CREATE TABLE otus_crm_record (
					ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
					ENTITY_TYPE_ID INT NOT NULL,
					ENTITY_ID INT NOT NULL,
					TITLE VARCHAR(255) NOT NULL,
					DESCRIPTION TEXT,
					DATE_CREATE DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
					INDEX IX_OTUS_CRM_RECORD_ENTITY (ENTITY_TYPE_ID, ENTITY_ID)
				)
			");
		}
		if (!CopyDirFiles(
			__DIR__ . '/components/otus/crm.records',
			Application::getDocumentRoot() . '/local/components/otus/crm.records',
			true,
			true
		))
		{
			$APPLICATION->ThrowException(Loc::getMessage('OTUS_CRMRECORDS_COPY_ERROR'));
			return false;
		}

		ModuleManager::registerModule($this->MODULE_ID);
		EventManager::getInstance()->registerEventHandler(
			'crm', 'onEntityDetailsTabsInitialized', $this->MODULE_ID,
			Tabs::class, 'onEntityDetailsTabsInitialized', 200
		);
		return true;
	}

	/**
	 * Отключает вкладку и удаляет компонент. Таблица с данными остаётся.
	 *
	 * @return bool
	 */
	public function DoUninstall(): bool
	{
		global $USER;

		if (!$USER->IsAdmin())
		{
			return false;
		}
		EventManager::getInstance()->unRegisterEventHandler(
			'crm', 'onEntityDetailsTabsInitialized', $this->MODULE_ID,
			Tabs::class, 'onEntityDetailsTabsInitialized'
		);
		DeleteDirFilesEx('/local/components/otus/crm.records');
		ModuleManager::unRegisterModule($this->MODULE_ID);
		return true;
	}
}
