<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Magento\Catalog\Model;

/**
 * The shape of the factory Magento generates, for the unit tests outside a store.
 */
class ProductFactory
{
    /**
     * Creates a product.
     *
     * @param array $data
     * @return Product
     */
    public function create(array $data = [])
    {
        throw new \LogicException('stub: mock it');
    }
}
