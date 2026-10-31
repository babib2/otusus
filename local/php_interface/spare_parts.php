<?php

/**
 * Шаблон настроек закупок без ID конкретного портала.
 * Для установки скопируйте массив в spare_parts.local.php и заполните значения вручную.
 * Локальный файл исключён из Git и имеет приоритет над этим шаблоном.
 */

$defaults = [
    'entity_type_id' => 0,        // Тип смарт-процесса закупок.
    'category_id' => -1,         // Направление закупок; 0 допустим, если существует на портале.
    'draft_stage' => '',         // Полный код начальной стадии.
    'success_stage' => '',       // Полный код успешной финальной стадии.
    'buyer_group_id' => 0,       // Группа закупщиков.
    'head_group_id' => 0,        // Группа начальников закупок.
    'execution_user_id' => 0,    // Технический исполнитель с правами на заявки и каталог.
    'automatic_field' => 'UF_SP_AUTO_PURCHASE',
    // null — все активные товары и предложения каталога CRM; новые включаются автоматически.
    // Явный список ID допустим для изолированных проверок или ограниченного запуска.
    'product_ids' => null,
    'timezone' => 'UTC',
    'batch_size' => 5,
    'time_budget_seconds' => 8,
    'retry_seconds' => 300,
];

$localFile = __DIR__ . '/spare_parts.local.php';
if (!is_file($localFile)) {
    return $defaults;
}
$localSettings = require $localFile;
if (!is_array($localSettings)) {
    throw new \RuntimeException('spare_parts.local.php должен возвращать массив настроек.');
}
return array_replace($defaults, array_intersect_key($localSettings, $defaults));
