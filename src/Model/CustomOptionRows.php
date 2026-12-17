<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

/**
 * Completes the rows of an order that a client posted with custom options.
 *
 * It writes the options list and the sku core's option code makes of them, as the checkout writes them.
 * Everything is worked out before a row is changed, and a row is changed only when the whole result for it is
 * good. Otherwise the row stays exactly as posted, with the options in its buy request and the product's own
 * sku: an order that was paid is never refused over its custom options.
 *
 * A photo posted for a file option is stored by core's own processor before the row is worked out. Core would
 * store it while saving the row anyway; it then gets the stored facts instead of the image, so it is stored once
 * whether the row is completed or left as posted. When the order's save commits, the photo is copied to the
 * order folder, as the checkout does.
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
     * @param CatalogCustomOptions $catalogOptions
     * @param LinkedConfigurableChild $linkedChild
     * @param PostedPhoto $postedPhoto
     * @param PhotoCopy $photoCopy
     * @param OrderResource $orderResource the order's table, whose save commits the row
     */
    public function __construct(
        private readonly PostedCustomOptions $postedOptions,
        private readonly OptionOwnerResolver $owners,
        private readonly CoreOptionFormatter $formatter,
        private readonly StorefrontEnvironment $storefront,
        private readonly LoggerInterface $logger,
        private readonly CatalogCustomOptions $catalogOptions,
        private readonly LinkedConfigurableChild $linkedChild,
        private readonly PostedPhoto $postedPhoto,
        private readonly PhotoCopy $photoCopy,
        private readonly OrderResource $orderResource,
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
            $photos = [];
            $formatted = $this->formatted($item, $storeId, $requested, $photos);
            if ($photos !== []) {
                $this->postedOptions->replaceValues($item, $photos);
            }
            if ($formatted !== null) {
                $this->write($item, $formatted, $photos);
            } elseif ($photos !== []) {
                $this->logger->warning(
                    'A photo of an order row left as posted: the option does not take it.',
                    ['sku' => $item->getSku(), 'product_id' => $item->getProductId()],
                );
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
     * @param array $photos filled with option id => the facts of each photo stored, also when the row is left
     * @return FormattedOptions|null null: the row stays as posted
     */
    private function formatted(Item $item, int $storeId, array $requested, array &$photos): ?FormattedOptions
    {
        try {
            return $this->storefront->run(
                $storeId,
                function () use ($item, $storeId, $requested, &$photos): ?FormattedOptions {
                    $owner = $this->owners->resolve(
                        (int) $item->getProductId(),
                        $storeId,
                        array_map('intval', array_keys($requested)),
                        $this->linkedChild->sku($item),
                    );
                    if ($owner === null) {
                        return null;
                    }
                    $ownerFileOptionIds = $this->fileOptionIdsOf($owner);
                    $this->dropFileInfoOfOtherOptions($item, $requested, $ownerFileOptionIds);
                    $fileOptionIds = array_values(
                        array_filter(
                            $ownerFileOptionIds,
                            static fn (int $optionId): bool => array_key_exists($optionId, $requested),
                        ),
                    );
                    if (count($fileOptionIds) > 1) {
                        return null;
                    }
                    foreach ($fileOptionIds as $optionId) {
                        $image = $this->postedPhoto->postedImage($item, $optionId);
                        if ($image === null) {
                            return null;
                        }
                        $option = $this->catalogOptions->byId($owner->product)[$optionId];
                        $refusal = $this->postedPhoto->nameRefusal($option, $image);
                        if ($refusal === PostedPhoto::PROTECTED_EXTENSION) {
                            $this->postedOptions->dropFileInfo($item, [$optionId]);
                            $this->logger->warning(
                                'An image posted with a protected extension was not stored; the row is left as'
                                . ' posted.',
                                ['sku' => $item->getSku(), 'option_id' => $optionId, 'name' => $image->getName()],
                            );
                            return null;
                        }
                        $photos[$optionId] = $this->postedPhoto->store($image);
                        $requested[$optionId] = $photos[$optionId];
                        if ($refusal === PostedPhoto::EXTENSION_NOT_ALLOWED) {
                            return null;
                        }
                    }
                    return $this->formatter->format($owner, $requested, (float) $item->getQtyOrdered());
                },
            );
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Custom options of an order row left as posted: core could not format them.',
                ['sku' => $item->getSku(), 'product_id' => $item->getProductId(), 'exception' => $e],
            );
            return null;
        }
    }

    /**
     * Takes a posted image off every posted option that is no File option of the owner, so the save never stores
     * it.
     *
     * @param Item $item
     * @param array $requested
     * @param int[] $fileOptionIds the owner's File options
     * @return void
     */
    private function dropFileInfoOfOtherOptions(Item $item, array $requested, array $fileOptionIds): void
    {
        $otherOptionIds = array_values(array_diff(array_map('intval', array_keys($requested)), $fileOptionIds));
        $dropped = $this->postedOptions->dropFileInfo($item, $otherOptionIds);
        if ($dropped !== []) {
            $this->logger->warning(
                'An image posted in file_info for an option that is no File option of the product was not stored.',
                ['sku' => $item->getSku(), 'product_id' => $item->getProductId(), 'option_ids' => $dropped],
            );
        }
    }

    /**
     * Gives the ids of the owner's File options.
     *
     * @param OptionOwner $owner
     * @return int[]
     */
    private function fileOptionIdsOf(OptionOwner $owner): array
    {
        $ids = [];
        foreach ($this->catalogOptions->byId($owner->product) as $optionId => $option) {
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_FILE) {
                $ids[] = (int) $optionId;
            }
        }
        return $ids;
    }

    /**
     * Writes the options list and the sku on the row, and the buy request's values in the checkout's shape.
     *
     * Every other key of the row's product options stays. Each photo is copied to the order folder once the
     * order's save commits; a save that fails copies nothing. A copy that leaves the order folder without the file
     * is logged as an error with the order and both paths.
     *
     * @param Item $item
     * @param FormattedOptions $formatted
     * @param array $photos option id => facts
     * @return void
     */
    private function write(Item $item, FormattedOptions $formatted, array $photos): void
    {
        $productOptions = $item->getProductOptions();
        $productOptions = is_array($productOptions) ? $productOptions : [];
        $productOptions['options'] = $formatted->options;
        $item->setProductOptions($productOptions);
        $item->setSku($formatted->sku);
        $this->postedOptions->replaceValues($item, $formatted->buyRequestValues);
        foreach ($photos as $facts) {
            $this->orderResource->addCommitCallback(function () use ($item, $facts): void {
                if ($item->getItemId() && !$this->photoCopy->toOrderFolder($facts)) {
                    $this->logger->error(
                        'A photo of an order was not copied to the order folder, so its link in the admin and the'
                        . ' customer\'s account leads nowhere. Copy quote_path to order_path in pub/media.',
                        [
                            'order' => $item->getOrder()?->getIncrementId(),
                            'sku' => $item->getSku(),
                            'quote_path' => $facts['quote_path'] ?? null,
                            'order_path' => $facts['order_path'] ?? null,
                        ],
                    );
                }
            });
        }
    }
}
