<?php

declare(strict_types=1);

namespace Otus\LastCommunication;

/**
 * Возвращает языковую фразу автономного REST-приложения без загрузки ядра в обработчике.
 *
 * @param string $code Код фразы из lang/ru/messages.php.
 * @param array $replacements Подстановки в тексте.
 * @return string
 */
function message(string $code, array $replacements = []): string
{
	static $messages = null;
	if ($messages === null)
	{
		$MESS = [];
		require __DIR__ . '/lang/ru/messages.php';
		$messages = $MESS;
	}

	return strtr($messages[$code] ?? $code, $replacements);
}
