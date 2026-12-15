<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Fixture;

use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Api\Data\ProductOptionExtensionInterface;
use Magento\Catalog\Api\Data\ProductOptionInterface;
use Magento\Catalog\Model\CustomOptions\CustomOption;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;

/**
 * Order rows as the webapi hands them to the repository: real order items, built without the constructor
 * Magento injects, holding only data, with the custom options a client posted as CustomOption models.
 */
trait OrderRows
{
    /**
     * A row as posted, with its custom options.
     *
     * @param int $productId
     * @param string $sku
     * @param array $customOptions option id => option_value, as posted
     * @param array $data
     */
    private function posted(int $productId, string $sku, array $customOptions, array $data = []): Item
    {
        $item = self::item($data + [
            'sku' => $sku,
            'name' => 'Name of ' . $sku,
            'product_id' => $productId,
            'product_type' => 'simple',
            'qty_ordered' => 1,
            'store_id' => 1,
        ]);
        if ($customOptions !== []) {
            $item->setData('product_option', $this->productOption($customOptions));
        }
        return $item;
    }

    /**
     * An order item holding only data.
     *
     * @param array $data
     */
    private static function item(array $data): Item
    {
        return new class ($data) extends Item {
            /**
             * Holds the given data.
             *
             * @param array $data
             */
            public function __construct(array $data)
            {
                $this->setData($data);
            }
        };
    }

    /**
     * The product option as Magento's deserialization builds it.
     *
     * @param array $customOptions
     */
    private function productOption(array $customOptions): ProductOptionInterface
    {
        $list = [];
        foreach ($customOptions as $optionId => $value) {
            $list[] = self::customOption((string) $optionId, $value);
        }
        $extension = $this->createMock(ProductOptionExtensionInterface::class);
        $extension->method('getCustomOptions')->willReturn($list);
        $productOption = $this->createMock(ProductOptionInterface::class);
        $productOption->method('getExtensionAttributes')->willReturn($extension);
        return $productOption;
    }

    /**
     * A posted custom option.
     *
     * @param string $optionId
     * @param string $value
     */
    private static function customOption(string $optionId, string $value): CustomOptionInterface
    {
        return new class ($optionId, $value) extends CustomOption {
            /**
             * Holds the given data.
             *
             * @param string $optionId
             * @param string $value
             */
            public function __construct(string $optionId, string $value)
            {
                $this->setData([self::OPTION_ID => $optionId, self::OPTION_VALUE => $value]);
            }
        };
    }

    /**
     * An order holding the rows.
     *
     * @param Item[] $items
     * @param int|null $storeId
     */
    private function order(array $items, ?int $storeId = 1): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getItems')->willReturn($items);
        $order->method('getStoreId')->willReturn($storeId);
        return $order;
    }
}
