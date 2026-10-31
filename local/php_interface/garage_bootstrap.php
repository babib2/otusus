<?php

/**
 * Регистрирует фабрику автомобилей, вкладки карточек и проверки сохранения сделок.
 *
 * Подключается из init.php после регистрации автозагрузки Otus. Использует события CRM
 * onEntityDetailsTabsInitialized, OnBeforeCrmDealAdd и OnBeforeCrmDealUpdate.
 * При недоступном модуле CRM регистрация пропускается; установка структуры выполняется отдельно.
 */

if (\Bitrix\Main\Loader::includeModule('crm')) {
    \Otus\Garage\Events::registerFactory();
    $garageEvents = \Bitrix\Main\EventManager::getInstance();
    $garageEvents->addEventHandler('crm', 'onEntityDetailsTabsInitialized', [\Otus\Garage\Events::class, 'tabs']);
    $garageEvents->addEventHandlerCompatible(
        'crm',
        'OnBeforeCrmDealAdd',
        [\Otus\Garage\Events::class, 'beforeDealAdd']
    );
    $garageEvents->addEventHandlerCompatible(
        'crm',
        'OnBeforeCrmDealUpdate',
        [\Otus\Garage\Events::class, 'beforeDeal']
    );
    unset($garageEvents);
}
