<?php

/** Подключает рабочие классы проекта и вкладки гаража в CRM. */

\Bitrix\Main\Loader::registerNamespace('Otus', __DIR__ . '/classes/Otus');

require_once __DIR__ . '/garage_bootstrap.php';

require_once __DIR__ . '/library_bootstrap.php';
