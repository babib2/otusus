<?php

declare(strict_types=1);

namespace Otus\LastCommunication;

use Closure;
use DateTimeImmutable;
use RuntimeException;

require_once __DIR__ . '/messages.php';

/** Установка поля и обработка создания дела исключительно через REST. */
final class Application
{
	public const FIELD_NAME = 'UF_CRM_LAST_COMMUNICATION';
	public const EVENT_NAME = 'ONCRMACTIVITYADD';

	/**
	 * Принимает функцию REST-вызова, чтобы проверять обработчик без работающего портала.
	 *
	 * @param Closure $call Функция с аргументами method и parameters.
	 */
	public function __construct(private Closure $call)
	{
	}

	/**
	 * Создаёт поле, настраивает формы и подписку; допускает повторный запуск.
	 *
	 * @param string $handlerUrl Публичный URL обработчика.
	 * @param int $userId Администратор, от имени которого выполняются события.
	 * @param array $defaultLayout Штатная форма для ещё не настроенных карточек.
	 * @return void
	 * @throws RuntimeException Если существующее поле несовместимо.
	 */
	public function install(string $handlerUrl, int $userId, array $defaultLayout): void
	{
		$fields = ($this->call)('crm.contact.userfield.list', [
			'filter' => ['FIELD_NAME' => self::FIELD_NAME],
		]);
		if (empty($fields))
		{
			($this->call)('crm.contact.userfield.add', [
				'fields' => [
					'FIELD_NAME' => 'LAST_COMMUNICATION',
					'USER_TYPE_ID' => 'datetime',
					'MULTIPLE' => 'N',
					'MANDATORY' => 'N',
					'SORT' => 10,
					'EDIT_FORM_LABEL' => ['ru' => message('LC_TITLE')],
					'LIST_COLUMN_LABEL' => ['ru' => message('LC_TITLE')],
				],
			]);
		}
		elseif ($fields[0]['USER_TYPE_ID'] !== 'datetime' || $fields[0]['MULTIPLE'] !== 'N')
		{
			throw new RuntimeException(message('LC_FIELD_CONFLICT'));
		}

		$common = ($this->call)('crm.contact.details.configuration.get', ['scope' => 'C']);
		foreach (['C', 'P'] as $scope)
		{
			$layout = $scope === 'C'
				? $common
				: ($this->call)('crm.contact.details.configuration.get', ['scope' => 'P', 'userId' => $userId]);
			$layout = $layout ?: ($common ?: $defaultLayout);
			($this->call)('crm.contact.details.configuration.set', [
				'scope' => $scope,
				'userId' => $userId,
				'data' => self::placeFieldFirst($layout),
			]);
		}

		$bindings = ($this->call)('event.get', []);
		foreach ($bindings as $binding)
		{
			if (strtoupper($binding['event']) === self::EVENT_NAME && ($binding['handler'] ?? '') === $handlerUrl)
			{
				if ((int)$binding['auth_type'] === $userId)
				{
					return;
				}
				($this->call)('event.unbind', [
					'event' => self::EVENT_NAME,
					'handler' => $handlerUrl,
					'auth_type' => (int)$binding['auth_type'],
				]);
			}
		}
		($this->call)('event.bind', [
			'event' => self::EVENT_NAME,
			'handler' => $handlerUrl,
			'auth_type' => $userId,
		]);
	}

	/**
	 * Переносит поле в начало первого раздела, сохраняя остальные поля и их настройки.
	 *
	 * @param array $layout Список разделов из REST или штатной конфигурации CRM.
	 * @return array
	 * @throws RuntimeException При отсутствии исходной формы.
	 */
	public static function placeFieldFirst(array $layout): array
	{
		if (empty($layout))
		{
			throw new RuntimeException(message('LC_NO_LAYOUT'));
		}
		foreach ($layout as &$section)
		{
			$section['elements'] = array_values(array_filter(
				$section['elements'] ?? [],
				static fn(array $field): bool => ($field['name'] ?? '') !== self::FIELD_NAME
			));
		}
		unset($section);
		array_unshift($layout[0]['elements'], ['name' => self::FIELD_NAME, 'optionFlags' => 1]);

		return $layout;
	}

	/**
	 * Обновляет все контакты, непосредственно связанные с новым делом.
	 *
	 * @param int $activityId Идентификатор из data[FIELDS][ID] события.
	 * @return array Идентификаторы обновлённых контактов.
	 */
	public function onActivityAdd(int $activityId): array
	{
		$activity = ($this->call)('crm.activity.get', ['id' => $activityId]);
		$bindings = ($this->call)('crm.activity.binding.list', ['activityId' => $activityId]);
		$bindings[] = ['OWNER_TYPE_ID' => $activity['OWNER_TYPE_ID'], 'OWNER_ID' => $activity['OWNER_ID']];
		foreach ($activity['COMMUNICATIONS'] ?? [] as $communication)
		{
			$bindings[] = [
				'OWNER_TYPE_ID' => $communication['ENTITY_TYPE_ID'] ?? 0,
				'OWNER_ID' => $communication['ENTITY_ID'] ?? 0,
			];
		}

		$contactIds = [];
		foreach ($bindings as $binding)
		{
			$id = (int)($binding['OWNER_ID'] ?? 0);
			if ((int)($binding['OWNER_TYPE_ID'] ?? 0) === 3 && $id > 0)
			{
				$contactIds[$id] = $id;
			}
		}

		$now = (new DateTimeImmutable())->format(DATE_ATOM);
		foreach ($contactIds as $id)
		{
			($this->call)('crm.contact.update', ['id' => $id, 'fields' => [self::FIELD_NAME => $now]]);
		}

		return array_values($contactIds);
	}
}
