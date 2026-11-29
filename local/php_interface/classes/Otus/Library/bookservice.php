<?php

declare(strict_types=1);

namespace Otus\Library;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Type\DateTime;
use Otus\Library\Model\BookTable;
use RuntimeException;

/** CRUD книг: проверка прав и полей, затем работа с собственной ORM-таблицей. */
final class BookService
{
	private const FIELD_MAP = [
		'title' => 'TITLE',
		'author' => 'AUTHOR',
		'year' => 'PUBLICATION_YEAR',
		'description' => 'DESCRIPTION',
	];

	/**
	 * Возвращает одну книгу либо сообщает об отсутствии.
	 *
	 * @param mixed $id Идентификатор книги.
	 * @return array
	 * @throws ArgumentException|AccessDeniedException|ObjectNotFoundException
	 */
	public function get(mixed $id): array
	{
		self::checkAccess();
		$id = self::integer($id, 'id');
		$row = BookTable::getByPrimary($id)->fetch();
		if (!$row)
		{
			throw new ObjectNotFoundException(Loc::getMessage('OTUS_LIBRARY_NOT_FOUND'));
		}

		return $this->export($row);
	}

	/**
	 * Проверяет входные данные и создаёт книгу.
	 *
	 * @param mixed $fields Поля входящего запроса.
	 * @return array Сохранённая книга.
	 * @throws ArgumentException|AccessDeniedException|RuntimeException
	 */
	public function add(mixed $fields): array
	{
		self::checkAccess();
		$data = $this->map(self::fields($fields, true));
		$data['CREATED_AT'] = new DateTime();
		$data['UPDATED_AT'] = new DateTime();
		$result = BookTable::add($data);
		if (!$result->isSuccess())
		{
			throw new RuntimeException(Loc::getMessage('OTUS_LIBRARY_STORAGE'));
		}

		return $this->get((int)$result->getId());
	}

	/**
	 * Изменяет только переданные поля существующей книги.
	 *
	 * @param mixed $id Идентификатор книги.
	 * @param mixed $fields Поля входящего запроса для изменения.
	 * @return array Сохранённая книга.
	 * @throws ArgumentException|AccessDeniedException|ObjectNotFoundException
	 * @throws RuntimeException
	 */
	public function update(mixed $id, mixed $fields): array
	{
		self::checkAccess();
		$id = self::integer($id, 'id');
		$data = $this->map(self::fields($fields, false));
		$this->get($id);
		$data['UPDATED_AT'] = new DateTime();
		$result = BookTable::update($id, $data);
		if (!$result->isSuccess())
		{
			throw new RuntimeException(Loc::getMessage('OTUS_LIBRARY_STORAGE'));
		}

		return $this->get($id);
	}

	/**
	 * Удаляет существующую книгу.
	 *
	 * @param mixed $id Идентификатор книги.
	 * @return array{id: int, deleted: bool}
	 * @throws ArgumentException|AccessDeniedException|ObjectNotFoundException
	 * @throws RuntimeException
	 */
	public function delete(mixed $id): array
	{
		self::checkAccess();
		$id = self::integer($id, 'id');
		$this->get($id);
		$result = BookTable::delete($id);
		if (!$result->isSuccess())
		{
			throw new RuntimeException(Loc::getMessage('OTUS_LIBRARY_STORAGE'));
		}

		return ['id' => $id, 'deleted' => true];
	}

	/**
	 * Читает страницу книг с устойчивым курсором по ID.
	 *
	 * @param mixed $after Последний ID предыдущей страницы; 0 для первой.
	 * @param mixed $limit Размер страницы.
	 * @return array{items: array, nextCursor: int|null}
	 * @throws ArgumentException|AccessDeniedException
	 */
	public function list(mixed $after = 0, mixed $limit = 20): array
	{
		self::checkAccess();
		$after = self::integer($after, 'after', 0);
		$limit = self::integer($limit, 'limit', 1, 100);
		$rows = BookTable::getList([
			'filter' => ['>ID' => $after],
			'order' => ['ID' => 'ASC'],
			'limit' => $limit + 1,
		])->fetchAll();
		$more = count($rows) > $limit;
		$items = array_map([$this, 'export'], array_slice($rows, 0, $limit));

		return ['items' => $items, 'nextCursor' => $more ? end($items)['id'] : null];
	}

