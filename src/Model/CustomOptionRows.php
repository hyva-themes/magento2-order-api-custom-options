<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use Psr\Log\LoggerInterface;

/**
 * Completes the rows of an order that a client posted with custom options.
 *
 * It writes the options list and the sku core's option code makes of them, as the checkout writes them.
 * Everything is worked out before a row is changed, and a row is changed only when the whole result for it is
 * good. Otherwise the row stays exactly as posted, with the options in its buy request and the product's own
 * sku: an order that was paid is never refused over its custom options.
 */
class CustomOptionRows
{
    /**
     * Takes the steps of the completion.
     *
     * @param PostedCustomOptions $postedOptions
     * @param OptionOwnerResolver $owners
     * @param CoreOptionFormatter $formatter
     * @param StorefrontEnvironment $storefront
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PostedCustomOptions $postedOptions,
        private readonly OptionOwnerResolver $owners,
        private readonly CoreOptionFormatter $formatter,
        private readonly StorefrontEnvironment $storefront,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Completes every row of the order that needs it.
     *
     * @param OrderInterface $order
     * @return void
     */
    public function complete(OrderInterface $order): void
    {
        foreach ($order->getItems() ?? [] as $item) {
            if (!$item instanceof Item) {
                continue;
            }
            $requested = $this->optionsToFormat($item);
            if ($requested === []) {
                continue;
            }
            $storeId = (int) ($item->getStoreId() ?: $order->getStoreId());
            $formatted = $this->formatted($item, $storeId, $requested);
            if ($formatted !== null) {
                $this->write($item, $formatted);
            }
        }
    }

    /**
     * Gives the posted options of a row to complete.
     *
     * A row to complete is new and of its own (no item id, no parent row), and carries posted custom options
     * and no options list yet. A row that has its list already, from the checkout or an earlier run on the same
     * object, is not written again.
     *
     * @param Item $item
     * @return array the posted options; empty when the row is left alone
     */
    private function optionsToFormat(Item $item): array
    {
        if ($item->getItemId() || $item->getParentItemId() || $item->getParentItem() || !$item->getProductId()) {
            return [];
        }
        $productOptions = $item->getProductOptions();
        if (is_array($productOptions) && !empty($productOptions['options'])) {
            return [];
        }
        return $this->postedOptions->read($item);
    }

    /**
     * Gives what core makes of the row's options, in the order's store view.
     *
     * @param Item $item
     * @param int $storeId
     * @param array $requested
     * @return FormattedOptions|null null: the row stays as posted
     */
    private function formatted(Item $item, int $storeId, array $requested): ?FormattedOptions
    {
        try {
            return $this->storefront->run($storeId, function () use ($item, $storeId, $requested) {
                $owner = $this->owners->resolve(
                    (int) $item->getProductId(),
                    $storeId,
                    array_map('intval', array_keys($requested)),
                );
                return $owner === null
                    ? null
                    : $this->formatter->format($owner, $requested, (float) $item->getQtyOrdered());
            });
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Custom options of an order row left as posted: core could not format them.',
                ['sku' => $item->getSku(), 'product_id' => $item->getProductId(), 'exception' => $e],
            );
            return null;
        }
    }

    /**
     * Writes the options list and the sku on the row, and the buy request's values in the checkout's shape.
     *
     * Every other key of the row's product options stays.
     *
     * @param Item $item
     * @param FormattedOptions $formatted
     * @return void
     */
    private function write(Item $item, FormattedOptions $formatted): void
    {
        $productOptions = $item->getProductOptions();
        $productOptions = is_array($productOptions) ? $productOptions : [];
        $productOptions['options'] = $formatted->options;
        $item->setProductOptions($productOptions);
        $item->setSku($formatted->sku);
        $this->postedOptions->replaceValues($item, $formatted->buyRequestValues);
    }
}
