<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

/** Предоставляет коды полей гаража, ID типа CRM и локализованные сообщения для PHP и JavaScript. */
final class Config
{
    /** @var string Пространство настроек гаража в Bitrix\Main\Config\Option. */
    public const MODULE = 'otus.garage';

    /** @var string Код поля автомобиля с одиночной привязкой к владельцу-контакту. */
    public const OWNER = 'UF_GARAGE_OWNER';

    /** @var string Код поля сделки с одиночной привязкой к автомобилю. */
    public const DEAL_CAR = 'UF_GARAGE_CAR';

    /** @var array<string, string> Соответствие ключей интерфейса кодам пользовательских полей автомобиля. */
    public const FIELDS = [
        'brand' => 'UF_GARAGE_BRAND', 'model' => 'UF_GARAGE_MODEL',
        'number' => 'UF_GARAGE_NUMBER', 'year' => 'UF_GARAGE_YEAR',
        'color' => 'UF_GARAGE_COLOR', 'mileage' => 'UF_GARAGE_MILEAGE',
        'externalId' => 'UF_GARAGE_EXTERNAL',
    ];

    /**
     * Читает ID типа смарт-процесса автомобилей из настроек текущего портала.
     *
     * @return int ID типа CRM либо 0, если настройка отсутствует.
     */
    public static function typeId(): int
    {
        return (int)Option::get(self::MODULE, 'entity_type_id', '0');
    }

    /**
     * Разбирает одиночную CRM-привязку, отвергая ссылки с префиксом другого типа сущности.
     *
     * Принимает положительный числовой ID или строку с префиксом ожидаемого типа CRM.
     * Существование записи и права доступа не проверяются; массивы и булевы значения отклоняются.
     *
     * @param mixed $value Значение поля CRM-привязки.
     * @param int $type Ожидаемый ID типа сущности CRM для проверки префикса.
     *
     * @return int Извлечённый положительный ID либо 0 при недопустимом формате.
     */
    public static function referenceId(mixed $value, int $type): int
    {
        if (!is_scalar($value) || is_bool($value)) {
            return 0;
        }
        $value = (string)$value;
        if (preg_match('/^[1-9][0-9]*$/D', $value)) {
            return (int)$value;
        }
        $prefix = \CCrmOwnerTypeAbbr::ResolveByTypeID($type) . '_';
        return str_starts_with($value, $prefix)
            && preg_match('/^[1-9][0-9]*$/D', substr($value, strlen($prefix)))
            ? (int)substr($value, strlen($prefix)) : 0;
    }

    /**
     * Загружает языковые фразы и возвращает сообщение с подстановкой значений.
     *
     * @param string $key Суффикс ключа сообщения без префикса OTUS_GARAGE_.
     * @param array<string, int|float|string> $replace Подстановки вида ['#FIELD#' => 'значение'].
     *
     * @return string Локализованный текст либо пустая строка, если ключ не найден.
     */
    public static function message(string $key, array $replace = []): string
    {
        Loc::loadMessages(__FILE__);
        return (string)Loc::getMessage('OTUS_GARAGE_' . $key, $replace);
    }

    /**
     * Собирает языковые фразы интерфейса для передачи в JavaScript вкладки.
     *
     * @return array<string, string> Тексты с ключами TAB, CAR, BRAND и другими суффиксами сообщений.
     *
     * @see self::message()
     */
    public static function messages(): array
    {
        $keys = ['TAB', 'CAR', 'BRAND', 'MODEL', 'NUMBER', 'YEAR', 'COLOR', 'MILEAGE',
            'EXTERNALID', 'ADD', 'EDIT', 'SAVE', 'CANCEL', 'CLOSE', 'MORE', 'EMPTY',
            'NO_HISTORY', 'LOADING', 'ERROR', 'TITLE', 'CREATED', 'STAGE', 'ASSIGNED',
            'AMOUNT', 'PARTS', 'NO_PARTS', 'CHOOSE', 'LINK', 'UNLINK', 'SAVED', 'KM',
            'DIRECTORY', 'HISTORY'];
        return array_combine($keys, array_map([self::class, 'message'], $keys));
    }
}
