<?php

namespace Otus\Homework09\Model;

use Bitrix\Iblock\Elements\ElementOtusHw09CoursesTable;
use Bitrix\Iblock\Elements\ElementOtusHw09TeachersTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Fields\Validators\RangeValidator;
use Bitrix\Main\ORM\Query\Join;

final class LessonTable extends DataManager
{
	/**
	 * Возвращает имя отдельной таблицы задания 9.
	 *
	 * @return string
	 */
	public static function getTableName(): string
	{
		return 'b_otus_hw09_lesson';
	}

	/**
	 * Описывает скалярные поля и связи с элементами двух инфоблоков по их первичным ключам.
	 *
	 * @return array
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new StringField('CODE'))->configureRequired()->configureSize(64)
				->addValidator(new LengthValidator(1, 64)),
			(new StringField('TITLE'))->configureRequired()->configureSize(255)
				->configureTitle(Loc::getMessage('OTUS_HW09_LESSON'))
				->addValidator(new LengthValidator(1, 255)),
			(new IntegerField('SEATS'))->configureRequired()
				->configureTitle(Loc::getMessage('OTUS_HW09_SEATS'))
				->addValidator(new RangeValidator(1, 1000)),
			(new IntegerField('PRICE'))->configureRequired()
				->configureTitle(Loc::getMessage('OTUS_HW09_PRICE'))
				->addValidator(new RangeValidator(0, 1000000)),
			(new IntegerField('COURSE_ID'))->configureRequired()
				->addValidator([self::class, 'validateCourse']),
			(new IntegerField('TEACHER_ID'))->configureRequired()
				->addValidator([self::class, 'validateTeacher']),
			(new Reference(
				'COURSE',
				ElementOtusHw09CoursesTable::getEntity(),
				Join::on('this.COURSE_ID', 'ref.ID')
					->where('ref.IBLOCK_ID', ElementOtusHw09CoursesTable::getEntity()->getIblock()->getId())
			))->configureJoinType('inner'),
			(new Reference(
				'TEACHER',
				ElementOtusHw09TeachersTable::getEntity(),
				Join::on('this.TEACHER_ID', 'ref.ID')
					->where('ref.IBLOCK_ID', ElementOtusHw09TeachersTable::getEntity()->getIblock()->getId())
			))->configureJoinType('inner'),
		];
	}

	/**
	 * Отклоняет ссылки на отсутствующие элементы или элементы другого инфоблока.
	 *
	 * @param mixed $value Идентификатор элемента инфоблока курсов.
	 * @return bool|string
	 */
	public static function validateCourse($value)
	{
		return ElementOtusHw09CoursesTable::getByPrimary((int)$value, ['select' => ['ID']])->fetch()
			? true : Loc::getMessage('OTUS_HW09_INVALID_COURSE');
	}

	/**
	 * Отклоняет ссылки на отсутствующие элементы или элементы другого инфоблока.
	 *
	 * @param mixed $value Идентификатор элемента инфоблока преподавателей.
	 * @return bool|string
	 */
	public static function validateTeacher($value)
	{
		return ElementOtusHw09TeachersTable::getByPrimary((int)$value, ['select' => ['ID']])->fetch()
			? true : Loc::getMessage('OTUS_HW09_INVALID_TEACHER');
	}
}
