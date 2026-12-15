<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;

/**
 * The custom options a loaded product holds, by option id.
 */
class CatalogCustomOptions
{
    /**
     * Gives the product's custom options by id.
     *
     * Puts the options on the product when loading it did not, the way core's own option code expects to find
     * them, each pointing back at the product.
     *
     * @param Product $product
     * @return array<int, Option>
     */
    public function byId(Product $product): array
    {
        if (!is_array($product->getOptions()) && $product->getHasOptions()) {
            $loaded = [];
            foreach ($product->getProductOptionsCollection() as $option) {
                $option->setProduct($product);
                $loaded[] = $option;
            }
            $product->setOptions($loaded);
        }
        $options = [];
        foreach ($product->getOptions() ?? [] as $option) {
            $options[(int) $option->getId()] = $option;
        }
        return $options;
    }
}
