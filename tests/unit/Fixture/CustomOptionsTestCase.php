<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Fixture;

use Hyva\OrderApiCustomOptions\Model\CheckoutRequestValues;
use Hyva\OrderApiCustomOptions\Model\PhotoEntry;
use Magento\Catalog\Api\Data\CustomOptionExtensionInterface;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Api\Data\ProductOptionExtensionInterface;
use Magento\Catalog\Api\Data\ProductOptionInterface;
use Magento\Catalog\Model\CustomOptions\CustomOption;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Type\Text;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Api\AbstractSimpleObject;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\StringUtils;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A test case with catalog products and order rows as core's option code and the order API hand them over.
 *
 * Catalog products and custom options as core's option code finds them: a product model that holds its data,
 * with its options on it, and a product type that records what it was asked. Order rows as the webapi hands them
 * to the repository: real order items, built without the constructor Magento injects, holding only data, with
 * the custom options a client posted as CustomOption models.
 */
abstract class CustomOptionsTestCase extends TestCase
{
    /** @var array<int, array{0: string, 1: mixed}> what the type was called with, in order */
    protected array $typeCalls = [];

    /**
     * A catalog product holding its data and options.
     *
     * @param int $id
     * @param string $sku
     * @param string $typeId
     * @param Option[] $options
     * @param Simple|null $ownType
     */
    protected function product(
        int $id,
        string $sku,
        string $typeId,
        array $options,
        ?Simple $ownType = null,
    ): Product&MockObject {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getTypeInstance', 'getProductOptionsCollection'])
            ->getMock();
        $product->method('getId')->willReturn($id);
        $product->method('getTypeInstance')->willReturn($ownType ?? $this->createMock(Simple::class));
        $product->setData(['entity_id' => $id, 'sku' => $sku, 'type_id' => $typeId, 'has_options' => $options !== []]);
        $product->setOptions($options);
        return $product;
    }

    /**
     * A custom option of the catalog.
     *
     * A text option's type is core's own Text type, which trims the value, normalises its newlines and checks
     * its length.
     *
     * @param int $id
     * @param string $group core's option group: text, select, date or file
     * @param int[] $valueIds the values a list option holds
     * @param int $maxCharacters a text option's limit; 0 for none
     * @param bool $required
     */
    protected function option(
        int $id,
        string $group,
        array $valueIds = [],
        int $maxCharacters = 0,
        bool $required = false,
    ): Option&MockObject {
        $option = $this->getMockBuilder(Option::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getGroupByType', 'getValueById', 'groupFactory'])
            ->getMock();
        $option->method('getId')->willReturn((string) $id);
        $option->method('getGroupByType')->willReturn($group);
        $option->method('getValueById')->willReturnCallback(
            static fn ($valueId): ?DataObject => in_array((string) $valueId, array_map('strval', $valueIds), true)
                ? new DataObject(['option_type_id' => $valueId])
                : null,
        );
        if ($group === 'text') {
            $option->method('groupFactory')->willReturnCallback(fn (): Text => new Text(
                $this->createMock(CheckoutSession::class),
                $this->createMock(ScopeConfigInterface::class),
                $this->createMock(Escaper::class),
                new StringUtils(),
            ));
        }
        $option->setData(['max_characters' => $maxCharacters, 'is_require' => $required]);
        return $option;
    }

    /**
     * A product type standing in for core's.
     *
     * A product type standing in for core's: the cart preparation answers $prepared, and the options list and sku
     * are what core would make of the options it was given.
     *
     * @param array $orderOptions
     * @param string $skuParts
     * @param array|string $prepared what prepareForCartAdvanced answers: the products, or core's refusal
     */
    protected function coreType(
        array $orderOptions,
        string $skuParts = '',
        array|string|null $prepared = null,
    ): Simple&MockObject {
        $type = $this->createMock(Simple::class);
        $type->method('prepareForCartAdvanced')->willReturnCallback(
            function (DataObject $buyRequest, Product $product, $mode) use ($prepared): array|string {
                $this->typeCalls[] = ['prepare', [
                    'options' => $buyRequest->getData('options'),
                    'qty' => $buyRequest->getData('qty'),
                    'mode' => $mode,
                    'skip_required' => $product->getSkipCheckRequiredOption(),
                    'product' => $product,
                ]];
                return $prepared ?? [$product];
            },
        );
        $type->method('getOrderOptions')->willReturnCallback(function (Product $product) use ($orderOptions): array {
            $this->typeCalls[] = ['getOrderOptions', $product];
            return $orderOptions === []
                ? ['info_buyRequest' => []]
                : ['info_buyRequest' => [], 'options' => $orderOptions];
        });
        $type->method('getOptionSku')->willReturnCallback(function (Product $product, $sku) use ($skuParts): string {
            $this->typeCalls[] = ['getOptionSku', $sku];
            return $sku . $skuParts;
        });
        return $type;
    }

    /**
     * A photo entry that marks the entry it made: value "photo <title>" and the facts as option_value.
     *
     * @return PhotoEntry
     */
    protected function photoEntries(): PhotoEntry
    {
        $entries = $this->createMock(PhotoEntry::class);
        $entries->method('entry')->willReturnCallback(
            static fn (Option $option, Product $product, array $facts, array $entry): array => array_replace($entry, [
                'value' => 'photo ' . $facts['title'],
                'print_value' => 'photo ' . $facts['title'],
                'option_value' => json_encode($facts),
            ]),
        );
        return $entries;
    }

    /**
     * Gives every value to the buy request as posted, or as the map says.
     *
     * @param array $shaped option id => the value the buy request is to keep
     * @return CheckoutRequestValues
     */
    protected function requestValuesAsPosted(array $shaped = []): CheckoutRequestValues
    {
        $values = $this->createMock(CheckoutRequestValues::class);
        $values->method('forBuyRequest')->willReturnCallback(
            static fn (Option $option, Product $product, string $value): string|array
                => $shaped[(int) $option->getId()] ?? $value,
        );
        $values->method('storedDate')->willReturnCallback(
            static fn (string $value): ?\DateTimeImmutable => (new CheckoutRequestValues())->storedDate($value),
        );
        return $values;
    }

    /**
     * An options list entry with the seven keys core writes.
     *
     * @param int $optionId
     * @param string $label
     * @param string $value
     * @param string $type
     * @return array an options list entry with the seven keys core writes
     */
    protected static function entry(int $optionId, string $label, string $value, string $type = 'field'): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'print_value' => $value,
            'option_id' => (string) $optionId,
            'option_type' => $type,
            'option_value' => $value,
            'custom_view' => false,
        ];
    }

    /**
     * A row as posted, with its custom options.
     *
     * @param int $productId
     * @param string $sku
     * @param array $customOptions option id => option_value, as posted
     * @param array $data
     * @param ImageContentInterface[] $fileInfos option id => the image posted in its file_info
     */
    protected function posted(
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
    protected static function item(array $data): Item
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
    protected function productOption(array $customOptions, array $fileInfos = []): ProductOptionInterface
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
    protected static function customOption(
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
    protected function order(array $items, ?int $storeId = 1): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getItems')->willReturn($items);
        $order->method('getStoreId')->willReturn($storeId);
        return $order;
    }
}
