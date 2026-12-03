<?php

use Bitrix\Main\Application;
use Bitrix\Main\Diag\ExceptionHandlerLog;
use Bitrix\Main\Localization\Loc;

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

Loc::loadMessages(__FILE__);
header('Content-Type: text/plain; charset=UTF-8');

$dateTime = date('Y-m-d H:i:s');
$written = file_put_contents(__DIR__ . '/datetime.log', $dateTime . PHP_EOL, FILE_APPEND | LOCK_EX);

if ($written === false)
{
	http_response_code(500);
	echo Loc::getMessage('OTUS_HW2_WRITE_ERROR');
	return;
}

echo Loc::getMessage('OTUS_HW2_WRITTEN', ['#DATETIME#' => $dateTime]) . PHP_EOL;

if (Application::getInstance()->getContext()->getRequest()->getQuery('test_exception') === 'Y')
{
	Application::getInstance()->getExceptionHandler()->writeToLog(
		new RuntimeException(Loc::getMessage('OTUS_HW2_TEST_EXCEPTION')),
		ExceptionHandlerLog::CAUGHT_EXCEPTION
	);
	echo Loc::getMessage('OTUS_HW2_EXCEPTION_WRITTEN') . PHP_EOL;
}
