<?php

/** Подключает классы каталога книг и обработчик расширения REST. */

use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Otus\Library\Rest\BookApi;

Loader::registerNamespace('Otus\\Library', __DIR__ . '/classes/Otus/Library');
Loc::loadMessages(__FILE__);

EventManager::getInstance()->addEventHandlerCompatible(
	'rest',
	'OnRestServiceBuildDescription',
	[BookApi::class, 'onRestServiceBuildDescription']
);
