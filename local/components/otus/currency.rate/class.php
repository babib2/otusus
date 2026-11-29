<?php

use Bitrix\Currency\CurrencyManager;
use Bitrix\Currency\CurrencyTable;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class OtusCurrencyRateComponent extends CBitrixComponent
{
	/**
	 * Загружает курс выбранной валюты из справочника и выводит шаблон.
	 *
	 * @return void
	 */
	public function executeComponent(): void
	{
		Loc::loadMessages(__FILE__);

		if (!Loader::includeModule('currency'))
		{
			ShowError(Loc::getMessage('OTUS_CURRENCY_RATE_MODULE_MISSING'));
			return;
		}

		$currencyCode = $this->arParams['CURRENCY'] ?? '';
		if (!is_string($currencyCode) || $currencyCode === '')
		{
			ShowError(Loc::getMessage('OTUS_CURRENCY_RATE_NOT_FOUND'));
			return;
		}

		$currency = CurrencyTable::getByPrimary($currencyCode, [
			'select' => ['CURRENCY', 'AMOUNT_CNT', 'AMOUNT'],
		])->fetch();

		if (!$currency)
		{
			ShowError(Loc::getMessage('OTUS_CURRENCY_RATE_NOT_FOUND'));
			return;
		}

		$baseCurrency = CurrencyManager::getBaseCurrency();
		if (!$baseCurrency)
		{
			ShowError(Loc::getMessage('OTUS_CURRENCY_RATE_BASE_MISSING'));
			return;
		}

		$this->arResult = [
			'CURRENCY' => $currency['CURRENCY'],
			'AMOUNT_CNT' => $currency['AMOUNT_CNT'],
			'AMOUNT' => $currency['AMOUNT'],
			'BASE_CURRENCY' => $baseCurrency,
		];

		$this->includeComponentTemplate();
	}
}
