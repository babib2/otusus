<?php

/** Подключает классы проекта и обработчики гаража, бронирования и каталога книг. */

\Bitrix\Main\Loader::registerNamespace('Otus', __DIR__ . '/classes/Otus');

require_once __DIR__ . '/garage_bootstrap.php';

require_once dirname(__DIR__) . '/homework/18-booking/bootstrap.php';
require_once __DIR__ . '/library_bootstrap.php';
