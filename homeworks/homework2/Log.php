<?php

namespace Otus\Homework2;

use Bitrix\Main\Diag\ExceptionHandlerFormatter;
use Bitrix\Main\Diag\FileExceptionHandlerLog;

/**
 * Adds the OTUS marker to every line of the system exception log.
 */
class Log extends FileExceptionHandlerLog
{
	/**
	 * Writes an exception with a timestamp, type and the OTUS marker on every line.
	 *
	 * @param \Throwable $exception Exception to log.
	 * @param int $logType ExceptionHandlerLog type.
	 * @return void
	 */
	public function write($exception, $logType): void
	{
		$text = date('Y-m-d H:i:s') . ' [' . static::logTypeToString($logType) . '] '
			. ExceptionHandlerFormatter::format($exception, false);
		$text = str_replace(["\r\n", "\r"], "\n", rtrim($text, "\r\n"));
		$text = 'OTUS ' . str_replace("\n", "\nOTUS ", $text) . "\n";

		$this->logger->log(static::logTypeToLevel($logType), $text);
	}
}