	/**
	 * Преобразует публичные имена полей в имена ORM.
	 *
	 * @param array $fields Проверенные поля книги.
	 * @return array
	 */
	private function map(array $fields): array
	{
		$result = [];
		foreach ($fields as $name => $value)
		{
			$result[self::FIELD_MAP[$name]] = $value;
		}

		return $result;
	}

	/**
	 * Формирует стабильный публичный формат книги.
	 *
	 * @param array $row Строка ORM.
	 * @return array
	 */
	private function export(array $row): array
	{
		return [
			'id' => (int)$row['ID'],
			'title' => $row['TITLE'],
			'author' => $row['AUTHOR'],
			'year' => (int)$row['PUBLICATION_YEAR'],
			'description' => (string)$row['DESCRIPTION'],
			'createdAt' => $row['CREATED_AT']->format(DATE_ATOM),
			'updatedAt' => $row['UPDATED_AT']->format(DATE_ATOM),
		];
	}
	/**
	 * Разрешает доступ к учебному каталогу только администратору.
	 *
	 * @return void
	 * @throws AccessDeniedException
	 */
	public static function checkAccess(): void
	{
		global $USER;

		if (is_object($USER) && $USER->IsAuthorized() && $USER->IsAdmin())
		{
			return;
		}

		throw new AccessDeniedException(Loc::getMessage('OTUS_LIBRARY_DENIED'));
	}
	/**
	 * Запрещает неизвестные параметры запроса или поля сущности.
	 *
	 * @param array $values Входные значения.
	 * @param string[] $allowed Разрешённые имена.
	 * @return void
	 * @throws ArgumentException
	 */
	public static function checkKeys(array $values, array $allowed): void
	{
		foreach (array_keys($values) as $key)
		{
			if (!in_array($key, $allowed, true))
			{
				throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_UNKNOWN_FIELD', [
					'#FIELD#' => mb_substr((string)$key, 0, 80),
				]));
			}
		}
	}

	/**
	 * Принимает целое число или его десятичную строку без неявного округления.
	 *
	 * @param mixed $value Исходное значение.
	 * @param string $field Имя параметра.
	 * @param int $min Минимальное значение.
	 * @param int $max Максимальное значение.
	 * @return int
	 * @throws ArgumentException
	 */
	public static function integer(mixed $value, string $field, int $min = 1, int $max = 2147483647): int
	{
		if ((!is_int($value) && !is_string($value))
			|| !preg_match('/^(0|[1-9][0-9]*)$/D', (string)$value)
			|| strlen((string)$value) > 10
			|| (int)$value < $min
			|| (int)$value > $max)
		{
			throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_INTEGER', [
				'#FIELD#' => $field,
				'#MIN#' => (string)$min,
				'#MAX#' => (string)$max,
			]));
		}

		return (int)$value;
	}

	/**
	 * Нормализует поля создания или частичного изменения книги.
	 *
	 * @param mixed $values Объект fields из запроса.
	 * @param bool $create Требовать все обязательные поля при создании.
	 * @return array<string, int|string> Только переданные и проверенные поля.
	 * @throws ArgumentException
	 */
	private static function fields(mixed $values, bool $create): array
	{
		if (!is_array($values) || !$values || array_is_list($values))
		{
			throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_FIELDS_REQUIRED'));
		}
		self::checkKeys($values, ['title', 'author', 'year', 'description']);
		$result = [];
		foreach (['title' => 255, 'author' => 255, 'description' => 10000] as $field => $max)
		{
			if (!array_key_exists($field, $values))
			{
				if ($create && $field !== 'description')
				{
					throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_REQUIRED', ['#FIELD#' => $field]));
				}
				continue;
			}
			$value = $values[$field];
			if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max
				|| str_contains($value, "\0"))
			{
				throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_TEXT', [
					'#FIELD#' => $field, '#MAX#' => (string)$max,
				]));
			}
			$value = trim($value);
			if ($value === '' && $field !== 'description')
			{
				throw new ArgumentException(Loc::getMessage('OTUS_LIBRARY_REQUIRED', ['#FIELD#' => $field]));
			}
			$result[$field] = $value;
		}
		if ($create || array_key_exists('year', $values))
		{
			$result['year'] = self::integer($values['year'] ?? null, 'year', 1, (int)date('Y') + 1);
		}

		return $result;
	}
}
