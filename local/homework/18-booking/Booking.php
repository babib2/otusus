<?php

namespace Otus\Booking18;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class Booking
{
    public const TYPE = 'lists';
    public const PATH = '/local/homework/18-booking';
    public const CODES = [
        'doctors' => 'otus18_doctors',
        'procedures' => 'otus18_procedures',
        'bookings' => 'otus18_bookings',
    ];

    public static function iblocks(): array
    {
        if (!Loader::includeModule('iblock')) {
            throw new RuntimeException('Не установлен модуль «Информационные блоки».');
        }

        $ids = [];
        foreach (self::CODES as $key => $code) {
            $row = \CIBlock::GetList([], [
                'TYPE' => self::TYPE, 'CODE' => $code, 'CHECK_PERMISSIONS' => 'N',
            ])->Fetch();
            if (!$row) {
                throw new RuntimeException('Не найдены инфоблоки бронирования. Проверьте их наличие в административной части.');
            }
            $ids[$key] = (int)$row['ID'];
        }
        return $ids;
    }

    /** Сохраняет запись из всплывающей формы. Время вводится в часовом поясе PHP-сервера. */
    public static function create(array $data): int
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin()) {
            throw new RuntimeException('Доступ разрешён только администратору.');
        }

        $patient = is_string($data['patient'] ?? null) ? trim($data['patient']) : '';
        $time = is_string($data['time'] ?? null) ? $data['time'] : '';
        $doctorId = filter_var($data['doctorId'] ?? null, FILTER_VALIDATE_INT);
        $procedureId = filter_var($data['procedureId'] ?? null, FILTER_VALIDATE_INT);
        if ($patient === '' || mb_strlen($patient) > 200 || $doctorId <= 0 || $procedureId <= 0) {
            throw new InvalidArgumentException('Заполните ФИО пациента, выберите врача и процедуру. ФИО — до 200 символов.');
        }

        $format = \Bitrix\Main\Type\DateTime::convertFormatToPhp(FORMAT_DATETIME);
        $date = DateTimeImmutable::createFromFormat('!' . $format, $time);
        if (!$date || $date->format($format) !== $time) {
            throw new InvalidArgumentException('Укажите корректную дату и время записи.');
        }
        // Записи учитываются с точностью до минуты, независимо от введённых секунд.
        $date = $date->setTime((int)$date->format('H'), (int)$date->format('i'), 0);
        if ($date <= new DateTimeImmutable()) {
            throw new InvalidArgumentException('Время записи должно быть в будущем.');
        }

        $ids = self::iblocks();
        $doctor = \CIBlockElement::GetList([], [
            'IBLOCK_ID' => $ids['doctors'], 'ID' => $doctorId, 'ACTIVE' => 'Y',
            'PROPERTY_PROCEDURES' => $procedureId,
        ], false, ['nTopCount' => 1], ['ID'])->Fetch();
        $procedure = \CIBlockElement::GetList([], [
            'IBLOCK_ID' => $ids['procedures'], 'ID' => $procedureId, 'ACTIVE' => 'Y',
        ], false, ['nTopCount' => 1], ['ID'])->Fetch();
        if (!$doctor || !$procedure) {
            throw new InvalidArgumentException('Выбранная процедура недоступна у этого врача.');
        }

        // DateTime-свойство Битрикс принимает и хранит этот внутренний формат.
        $storedTime = $date->format('Y-m-d H:i:s');
        $connection = Application::getConnection();
        $lock = 'otus18.booking.' . $doctorId . '.' . $storedTime;
        if (!$connection->lock($lock, 3)) {
            throw new RuntimeException('Это время сейчас бронируют. Повторите попытку.');
        }

        try {
            $busy = \CIBlockElement::GetList([], [
                'IBLOCK_ID' => $ids['bookings'], 'ACTIVE' => 'Y',
                'PROPERTY_DOCTOR' => $doctorId, '=PROPERTY_APPOINTMENT_AT' => $storedTime,
            ], false, ['nTopCount' => 1], ['ID'])->Fetch();
            if ($busy) {
                throw new InvalidArgumentException('На это время у врача уже запланирована процедура. Выберите другое время.');
            }

            $element = new \CIBlockElement();
            $id = $element->Add([
                'IBLOCK_ID' => $ids['bookings'],
                'NAME' => $patient,
                'ACTIVE' => 'Y',
                'PROPERTY_VALUES' => [
                    'PATIENT' => $patient,
                    'APPOINTMENT_AT' => $storedTime,
                    'DOCTOR' => $doctorId,
                    'PROCEDURE' => $procedureId,
                ],
            ]);
            if (!$id) {
                throw new RuntimeException('Не удалось сохранить бронирование: ' . strip_tags($element->LAST_ERROR));
            }
            return (int)$id;
        } finally {
            $connection->unlock($lock);
        }
    }
}
