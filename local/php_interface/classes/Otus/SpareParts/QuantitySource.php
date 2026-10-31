<?php

declare(strict_types=1);

namespace Otus\SpareParts;

/**
 * Определяет контракт источника абсолютного остатка для учебной синхронизации запчастей.
 *
 * Ошибка получения данных передаётся исключением, а не значением 0: ноль запускает закупку.
 * Рабочая реализация — RandomOrgClient; для проверки алгоритма можно передать другой источник в Agent.
 *
 * @see RandomOrgClient
 * @see Agent::__construct()
 */
interface QuantitySource
{
    /**
     * Получает текущее количество запчасти из внешнего источника.
     *
     * @return int Абсолютный остаток от 0 до 10 включительно.
     *
     * @throws \RuntimeException Если количество не удалось получить или проверить.
     */
    public function fetch(): int;
}
