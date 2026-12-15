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
use Magento\Catalog\Model\Product\Configuration\Item\Option as ItemOption;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Url\EncoderInterface;

/**
 * Writes the options list entry of a photo as the checkout does, with a download link that works without a cart.
 *
 * Core's file option type makes the entry: the link, the shown and printed value, and the stored value with its
 * url block. The checkout's link names the cart's item option (sales/download/downloadCustomOption/id/<id>/
 * key/<secret>), which an order placed through the API doesn't have. Core's type takes other link parameters
 * (setCustomOptionUrlParams); this entry's link names the stored file instead: key/<secret>/order_file/<path>.
 * The module's plugin on core's download answers it, see PhotoDownload.
 */
class PhotoEntry
{
    /**
     * The link parameter that names the file.
     */
    public const FILE_PARAM = 'order_file';

    /**
     * Takes core's serializer and core's URL-safe encoder, the one its links use for a return address.
     *
     * @param Json $json
     * @param EncoderInterface $urlEncoder
     */
    public function __construct(
        private readonly Json $json,
        private readonly EncoderInterface $urlEncoder,
    ) {
    }

    /**
     * Gives the entry with value, print_value and option_value made by core's file type for the stored photo.
     *
     * @param Option $option the file option
     * @param Product $product
     * @param array $facts what PostedPhoto::store gave
     * @param array $entry the entry core's getOrderOptions made; its other keys stay
     * @return array
     */
    public function entry(Option $option, Product $product, array $facts, array $entry): array
    {
        $stored = $this->json->serialize($facts);
        $itemOption = new ItemOption(['value' => $stored]);
        $type = $option->groupFactory($option->getType())->setOption($option)->setProduct($product);
        $type->setConfigurationItemOption($itemOption);
        $type->setCustomOptionUrlParams([
            'key' => (string) $facts['secret_key'],
            self::FILE_PARAM => $this->urlEncoder->encode((string) $facts['order_path']),
        ]);
        $value = $type->getFormattedOptionValue($stored);
        return array_replace($entry, [
            'value' => $value,
            'print_value' => $type->getPrintableOptionValue($stored),
            'option_value' => $itemOption->getData('value'),
        ]);
    }
}
