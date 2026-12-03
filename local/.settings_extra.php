<?php

$settings = require \Bitrix\Main\Loader::getLocal('.settings.php');
$exceptionHandling = $settings['exception_handling'] ?? ['value' => []];
$exceptionHandling['value']['log'] = [
	'class_name' => \Otus\Homework2\Log::class,
	'required_file' => '../homeworks/homework2/Log.php',
	'settings' => [
		'file' => 'homeworks/homework2/exceptions.log',
		'log_size' => 1000000,
	],
];

return [
	'exception_handling' => $exceptionHandling,
];
