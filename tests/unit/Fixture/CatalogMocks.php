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
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Type\Text;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Escaper;
use Magento\Framework\Stdlib\StringUtils;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Catalog products and custom options as core's option code finds them: a product model that holds its data,
 * with its options on it, and a product type that records what it was asked.
 */
trait CatalogMocks
{
    /** @var array<int, array{0: string, 1: mixed}> what the type was called with, in order */
    private array $typeCalls = [];

    /**
     * A catalog product holding its data and options.
     *
     * @param int $id
     * @param string $sku
     * @param string $typeId
     * @param Option[] $options
     * @param Simple|null $ownType
     */
    private function product(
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
    private function option(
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
    private function coreType(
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
    private function photoEntries(): PhotoEntry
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
    private function requestValuesAsPosted(array $shaped = []): CheckoutRequestValues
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
    private static function entry(int $optionId, string $label, string $value, string $type = 'field'): array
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
}
