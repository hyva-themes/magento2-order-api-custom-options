<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Sales\Model\Order\Item;

/**
 * Gives the sku of the child a configurable row is linked to, as the checkout links them.
 *
 * At checkout a configurable row's sku is core's configurable type's getSku: getOptionSku with the chosen child's
 * sku as the base. The same child's sku is what core's getOrderOptions writes on the row as `simple_sku`. A
 * configurable posted as a configurable row with its child under it, linked in memory as core links them before
 * the save (Order\Item::setParentItem), carries that `simple_sku`; its options' parts are appended to it.
 *
 * A configurable row no child is linked to, or one without `simple_sku`, gives none: its base stays its own sku.
 */
class LinkedConfigurableChild
{
    /**
     * Gives the linked child's sku of a configurable row.
     *
     * @param Item $row
     * @return string|null null: no configurable row, no child linked to it, or no `simple_sku` on it
     */
    public function sku(Item $row): ?string
    {
        if ($row->getProductType() !== Configurable::TYPE_CODE || !$this->hasLinkedChild($row)) {
            return null;
        }
        $productOptions = $row->getProductOptions();
        $sku = is_array($productOptions) ? ($productOptions['simple_sku'] ?? null) : null;
        return is_string($sku) && $sku !== '' ? $sku : null;
    }

    /**
     * Says whether a child row points at this very row, so the save stores it under it.
     *
     * @param Item $row
     * @return bool
     */
    private function hasLinkedChild(Item $row): bool
    {
        foreach ($row->getChildrenItems() as $child) {
            if ($child instanceof Item && $child->getParentItem() === $row) {
                return true;
            }
        }
        return false;
    }
}
