<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product\Option\Type\Factory as OptionTypeFactory;
use Magento\Catalog\Model\Product\Option\Type\File;
use Magento\Catalog\Model\Product\Configuration\Item\Option as ItemOption;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Copies a photo from the quote folder to the order folder with core's own File::copyQuoteToOrder, as the
 * checkout does when its cart becomes an order (Catalog's QuoteItemProductOption plugin).
 */
class PhotoCopy
{
    /**
     * Takes core's option type factory and serializer.
     *
     * @param OptionTypeFactory $optionTypeFactory
     * @param Json $json
     */
    public function __construct(
        private readonly OptionTypeFactory $optionTypeFactory,
        private readonly Json $json,
    ) {
    }

    /**
     * Copies the file; core leaves a missing or unreadable quote file where it is and does nothing.
     *
     * @param array $facts what PostedPhoto::store gave
     * @return void
     */
    public function toOrderFolder(array $facts): void
    {
        $file = $this->optionTypeFactory->create(File::class);
        $file->setConfigurationItemOption(new ItemOption(['value' => $this->json->serialize($facts)]));
        $file->copyQuoteToOrder();
    }
}
