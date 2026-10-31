<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\Operation;

/** Расширяет штатную фабрику смарт-процесса проверками автомобилей перед созданием и изменением. */
final class VehicleFactory extends \Bitrix\Crm\Service\Factory\Dynamic
{
    /**
     * Дополняет штатную операцию создания проверкой автомобиля перед записью.
     *
     * Сначала применяет настройки родительской фабрики, затем регистрирует ValidateVehicle.
     * Проверка действует при создании через карточку, PHP API и REST, использующих эту фабрику.
     *
     * @param Operation $operation Настраиваемая операция создания автомобиля.
     *
     * @return void
     */
    protected function configureAddOperation(Operation $operation): void
    {
        parent::configureAddOperation($operation);
        $operation->addAction(Operation::ACTION_BEFORE_SAVE, new ValidateVehicle());
    }

    /**
     * Возвращает штатную операцию изменения с проверкой автомобиля и формированием названия до сохранения.
     *
     * Метод только подготавливает операцию; вызывающий код запускает её через launch().
     *
     * @param Item $item Автомобиль с подготовленными изменениями полей.
     * @param Context|null $context Контекст выполнения; null использует штатный контекст фабрики.
     *
     * @return Operation\Update Операция изменения с действием ValidateVehicle перед записью.
     */
    public function getUpdateOperation(Item $item, Context $context = null): Operation\Update
    {
        return parent::getUpdateOperation($item, $context)
            ->addAction(Operation::ACTION_BEFORE_SAVE, new ValidateVehicle());
    }
}
