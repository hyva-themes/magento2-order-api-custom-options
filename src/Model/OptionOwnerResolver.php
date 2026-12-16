<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableLinks;

/**
 * Finds the product that holds the custom options a row names.
 *
 * Usually that is the row's own product. A client that sells a configurable product as one row, with the
 * chosen child's id and sku, names the options of the configurable parent: on a checkout order they sit on the
 * parent's row. Such a row is formatted through the parent when the child has exactly one configurable parent
 * and that parent holds every option the row names. The sku is the child's with the options' parts, as the
 * checkout writes it on the parent's row.
 *
 * A configurable row with its child linked under it owns its options too, and the base of its sku is the linked
 * child's, as core's configurable type passes the chosen child's sku to getOptionSku.
 */
class OptionOwnerResolver
{
    /**
     * Takes the catalog readers.
     *
     * @param FreshCatalogProduct $catalogProduct
     * @param CatalogCustomOptions $catalogOptions
     * @param ConfigurableLinks $configurableLinks core's links between a configurable and its children
     */
    public function __construct(
        private readonly FreshCatalogProduct $catalogProduct,
        private readonly CatalogCustomOptions $catalogOptions,
        private readonly ConfigurableLinks $configurableLinks,
    ) {
    }

    /**
     * Gives the owner of the options a row names.
     *
     * @param int $productId the row's product
     * @param int $storeId the store view of the order
     * @param int[] $optionIds the option ids the row names
     * @param string|null $linkedChildSku the sku of the child linked under the row (LinkedConfigurableChild);
     *     the base of the sku where the row's own product holds the options
     * @return OptionOwner|null null: the product is not in the catalog, or nothing holds the options
     */
    public function resolve(
        int $productId,
        int $storeId,
        array $optionIds,
        ?string $linkedChildSku = null,
    ): ?OptionOwner {
        $product = $this->catalogProduct->load($productId, $storeId);
        if ($product === null) {
            return null;
        }
        $baseSku = (string) $product->getData('sku');
        if (array_intersect(array_keys($this->catalogOptions->byId($product)), $optionIds) !== []) {
            return new OptionOwner($product, $linkedChildSku ?? $baseSku);
        }
        $parent = $this->onlyConfigurableParentHolding($productId, $storeId, $optionIds);
        return $parent === null ? null : new OptionOwner($parent, $baseSku);
    }

    /**
     * Gives the child's one configurable parent when it holds every option named.
     *
     * @param int $childId
     * @param int $storeId
     * @param int[] $optionIds
     * @return Product|null null: no parent, several parents, or a parent without all of the options
     */
    private function onlyConfigurableParentHolding(int $childId, int $storeId, array $optionIds): ?Product
    {
        // One parent can be listed once per stored version of it (Adobe Commerce content staging).
        $parentIds = array_values(array_unique(array_map(
            'intval',
            $this->configurableLinks->getParentIdsByChild($childId),
        )));
        if (count($parentIds) !== 1 || $optionIds === []) {
            return null;
        }
        $parent = $this->catalogProduct->load($parentIds[0], $storeId);
        if ($parent === null || $parent->getTypeId() !== Configurable::TYPE_CODE) {
            return null;
        }
        $held = $this->catalogOptions->byId($parent);
        foreach ($optionIds as $optionId) {
            if (!isset($held[$optionId])) {
                return null;
            }
        }
        return $parent;
    }
}
