<?php

declare(strict_types=1);

namespace Otus\Garage;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\PhaseSemantics;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Page\Asset;

/** Подключает гараж к карточкам CRM и проверяет сделки до сохранения. */
final class Events
{
    /**
     * Регистрирует фабрику автомобиля в штатном контейнере, не заменяя фабрики других сущностей.
     *
     * Если тип автомобилей не настроен или отсутствует, регистрация пропускается.
     *
     * @return void
     */
    public static function registerFactory(): void
    {
        $typeId = Config::typeId();
        if ($typeId <= 0) {
            return;
        }
        $type = Container::getInstance()->getTypeByEntityTypeId($typeId);
        if ($type) {
            $identifier = Container::getIdentifierByClassName(\Bitrix\Crm\Service\Factory\Dynamic::class, [$typeId]);
            \Bitrix\Main\DI\ServiceLocator::getInstance()->addInstance($identifier, new VehicleFactory($type));
        }
    }
    /**
     * Добавляет гараж контакту и выбор автомобиля сделке через событие CRM.
     *
     * Подключает ресурсы интерфейса и передаёт в JavaScript контекст карточки и языковые фразы.
     * Повторная вкладка не добавляется; для несохранённых и неподдерживаемых сущностей изменений нет.
     *
     * @param Event $event Событие onEntityDetailsTabsInitialized с entityTypeID, entityID и массивом tabs.
     *
     * @return EventResult|null Обновлённый список вкладок либо null, если изменять карточку не требуется.
     */
    public static function tabs(Event $event): ?EventResult
    {
        $type = (int)$event->getParameter('entityTypeID');
        $id = (int)$event->getParameter('entityID');
        if (
            $id <= 0 || Config::typeId() <= 0
            || !in_array($type, [\CCrmOwnerType::Contact, \CCrmOwnerType::Deal], true)
        ) {
            return null;
        }
        $tabs = $event->getParameter('tabs');
        foreach ($tabs as $tab) {
            if ($tab['id'] === 'otus_garage') {
                return null;
            }
        }
        \CJSCore::Init(['ajax', 'popup']);
        \Bitrix\Main\UI\Extension::load(['ui.buttons']);
        Asset::getInstance()->addJs('/local/js/otus/garage/garage.js');
        Asset::getInstance()->addCss('/local/js/otus/garage/garage.css');
        $root = 'otus-garage-' . $type . '-' . $id;
        $options = \Bitrix\Main\Web\Json::encode([
            'contactId' => $type === \CCrmOwnerType::Contact ? $id : 0,
            'dealId' => $type === \CCrmOwnerType::Deal ? $id : 0, 'messages' => Config::messages(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $tabs[] = ['id' => 'otus_garage', 'name' => Config::message($type === \CCrmOwnerType::Contact ? 'TAB' : 'CAR'),
            'html' => '<div id="' . $root . '" class="otus-garage"></div>'
                . '<script>BX.ready(function(){OtusGarage.mount("' . $root . '",'
                . $options . ');});</script>',
        ];
        return new EventResult(EventResult::SUCCESS, ['tabs' => $tabs]);
    }

    /**
     * Проверяет новый заказ до записи, включая создание сразу на финальной стадии.
     *
     * Обработчик OnBeforeCrmDealAdd явно передаёт признак создания: наличие ID во входных
     * данных не должно превращать проверку новой сделки в проверку редактирования.
     *
     * @param array<string, mixed> $fields Поля создаваемой сделки; при отказе дополняются RESULT_MESSAGE.
     *
     * @return bool true разрешает создание; false отменяет его с сообщением в RESULT_MESSAGE.
     *
     * @see self::beforeDeal()
     */
    public static function beforeDealAdd(array &$fields): bool
    {
        return self::beforeDeal($fields, true);
    }

    /**
     * Проверяет владельца автомобиля и не допускает повторный открытый заказ, включая сохранение через REST.
     *
     * Проверяет доступ текущего пользователя к автомобилю и его владельцу, принадлежность машины
     * одному из контактов сделки. При частичном обновлении недостающие поля берёт из существующей сделки.
     * Контроль открытых заказов выполняется при создании, смене автомобиля у нефинальной сделки
     * или переходе из финальной стадии в нефинальную. Обычное редактирование и закрытие не блокируются
     * проверкой повторных заказов. Сделки без автомобиля и портал без установленного гаража пропускаются.
     * Исключения внутри проверки перехватываются: их сообщение передаётся CRM через RESULT_MESSAGE.
     *
     * @param array<string, mixed> $fields Поля сделки по ссылке; для изменения нужен ID существующей сделки.
     *     Используются UF_GARAGE_CAR, CONTACT_BINDINGS/CONTACT_IDS/CONTACT_ID, STAGE_ID и CATEGORY_ID.
     * @param bool $creating true только из обработчика создания, false из OnBeforeCrmDealUpdate.
     *
     * @return bool true разрешает сохранение; false отменяет его с сообщением в RESULT_MESSAGE.
     *
     * @see OpenOrderGuard::check()
     */
    public static function beforeDeal(array &$fields, bool $creating = false): bool
    {
        if (Config::typeId() <= 0) {
            return true;
        }
        $hasCar = array_key_exists(Config::DEAL_CAR, $fields);
        $hasContacts = isset($fields['CONTACT_IDS'])
            || isset($fields['CONTACT_BINDINGS']) || array_key_exists('CONTACT_ID', $fields);
        $hasStage = array_key_exists('STAGE_ID', $fields) || array_key_exists('CATEGORY_ID', $fields);
        if (!$hasCar && !$hasContacts && !$hasStage) {
            return true;
        }
        try {
            $factory = Container::getInstance()->getFactory(\CCrmOwnerType::Deal);
            $old = !$creating && !empty($fields['ID']) ? $factory->getItem((int)$fields['ID']) : null;
            $value = $hasCar ? $fields[Config::DEAL_CAR] : $old?->get(Config::DEAL_CAR);
            if ($value === null || $value === '' || $value === false || $value === 0 || $value === '0') {
                return true;
            }
            $carId = Config::referenceId($value, Config::typeId());
            $repo = new Repository(Container::getInstance()->getContext()->getUserId());
            $car = $repo->readable(Config::typeId(), $carId);
            if (isset($fields['CONTACT_BINDINGS'])) {
                $contacts = array_column($fields['CONTACT_BINDINGS'], 'CONTACT_ID');
            } elseif (isset($fields['CONTACT_IDS'])) {
                $contacts = $fields['CONTACT_IDS'];
            } elseif (array_key_exists('CONTACT_ID', $fields)) {
                $contacts = [$fields['CONTACT_ID']];
            } else {
                $contacts = $old?->getContactIds() ?? [];
            }
            $owner = Config::referenceId($car->get(Config::OWNER), \CCrmOwnerType::Contact);
            if (!in_array($owner, array_map('intval', $contacts), true)) {
                throw new \RuntimeException(Config::message('WRONG_OWNER'));
            }
            $repo->contact($owner);
            $oldCarId = $old ? Config::referenceId($old->get(Config::DEAL_CAR), Config::typeId()) : 0;
            $wasFinal = $old && PhaseSemantics::isFinal(
                $factory->getStageFromCategory($old->getCategoryId(), $old->getStageId())?->getSemantics() ?? ''
            );
            $stage = $factory->getStageFromCategory(
                (int) ($fields['CATEGORY_ID'] ?? $old?->getCategoryId() ?? 0),
                (string) ($fields['STAGE_ID'] ?? $old?->getStageId() ?? '')
            );
            $isFinal = $stage && PhaseSemantics::isFinal($stage->getSemantics());
            if ($creating || (!$isFinal && ($oldCarId !== $carId || $wasFinal))) {
                OpenOrderGuard::check($carId, $old?->getId() ?? 0);
            }
            return true;
        } catch (\Throwable $error) {
            $fields['RESULT_MESSAGE'] = $error->getMessage();
            return false;
        }
    }
}
