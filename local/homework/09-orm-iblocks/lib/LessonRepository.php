<?php

namespace Otus\Homework09;

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Otus\Homework09\Model\LessonTable;

final class LessonRepository
{
	private const CACHE_TTL = 60;
	private const PAGE_SIZE = 20;

	/**
	 * Формирует запрос с ограничением числа строк и выборкой свойств обоих связанных инфоблоков.
	 *
	 * @param int $page Номер страницы, начиная с единицы.
	 * @param bool $useCache Включать ли кэширование результата со связями на 60 секунд.
	 * @return Query
	 */
	public function buildQuery(int $page = 1, bool $useCache = true): Query
	{
		$page = max(1, min($page, 10000));

		return LessonTable::query()
			->registerRuntimeField(new ExpressionField('TOTAL_PRICE', '%s * %s', ['SEATS', 'PRICE']))
			->setSelect([
				'ID', 'CODE', 'TITLE', 'SEATS', 'PRICE', 'COURSE_ID', 'TEACHER_ID', 'TOTAL_PRICE',
				'COURSE_NAME' => 'COURSE.NAME',
				'COURSE_HOURS' => 'COURSE.HOURS.VALUE',
				'COURSE_LEVEL' => 'COURSE.LEVEL.VALUE',
				'TEACHER_NAME' => 'TEACHER.NAME',
				'TEACHER_SPECIALIZATION' => 'TEACHER.SPECIALIZATION.VALUE',
				'TEACHER_EXPERIENCE' => 'TEACHER.EXPERIENCE.VALUE',
			])
			->where('COURSE.ACTIVE', 'Y')
			->where('TEACHER.ACTIVE', 'Y')
			->setOrder(['ID' => 'ASC'])
			->setOffset(($page - 1) * self::PAGE_SIZE)
			->setLimit(self::PAGE_SIZE + 1)
			->setCacheTtl($useCache ? self::CACHE_TTL : 0)
			->cacheJoins(true);
	}

	/**
	 * Получает страницу данных и определяет наличие следующей без отдельного запроса COUNT.
	 *
	 * @param int $page Номер страницы, начиная с единицы.
	 * @param bool $useCache Использовать ли кэширование результатов ORM.
	 * @return array{items: array, hasNext: bool}
	 */
	public function getPage(int $page = 1, bool $useCache = true): array
	{
		$items = $this->buildQuery($page, $useCache)->exec()->fetchAll();
		$hasNext = count($items) > self::PAGE_SIZE;
		if ($hasNext)
		{
			array_pop($items);
		}

		return ['items' => $items, 'hasNext' => $hasNext];
	}
}
