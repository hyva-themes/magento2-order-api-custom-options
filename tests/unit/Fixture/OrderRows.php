<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Fixture;

use Magento\Catalog\Api\Data\CustomOptionExtensionInterface;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Api\Data\ProductOptionExtensionInterface;
use Magento\Catalog\Api\Data\ProductOptionInterface;
use Magento\Catalog\Model\CustomOptions\CustomOption;
use Magento\Framework\Api\AbstractSimpleObject;
use Magento\Framework\Api\Data\ImageContentInterface;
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
     * @param ImageContentInterface[] $fileInfos option id => the image posted in its file_info
     */
    private function posted(
        int $productId,
        string $sku,
        array $customOptions,
        array $data = [],
        array $fileInfos = [],
    ): Item {
        $item = self::item($data + [
            'sku' => $sku,
            'name' => 'Name of ' . $sku,
            'product_id' => $productId,
            'product_type' => 'simple',
            'qty_ordered' => 1,
            'store_id' => 1,
        ]);
        if ($customOptions !== []) {
            $item->setData('product_option', $this->productOption($customOptions, $fileInfos));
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
     * @param ImageContentInterface[] $fileInfos option id => the image posted in its file_info
     */
    private function productOption(array $customOptions, array $fileInfos = []): ProductOptionInterface
    {
        $list = [];
        foreach ($customOptions as $optionId => $value) {
            $list[] = self::customOption((string) $optionId, $value, $fileInfos[$optionId] ?? null);
        }
        $extension = $this->createMock(ProductOptionExtensionInterface::class);
        $extension->method('getCustomOptions')->willReturn($list);
        $productOption = $this->createMock(ProductOptionInterface::class);
        $productOption->method('getExtensionAttributes')->willReturn($extension);
        return $productOption;
    }

    /**
     * A posted custom option, with its extension attributes as Magento's generated class holds them.
     *
     * @param string $optionId
     * @param string $value
     * @param ImageContentInterface|null $fileInfo the image posted in file_info
     */
    private static function customOption(
        string $optionId,
        string $value,
        ?ImageContentInterface $fileInfo = null,
    ): CustomOptionInterface {
        $extension = new class extends AbstractSimpleObject implements CustomOptionExtensionInterface {
            /**
             * The posted image.
             *
             * @return ImageContentInterface|null
             */
            public function getFileInfo()
            {
                return $this->_get('file_info');
            }

            /**
             * Holds the posted image.
             *
             * @param ImageContentInterface $fileInfo
             * @return $this
             */
            public function setFileInfo(ImageContentInterface $fileInfo)
            {
                return $this->setData('file_info', $fileInfo);
            }
        };
        if ($fileInfo !== null) {
            $extension->setFileInfo($fileInfo);
        }
        return new class ($optionId, $value, $extension) extends CustomOption {
            /**
             * Holds the given data.
             *
             * @param string $optionId
             * @param string $value
             * @param CustomOptionExtensionInterface $extension
             */
            public function __construct(
                string $optionId,
                string $value,
                private readonly CustomOptionExtensionInterface $extension,
            ) {
                $this->setData([self::OPTION_ID => $optionId, self::OPTION_VALUE => $value]);
            }

            /**
             * The posted extension attributes.
             *
             * @return CustomOptionExtensionInterface
             */
            public function getExtensionAttributes()
            {
                return $this->extension;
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
