<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use InvalidArgumentException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;

/**
 * Reads the product options order item rows are stored with, for many rows in one query.
 */
class StoredItemOptions
{
    /**
     * Takes the order item table and its serializer.
     *
     * @param OrderItemResource $itemResource
     * @param Json $json
     */
    public function __construct(
        private readonly OrderItemResource $itemResource,
        private readonly Json $json,
    ) {
    }

    /**
     * Gives the stored product options of the order's rows.
     *
     * Only rows of the given order are read: an item id posted on an order is no proof that its row belongs to it.
     *
     * @param int $orderId the order being saved; 0, an order not stored yet, reads nothing
     * @param int[] $itemIds
     * @return array by item id; a row that is not stored, belongs to another order, stores no options, or stores
     *     options that do not decode to a non-empty array is left out
     */
    public function read(int $orderId, array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($orderId <= 0 || $itemIds === []) {
            return [];
        }
        $connection = $this->itemResource->getConnection();
        $select = $connection->select()
            ->from($this->itemResource->getMainTable(), ['item_id', 'product_options'])
            ->where('item_id IN (?)', $itemIds)
            ->where('order_id = ?', $orderId);
        $options = [];
        foreach ($connection->fetchPairs($select) as $itemId => $stored) {
            $decoded = $this->decode($stored);
            if ($decoded !== []) {
                $options[(int) $itemId] = $decoded;
            }
        }
        return $options;
    }

    /**
     * Decodes stored options; anything that is not a non-empty array gives an empty one.
     *
     * @param mixed $stored
     * @return array
     */
    private function decode(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($stored);
        } catch (InvalidArgumentException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }
}
