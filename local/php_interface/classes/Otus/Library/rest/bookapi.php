<?php

declare(strict_types=1);

namespace Otus\Library\Rest;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\EventLog\Internal\EventLogTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\RestException;
use CRestServer;
use Otus\Library\BookService;
use Throwable;

/** Точки входа REST; бизнес-правила находятся в BookService. */
final class BookApi
{
	public const SCOPES = [
		'add' => 'otus.library.create',
		'get' => 'otus.library.read',
		'list' => 'otus.library.read',
		'update' => 'otus.library.update',
		'delete' => 'otus.library.delete',
	];

	/**
	 * Расширяет REST API при событии OnRestServiceBuildDescription.
	 *
	 * @return array Описания методов, сгруппированные по разрешениям.
	 */
	public static function onRestServiceBuildDescription(): array
	{
		$result = [];
		foreach (self::SCOPES as $action => $scope)
		{
			$result[$scope]['otus.library.book.' . $action] = [
				'callback' => [self::class, 'handle'],
				'options' => [],
			];
		}

		return $result;
	}

	/**
	 * Выполняет запрос и связывает входные данные с результатом в журнале.
	 *
	 * @param array $query Параметры без реквизитов авторизации.
	 * @param mixed $start Служебное смещение REST.
	 * @param CRestServer $server Контекст авторизации.
	 * @return array
	 * @throws RestException
	 */
	public static function handle(array $query, mixed $start, CRestServer $server): array
	{
		global $USER;

		$action = substr($server->getMethod(), strlen('otus.library.book.'));
		$started = microtime(true);
		$requestId = bin2hex(random_bytes(16));
		$context = [
			'requestId' => $requestId,
			'operation' => $action,
			'userId' => is_object($USER) ? (int)$USER->GetID() : 0,
			'authType' => $server->getAuthType(),
		];
		$record = $context + ['input' => $query, 'start' => $start];
		try
		{
			$allowed = match ($action)
			{
				'add' => ['fields'],
				'get', 'delete' => ['id'],
				'update' => ['id', 'fields'],
				'list' => ['after', 'limit'],
			};
			BookService::checkKeys($query, $allowed);
			if ($start !== null && $start !== '' && $start !== false)
			{
				BookService::integer($start, 'start', 0, 0);
			}
			$service = new BookService();
			$result = match ($action)
			{
				'add' => $service->add($query['fields'] ?? null),
				'get' => $service->get($query['id'] ?? null),
				'list' => $service->list(
					array_key_exists('after', $query) ? $query['after'] : 0,
					array_key_exists('limit', $query) ? $query['limit'] : 20
				),
				'update' => $service->update($query['id'] ?? null, $query['fields'] ?? null),
				'delete' => $service->delete($query['id'] ?? null),
			};
			$record['result'] = $result;

			return $result + ['requestId' => $requestId];
		}
		catch (Throwable $error)
		{
			[$code, $status] = match (true)
			{
				$error instanceof ArgumentException => ['INVALID_ARGUMENT', CRestServer::STATUS_WRONG_REQUEST],
				$error instanceof AccessDeniedException => ['ACCESS_DENIED', CRestServer::STATUS_FORBIDDEN],
				$error instanceof ObjectNotFoundException => ['BOOK_NOT_FOUND', CRestServer::STATUS_NOT_FOUND],
				default => ['INTERNAL_ERROR', CRestServer::STATUS_INTERNAL],
			};
			$message = $code === 'INTERNAL_ERROR' ? Loc::getMessage('OTUS_LIBRARY_INTERNAL') : $error->getMessage();
			$record['error'] = $code;
			$record['message'] = $message;
			throw new RestException($message . ' [requestId: ' . $requestId . ']', $code, $status);
		}
		finally
		{
			$record['durationMs'] = round((microtime(true) - $started) * 1000, 3);
			self::log($record);
		}
	}

	/**
	 * Записывает запрос и результат в штатный журнал событий Битрикс.
	 * @param array $record Данные обработки одного запроса.
	 * @return void
	 */
	private static function log(array $record): void
	{
		try
		{
			// ORM позволяет задать безопасный URL без секрета входящего вебхука.
			$result = EventLogTable::add([
				'TIMESTAMP_X' => new DateTime(),
				'SEVERITY' => isset($record['error']) ? 'ERROR' : 'INFO',
				'AUDIT_TYPE_ID' => 'OTUS_LIBRARY_REST',
				'MODULE_ID' => 'otus.library',
				'ITEM_ID' => $record['requestId'],
				'USER_ID' => $record['userId'],
				'REQUEST_URI' => '/rest/otus.library.book.' . $record['operation'] . '.json',
				'DESCRIPTION' => json_encode(self::sanitize($record), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
			]);
			if (!$result->isSuccess())
			{
				error_log(Loc::getMessage('OTUS_LIBRARY_LOG_FAILED'));
			}
		}
		catch (Throwable)
		{
			error_log(Loc::getMessage('OTUS_LIBRARY_LOG_FAILED'));
		}
	}

	/**
	 * Маскирует секретные ключи и ограничивает размер вложенных данных.
	 *
	 * @param mixed $value Значение для журнала.
	 * @param int $depth Текущая глубина рекурсии.
	 * @return mixed
	 */
	private static function sanitize(mixed $value, int $depth = 0): mixed
	{
		if ($depth > 6)
		{
			return '[truncated]';
		}
		if (is_array($value))
		{
			$result = [];
			foreach (array_slice($value, 0, 100, true) as $key => $item)
			{
				$secret = preg_match('/^(auth|auth_id|authorization|.*token.*|.*password.*|.*secret.*|cookie)$/i',
					(string)$key);
				$result[mb_substr((string)$key, 0, 128)] = $secret ? '[redacted]' : self::sanitize($item, $depth + 1);
			}
			return $result;
		}
		if (is_string($value))
		{
			$value = preg_replace('~/rest/([0-9]+)/[^/\s]+/~i', '/rest/$1/[redacted]/', $value);
			return mb_substr($value, 0, 12000);
		}

		return is_scalar($value) || $value === null ? $value : '[unsupported]';
	}
}
