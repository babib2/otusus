<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

/**
 * Читает конфигурацию автоматических закупок и подключает используемые модули Битрикс.
 *
 * Привязки заполняются вручную в spare_parts.local.php; настройки из БД не используются.
 * Загрузка массива не проверяет существование сущностей и права; это делает Agent::validate().
 *
 * @see Agent::validate()
 */
final class Settings
{
    /**
     * Читает шаблон spare_parts.php с переопределениями из spare_parts.local.php.
     * Существование сущностей и права проверяет Agent::validate().
     *
     * @return array<string, mixed> Настройки текущего портала.
     */
    public static function load(): array
    {
        return require dirname(__DIR__, 3) . '/spare_parts.php';
    }

    /**
     * Подключает модули crm, catalog, iblock, im и intranet.
     *
     * @return void
     *
     * @throws RuntimeException Если хотя бы один необходимый модуль не подключён.
     */
    public static function modules(): void
    {
        Loc::loadMessages(__FILE__);
        foreach (['crm', 'catalog', 'iblock', 'im', 'intranet'] as $module) {
            if (!Loader::includeModule($module)) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_SETTINGS_MODULE', ['#MODULE#' => $module]));
            }
        }
    }
}
