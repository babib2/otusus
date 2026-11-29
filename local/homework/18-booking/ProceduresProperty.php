<?php

namespace Otus\Booking18;

use Bitrix\Main\Page\Asset;
use Bitrix\Main\UI\Extension;

final class ProceduresProperty
{
    public static function getUserTypeDescription(): array
    {
        return [
            'PROPERTY_TYPE' => 'S',
            'USER_TYPE' => 'Otus18Procedures',
            'DESCRIPTION' => 'Процедуры запись',
            'GetPublicViewHTML' => [self::class, 'getPublicViewHTML'],
            'GetPublicEditHTML' => [self::class, 'getPropertyFieldHtml'],
            'GetPropertyFieldHtml' => [self::class, 'getPropertyFieldHtml'],
        ];
    }

    public static function loadAssets(): void
    {
        \CJSCore::Init(['ajax', 'popup', 'date']);
        Extension::load(['ui.buttons', 'ui.forms', 'ui.alerts', 'ui.notification']);
        Asset::getInstance()->addJs(Booking::PATH . '/booking.js');
        Asset::getInstance()->addCss(Booking::PATH . '/booking.css');
    }

    /** Значение вычисляется по врачу; вручную заполнять поле не нужно. */
    public static function getPropertyFieldHtml($property, $value, $control): string
    {
        if (empty($property['ELEMENT_ID'])) {
            return 'Процедуры для записи появятся в списке после сохранения врача.';
        }
        return self::getPublicViewHTML($property, $value, $control);
    }

    /** Штатный компонент «Списки» передаёт ID врача в ELEMENT_ID свойства. */
    public static function getPublicViewHTML($property, $value, $control): string
    {
        global $USER;
        $doctorId = (int)($property['ELEMENT_ID'] ?? 0);
        if ($doctorId <= 0 || !$USER || !$USER->IsAdmin()) {
            return '';
        }

        $ids = Booking::iblocks();
        if ((int)$property['IBLOCK_ID'] !== $ids['doctors']) {
            return '';
        }
        $doctor = \CIBlockElement::GetList([], [
            'IBLOCK_ID' => $ids['doctors'], 'ID' => $doctorId, 'ACTIVE' => 'Y',
        ], false, ['nTopCount' => 1], ['ID', 'NAME'])->Fetch();
        if (!$doctor) {
            return '';
        }

        $procedureIds = [];
        $properties = \CIBlockElement::GetProperty($ids['doctors'], $doctorId, [], ['CODE' => 'PROCEDURES']);
        while ($linked = $properties->Fetch()) {
            if ((int)$linked['VALUE'] > 0) {
                $procedureIds[] = (int)$linked['VALUE'];
            }
        }
        if (!$procedureIds) {
            return 'Нет процедур';
        }

        self::loadAssets();
        $procedures = \CIBlockElement::GetList(['NAME' => 'ASC'], [
            'IBLOCK_ID' => $ids['procedures'], 'ID' => $procedureIds,
            'ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'Y',
        ], false, false, ['ID', 'NAME']);
        $links = [];
        while ($procedure = $procedures->Fetch()) {
            $name = htmlspecialcharsbx($procedure['NAME']);
            $links[] = '<a href="#" class="otus18-procedure"'
                . ' data-doctor-id="' . $doctorId . '"'
                . ' data-doctor-name="' . htmlspecialcharsbx($doctor['NAME']) . '"'
                . ' data-procedure-id="' . (int)$procedure['ID'] . '"'
                . ' data-procedure-name="' . $name . '"'
                . ' data-timezone="' . htmlspecialcharsbx(date_default_timezone_get()) . '"'
                . ' data-endpoint="' . Booking::PATH . '/ajax.php">' . $name . '</a>';
        }
        return $links ? implode('<br>', $links) : 'Нет доступных процедур';
    }
}
