<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductFactory;

/**
 * Loads a product of the catalog as the product repository does, into a new instance on every call.
 *
 * The repository keeps the instance it loaded for the rest of the request. Core's option code leaves the
 * chosen options on the instance it prepares, so a kept instance would carry one row's choices into the next
 * row of the same product, and into any other code that asks the repository for it.
 */
class FreshCatalogProduct
{
    /**
     * Takes the factory the product repository creates its products with.
     *
     * @param ProductFactory $productFactory
     */
    public function __construct(
        private readonly ProductFactory $productFactory,
    ) {
    }

    /**
     * Loads the product into a new instance.
     *
     * @param int $productId
     * @param int $storeId the store view whose titles the product carries
     * @return Product|null null: the catalog does not hold the id
     */
    public function load(int $productId, int $storeId): ?Product
    {
        $product = $this->productFactory->create();
        $product->setData('store_id', $storeId);
        $product->load($productId);
        return $product->getId() ? $product : null;
    }
}
