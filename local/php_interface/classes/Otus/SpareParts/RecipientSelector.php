<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Main\UserGroupTable;
use Bitrix\Main\Type\DateTime;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

/** Правило текущего БП: по очереди, пропустить отсутствующих, резерв — начальник. */
class RecipientSelector
{
    /**
     * Выбирает ответственного по группам сотрудников и последней автозаявке.
     *
     * Учитывает активность пользователей, сроки членства и график отсутствий.
     * При отсутствии доступных закупщиков использует группу начальников.
     *
     * @param array<string, mixed> $config ID групп закупщиков и начальников, настройки смарт-процесса и поля
     * автозаявки.
     *
     * @return int ID выбранного закупщика или начальника.
     *
     * @throws RuntimeException Если подходящего получателя нет.
     */
    public function select(array $config): int
    {
        $buyers = $this->activeMembers($config['buyer_group_id']);
        $heads = $this->activeMembers($config['head_group_id']);
        $last = $buyers ? Container::getInstance()->getFactory($config['entity_type_id'])->getItems([
            'select' => ['ID', 'ASSIGNED_BY_ID'],
            'filter' => [
                '@ASSIGNED_BY_ID' => $buyers, '=CATEGORY_ID' => $config['category_id'],
                '=' . $config['automatic_field'] => 1,
            ],
            'order' => ['ID' => 'DESC'],
            'limit' => 1,
        ]) : [];
        return self::choose(
            $buyers,
            $heads,
            static fn(int $id): bool => (bool)\CIntranetUtils::IsUserAbsent($id),
            isset($last[0]) ? (int)$last[0]->getAssignedById() : 0
        );
    }

    /**
     * Выбирает следующего доступного закупщика по возрастанию ID с возвратом к началу.
     *
     * Если доступных закупщиков нет, возвращает начальника с наименьшим ID.
     * Отсутствие начальника не проверяется, как и в существующем бизнес-процессе.
     *
     * @param list<int> $buyers ID активных участников группы закупщиков.
     * @param list<int> $heads ID активных участников группы начальников.
     * @param callable(int): bool $isAbsent Проверка отсутствия сотрудника; true означает отсутствие.
     * @param int $lastBuyer ID последнего ответственного закупщика или 0 при отсутствии истории.
     *
     * @return int ID выбранного сотрудника.
     *
     * @throws RuntimeException Если доступных закупщиков и начальников нет.
     */
    public static function choose(array $buyers, array $heads, callable $isAbsent, int $lastBuyer): int
    {
        Loc::loadMessages(__FILE__);
        $available = array_values(array_filter($buyers, static fn(int $id): bool => !$isAbsent($id)));
        sort($available, SORT_NUMERIC);
        foreach ($available as $id) {
            if ($id > $lastBuyer) {
                return $id;
            }
        }
        if ($available) {
            return $available[0];
        }
        sort($heads, SORT_NUMERIC);
        if ($heads) {
            // Как в БП: SkipAbsentReserve=N, начальник получает и во время своего отсутствия.
            return $heads[0];
        }
        throw new RuntimeException((string)Loc::getMessage('OTUS_SP_RECIPIENT_UNAVAILABLE'));
    }

    /**
     * Получает активных пользователей с действующим членством в группе.
     *
     * @param int $groupId ID группы пользователей Битрикс.
     *
     * @return list<int> ID сотрудников по возрастанию; пустой список, если участников нет.
     */
    private function activeMembers(int $groupId): array
    {
        if ($groupId <= 0 || $groupId === 2) {
            return [];
        }
        $now = new DateTime();
        $users = UserGroupTable::getList([
            'select' => ['USER_ID'],
            'filter' => [
                '=GROUP_ID' => $groupId,
                '=GROUP.ACTIVE' => 'Y',
                '=USER.ACTIVE' => 'Y',
                ['LOGIC' => 'OR', ['=DATE_ACTIVE_FROM' => null], ['<=DATE_ACTIVE_FROM' => $now]],
                ['LOGIC' => 'OR', ['=DATE_ACTIVE_TO' => null], ['>=DATE_ACTIVE_TO' => $now]],
            ],
            'order' => ['USER_ID' => 'ASC'],
        ])->fetchAll();
        return array_map('intval', array_column($users, 'USER_ID'));
    }
}
