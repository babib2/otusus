<?php

declare(strict_types=1);

namespace Otus\LastCommunication;

/**
 * Возвращает языковую фразу без загрузки ядра Битрикс в обработчике событий.
 *
 * @param string $code Код фразы из lang/ru/messages.php.
 * @param array<string, string> $replacements Значения для подстановки в текст фразы.
 * @return string Языковая фраза с выполненными подстановками.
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
