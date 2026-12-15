<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderItemInterface;

/**
 * Reads the custom options a client posted on an order item, as Magento keeps them in the row's buy request.
 */
class PostedCustomOptions
{
    /**
     * Gives product_option.extension_attributes.custom_options as option id => option_value.
     *
     * The value is read as posted. Core's own reading of the value "file" with a file_info stores the file in
     * the media folder; this read has no side effects, as core's cart processor reads a value of no file option.
     *
     * @param OrderItemInterface $item
     * @return array<int|string, mixed> empty when the row carries none
     */
    public function read(OrderItemInterface $item): array
    {
        $posted = $item->getProductOption()?->getExtensionAttributes()?->getCustomOptions();
        if (!is_array($posted)) {
            return [];
        }
        $options = [];
        foreach ($posted as $customOption) {
            if (!$customOption instanceof CustomOptionInterface) {
                continue;
            }
            $options[$customOption->getOptionId()] = $customOption instanceof DataObject
                ? $customOption->getData(CustomOptionInterface::OPTION_VALUE)
                : $customOption->getOptionValue();
        }
        return $options;
    }
}
