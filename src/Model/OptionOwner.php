<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product;

/**
 * The product whose custom options a row names, and the sku the options' parts are appended to.
 */
class OptionOwner
{
    /**
     * Holds the owner and the base sku.
     *
     * @param Product $product a fresh instance of the row's product, or of its configurable parent
     * @param string $baseSku the catalog sku of the row's own product, or of the child linked under the row
     */
    public function __construct(
        public readonly Product $product,
        public readonly string $baseSku,
    ) {
    }
}
