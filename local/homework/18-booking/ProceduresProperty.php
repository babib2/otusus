<?php

namespace Otus\Booking18;

use Bitrix\Main\Page\Asset;
use Bitrix\Main\UI\Extension;

final class ProceduresProperty
{
    public static function getUserTypeDescription(): array
    {
        // Штатный редактор привязки к элементам; собственный публичный вывод.
        $description = \CIBlockPropertyElementList::GetUserTypeDescription();
        $description['USER_TYPE'] = 'Otus18Procedures';
        $description['DESCRIPTION'] = 'Процедуры врача (запись на приём)';
        $description['GetPublicViewHTML'] = [self::class, 'getPublicViewHTML'];
        return $description;
    }

    public static function loadAssets(): void
    {
        \CJSCore::Init(['ajax', 'popup']);
        Extension::load(['ui.buttons', 'ui.forms', 'ui.alerts', 'ui.notification']);
        Asset::getInstance()->addJs(Booking::PATH . '/booking.js');
        Asset::getInstance()->addCss(Booking::PATH . '/booking.css');
    }

    /** Для каждого связанного элемента возвращает кнопку открытия формы записи. */
    public static function getPublicViewHTML($property, $value, $control): string
    {
        $procedureId = (int)($value['VALUE'] ?? 0);
        $procedure = \CIBlockElement::GetList([], [
            'IBLOCK_ID' => (int)$property['LINK_IBLOCK_ID'],
            'ID' => $procedureId,
            'ACTIVE' => 'Y',
            'CHECK_PERMISSIONS' => 'Y',
        ], false, ['nTopCount' => 1], ['ID', 'NAME'])->Fetch();
        if (!$procedure) {
            return '';
        }

        $name = htmlspecialcharsbx($procedure['NAME']);
        $doctorId = (int)($control['DOCTOR_ID'] ?? 0);
        if ($doctorId <= 0) {
            return $name;
        }
        self::loadAssets();

        return '<button type="button" class="ui-btn ui-btn-light-border otus18-procedure"'
            . ' data-doctor-id="' . $doctorId . '"'
            . ' data-doctor-name="' . htmlspecialcharsbx($control['DOCTOR_NAME'] ?? '') . '"'
            . ' data-procedure-id="' . $procedureId . '"'
            . ' data-procedure-name="' . $name . '"'
            . ' data-timezone="' . htmlspecialcharsbx(date_default_timezone_get()) . '"'
            . ' data-endpoint="' . Booking::PATH . '/ajax.php">' . $name . '</button>';
    }
}
