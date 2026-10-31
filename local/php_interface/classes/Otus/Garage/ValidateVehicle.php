<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Crm\Item;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/** Проверяет и нормализует автомобиль перед сохранением через операцию CRM. */
final class ValidateVehicle extends \Bitrix\Crm\Service\Operation\Action
{
    /**
     * Проверяет владельца и характеристики автомобиля, нормализует поля и формирует название.
     *
     * При создании или смене владельца назначает ответственного из карточки контакта.
     * Марка, модель и номер обязательны; длина значений ограничена 255 символами.
     * Год допустим от 1886 до следующего года, пробег — целое число от 0 до 2147483647.
     * Изменяет переданный Item в памяти; запись в CRM выполняет вызывающая операция.
     * Возникшие внутри проверки исключения преобразуются в ошибки Result.
     *
     * @param Item $item Создаваемый или изменяемый автомобиль с полями Config::OWNER и Config::FIELDS.
     *
     * @return Result Успешный результат либо ошибки, запрещающие сохранение автомобиля.
     */
    public function process(Item $item): Result
    {
        $result = new Result();
        try {
            $owner = Config::referenceId($item->get(Config::OWNER), \CCrmOwnerType::Contact);
            if (!$owner) {
                throw new \RuntimeException(Config::message('OWNER_REQUIRED'));
            }
            $contact = (new Repository($this->getContext()->getUserId()))->contact($owner);
            if ($item->getId() <= 0 || $item->isChanged(Config::OWNER)) {
                $item->setAssignedById($contact->getAssignedById());
            }
            $values = [];
            foreach (Config::FIELDS as $key => $field) {
                $values[$key] = trim((string)$item->get($field));
                if (mb_strlen($values[$key]) > 255) {
                    throw new \RuntimeException(Config::message('TEXT_LONG'));
                }
            }
            if ($values['brand'] === '' || $values['model'] === '' || $values['number'] === '') {
                throw new \RuntimeException(Config::message('CAR_REQUIRED'));
            }
            if (
                !ctype_digit($values['year'])
                || (int) $values['year'] < 1886 || (int) $values['year'] > (int) date('Y') + 1
            ) {
                throw new \RuntimeException(Config::message('YEAR_INVALID'));
            }
            if (!ctype_digit($values['mileage']) || (float)$values['mileage'] > 2147483647) {
                throw new \RuntimeException(Config::message('MILEAGE_INVALID'));
            }
            foreach (Config::FIELDS as $key => $field) {
                $item->set($field, in_array($key, ['year', 'mileage'], true) ? (int)$values[$key] : $values[$key]);
            }
            $item->set(Config::OWNER, (string)$owner);
            $item->setTitle($values['brand'] . ' ' . $values['model']);
        } catch (\Throwable $error) {
            $result->addError(new Error($error->getMessage()));
        }
        return $result;
    }
}
