<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Webapi\Product\Option\Type\File\Processor;
use Magento\Framework\Api\Data\ImageContentInterface;

/**
 * Stores a photo a client posted for a file option, with core's own Web API file processor.
 *
 * A client posts the image in core's field, custom_options[].extension_attributes.file_info, with option_value
 * "file". Core's order item repository would store it itself while it saves the row
 * (CustomOption::getOptionValue): under media/custom_options/quote, giving its facts for the buy request. This
 * class has core do that once, before the save, so the row can be completed as the checkout completes it. The
 * facts are put in the order the storefront's upload gives them (File\ValidatorFile), and the order path in the
 * order folder, as Magento 2.4.9's processor gives it; 2.4.8's names the quote folder twice.
 */
class PostedPhoto
{
    /**
     * Where core keeps an uploaded file while it belongs to a cart.
     */
    public const QUOTE_FOLDER = 'custom_options/quote';

    /**
     * Where core keeps an uploaded file once it belongs to an order.
     */
    public const ORDER_FOLDER = 'custom_options/order';

    private const FACT_KEYS = [
        'type', 'title', 'quote_path', 'order_path', 'fullpath', 'size', 'width', 'height', 'secret_key',
    ];

    /**
     * Takes core's processor and the posted options.
     *
     * @param Processor $processor
     * @param PostedCustomOptions $postedOptions
     */
    public function __construct(
        private readonly Processor $processor,
        private readonly PostedCustomOptions $postedOptions,
    ) {
    }

    /**
     * Gives the posted image of a file option, when the option was posted as core's "file" with a file_info.
     *
     * @param \Magento\Sales\Api\Data\OrderItemInterface $item
     * @param int $optionId
     * @return ImageContentInterface|null
     */
    public function postedImage(\Magento\Sales\Api\Data\OrderItemInterface $item, int $optionId): ?ImageContentInterface
    {
        return $this->postedOptions->fileInfo($item, $optionId);
    }

    /**
     * Stores the image under media/custom_options/quote and gives its facts.
     *
     * @param ImageContentInterface $image
     * @return array type, title, quote_path, order_path, fullpath, size, width, height, secret_key
     */
    public function store(ImageContentInterface $image): array
    {
        $facts = $this->processor->processFileContent($image);
        if (($facts['order_path'] ?? null) === ($facts['quote_path'] ?? null)
            && str_starts_with((string) $facts['quote_path'], self::QUOTE_FOLDER . '/')
        ) {
            $relativePath = substr((string) $facts['quote_path'], strlen(self::QUOTE_FOLDER));
            $facts['order_path'] = self::ORDER_FOLDER . $relativePath;
        }
        $ordered = [];
        foreach (self::FACT_KEYS as $key) {
            $ordered[$key] = $facts[$key] ?? null;
        }
        return $ordered;
    }
}
