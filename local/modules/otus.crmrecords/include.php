<?php

namespace Otus\CrmRecords;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/** Добавляет вкладку с записями в карточку CRM. */
class Tabs
{
	/**
	 * Выводит компонент во вкладке сохранённой карточки.
	 *
	 * @param Event $event Событие с типом, ID карточки и её вкладками.
	 * @return EventResult|null
	 */
	public static function onEntityDetailsTabsInitialized(Event $event): ?EventResult
	{
		global $APPLICATION;

		$typeId = (int)$event->getParameter('entityTypeID');
		$entityId = (int)$event->getParameter('entityID');
		if ($typeId <= 0 || $entityId <= 0)
		{
			return null;
		}

		$tabs = (array)$event->getParameter('tabs');
		// Сохраняем вкладки, добавленные другими обработчиками.
		foreach ($event->getResults() as $result)
		{
			$parameters = $result->getParameters();
			if ($result->getType() === EventResult::SUCCESS && isset($parameters['tabs']))
			{
				$tabs = $parameters['tabs'];
			}
		}

		ob_start();
		$APPLICATION->IncludeComponent('otus:crm.records', '', [
			'ENTITY_TYPE_ID' => $typeId,
			'ENTITY_ID' => $entityId,
		], false, ['HIDE_ICONS' => 'Y']);
		$html = ob_get_clean();

		$tabs[] = [
			'id' => 'otus_crm_records',
			'name' => Loc::getMessage('OTUS_CRMRECORDS_TAB'),
			'html' => $html,
		];

		return new EventResult(EventResult::SUCCESS, ['tabs' => $tabs]);
	}
}
