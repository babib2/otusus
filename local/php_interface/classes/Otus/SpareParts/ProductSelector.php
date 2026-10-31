<?php

declare(strict_types=1);

namespace Otus\SpareParts;

use Bitrix\Catalog\ProductTable;
use Bitrix\Main\Localization\Loc;
use RuntimeException;

/** Выбирает все запчасти каталога CRM без зависимости от вручную перечисленных ID. */
final class ProductSelector
{
    /**
     * Проверяет необязательное ограничение выборки.
     *
     * @param mixed $ids null — весь каталог; непустой список положительных ID — ограничение.
     * @throws RuntimeException Если явный список пуст или содержит некорректный ID.
     */
    public static function validate(mixed $ids): void
    {
        Loc::loadMessages(__FILE__);
        if ($ids === null) {
            return;
        }
        if (!is_array($ids) || !$ids || !array_is_list($ids)) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_SELECTOR_LIST'));
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new RuntimeException((string)Loc::getMessage('OTUS_SP_SELECTOR_ID'));
            }
        }
    }

    /**
     * Читает актуальные ID без кеширования списка между проходами.
     *
     * Включает активные обычные товары основного каталога CRM и предложения связанного
     * инфоблока. Услуги, наборы, неактивные элементы и родительские SKU не выбираются.
     * Нулевой остаток и AVAILABLE=N не исключают товар: именно ему может требоваться закупка.
     * Явное ограничение сохранено для диагностики и проверок на временных товарах.
     *
     * @param list<int>|null $ids Явное ограничение либо null для всего каталога.
     * @return list<int> ID по возрастанию; пустой список, если подходящих товаров нет.
     * @throws RuntimeException Если ограничение некорректно или каталог CRM не настроен.
     */
    public static function ids(?array $ids = null): array
    {
        self::validate($ids);
        if ($ids !== null) {
            $ids = array_values(array_unique($ids));
            sort($ids, SORT_NUMERIC);
            return $ids;
        }

        $catalogId = (int)\CCrmCatalog::GetDefaultID();
        if ($catalogId <= 0) {
            throw new RuntimeException((string)Loc::getMessage('OTUS_SP_SELECTOR_CATALOG'));
        }
        $catalogIds = [$catalogId];
        $offers = \CCatalogSku::GetInfoByProductIBlock($catalogId);
        if ($offers && (int)$offers['IBLOCK_ID'] > 0) {
            $catalogIds[] = (int)$offers['IBLOCK_ID'];
        }
        $rows = ProductTable::getList([
            'select' => ['ID'],
            'filter' => [
                '@IBLOCK_ELEMENT.IBLOCK_ID' => $catalogIds,
                '=IBLOCK_ELEMENT.ACTIVE' => 'Y',
                '@TYPE' => [ProductTable::TYPE_PRODUCT, ProductTable::TYPE_OFFER],
            ],
            'order' => ['ID' => 'ASC'],
        ]);
        $result = [];
        while ($row = $rows->fetch()) {
            $result[] = (int)$row['ID'];
        }
        return $result;
    }
}
