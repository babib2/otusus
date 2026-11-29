<?php

declare(strict_types=1);

namespace Otus\Library\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields;
use Bitrix\Main\Localization\Loc;

/** Собственная таблица книг; внешних ключей к прикладным сущностям портала нет. */
final class BookTable extends DataManager
{
	/**
	 * Возвращает имя отдельной таблицы книг.
	 *
	 * @return string
	 */
	public static function getTableName(): string
	{
		return 'b_otus_library_book';
	}

	/**
	 * Описывает поля сущности D7 ORM.
	 *
	 * @return Fields\Field[]
	 */
	public static function getMap(): array
	{
		return [
			(new Fields\IntegerField('ID'))->configurePrimary()->configureAutocomplete()
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_ID')),
			(new Fields\StringField('TITLE'))->configureRequired()->configureSize(255)
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_TITLE')),
			(new Fields\StringField('AUTHOR'))->configureRequired()->configureSize(255)
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_AUTHOR')),
			(new Fields\IntegerField('PUBLICATION_YEAR'))->configureRequired()
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_YEAR')),
			(new Fields\TextField('DESCRIPTION'))->configureDefaultValue('')
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_BOOK_DESCRIPTION')),
			(new Fields\DatetimeField('CREATED_AT'))->configureRequired()
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_CREATED_AT')),
			(new Fields\DatetimeField('UPDATED_AT'))->configureRequired()
				->configureTitle(Loc::getMessage('OTUS_LIBRARY_UPDATED_AT')),
		];
	}
}
