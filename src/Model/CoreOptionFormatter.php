<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Type;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;

/**
 * Lets core's own custom option code produce a row's options list and sku, as the checkout does.
 *
 * The chosen options go through the product type's cart preparation, in lite mode and without the check for
 * required options, as Magento's admin reorder does. The same type then gives the options list
 * (getOrderOptions) and the sku (getOptionSku). Only those two are taken; nothing is built here.
 *
 * Simple and virtual products use their own type. Every other type uses core's Simple type, whose custom
 * option code is the one all types inherit: a bundle's or a configurable's own getOrderOptions reads more than
 * custom options and fails on a product prepared with custom options alone.
 */
class CoreOptionFormatter
{
    /**
     * The length of sales_order_item.sku; the checkout stores the first 255 characters of a longer sku.
     */
    private const SKU_LENGTH = 255;

    private const TYPES_WITH_OWN_OPTION_CODE = [Type::TYPE_SIMPLE, Type::TYPE_VIRTUAL];

    /**
     * The list option types whose value is one value id, as core's Select type knows them.
     */
    private const SINGLE_SELECTION_TYPES = [
        ProductCustomOptionInterface::OPTION_TYPE_DROP_DOWN,
        ProductCustomOptionInterface::OPTION_TYPE_RADIO,
    ];

    /**
     * Takes the catalog reader and core's Simple type.
     *
     * @param CatalogCustomOptions $catalogOptions
     * @param Simple $simpleType the option code for every type other than simple and virtual
     * @param CheckoutRequestValues $requestValues
     * @param PhotoEntry $photoEntry
     */
    public function __construct(
        private readonly CatalogCustomOptions $catalogOptions,
        private readonly Simple $simpleType,
        private readonly CheckoutRequestValues $requestValues,
        private readonly PhotoEntry $photoEntry,
    ) {
    }

    /**
     * Gives the options list and the sku core makes of the options a row names.
     *
     * @param OptionOwner $owner
     * @param array $requested option id => value, as Magento keeps them in the row's buy request; a file option's
     *     value is the stored photo's facts (PostedPhoto::store)
     * @param float $quantity the row's ordered quantity, as the cart preparation is given one
     * @return FormattedOptions|null null: nothing to write, the row stays as posted
     * @throws \Throwable whatever core's preparation or formatting throws on a value it cannot read; the
     *     caller leaves the row as posted
     */
    public function format(OptionOwner $owner, array $requested, float $quantity): ?FormattedOptions
    {
        $product = $owner->product;
        $chosen = $this->optionsTheCatalogHolds($product, $requested);
        if ($chosen === null || $chosen === [] || $owner->baseSku === '') {
            return null;
        }
        $type = $this->optionCodeOf($product);
        $product->setSkipCheckRequiredOption(true);
        $prepared = $type->prepareForCartAdvanced(
            new DataObject(['qty' => $quantity > 0 ? $quantity : 1.0, 'options' => $chosen]),
            $product,
            AbstractType::PROCESS_MODE_LITE,
        );
        if (!is_array($prepared)) {
            return null;
        }
        $options = array_values($type->getOrderOptions($product)['options'] ?? []);
        $options = $this->withPhotoEntries($product, $chosen, $options);
        if ($options === null || $options === []) {
            return null;
        }
        $sku = (string) $type->getOptionSku($product, $owner->baseSku);
        if ($product->getHasError()) {
            return null;
        }
        return new FormattedOptions(
            $options,
            mb_substr($sku, 0, self::SKU_LENGTH),
            $this->buyRequestValues($product, $chosen, $requested),
        );
    }

    /**
     * Gives the chosen values whose shape in the checkout's buy request differs from the posted value.
     *
     * A text stays as posted, as the checkout keeps the form's input in the buy request.
     *
     * @param Product $product
     * @param array $chosen option id => value, of the options formatted, as core was given them
     * @param array $requested option id => value, as posted
     * @return array option id => the value as the checkout keeps it
     */
    private function buyRequestValues(Product $product, array $chosen, array $requested): array
    {
        $held = $this->catalogOptions->byId($product);
        $values = [];
        foreach ($chosen as $optionId => $value) {
            if (!is_string($value) || $value === ''
                || $held[$optionId]->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_TEXT
            ) {
                continue;
            }
            $shaped = $this->requestValues->forBuyRequest($held[$optionId], $product, $value);
            if ($shaped !== ($requested[$optionId] ?? null)) {
                $values[$optionId] = $shaped;
            }
        }
        return $values;
    }

    /**
     * Gives the requested options the catalog still holds.
     *
     * Leaves out an option id the product does not hold, and a list option naming a value it does not hold.
     * They stay in the row's buy request.
     *
     * @param Product $product
     * @param array $requested
     * @return array|null null: a file option without a stored photo, or another option's value that is no text
     * @throws LocalizedException a date or time that is no stored date; the row is left as posted
     */
    private function optionsTheCatalogHolds(Product $product, array $requested): ?array
    {
        $held = $this->catalogOptions->byId($product);
        $chosen = [];
        foreach ($requested as $optionId => $value) {
            $option = $held[(int) $optionId] ?? null;
            if ($option === null) {
                continue;
            }
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_FILE) {
                if (!is_array($value)) {
                    return null;
                }
                $chosen[(int) $optionId] = $value;
                continue;
            }
            if (!is_scalar($value)) {
                return null;
            }
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_DATE && $value === '') {
                continue;
            }
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_DATE
                && $this->requestValues->storedDate((string) $value) === null
            ) {
                throw new LocalizedException(__(
                    'The date or time "%1" of option %2 is no date Magento stores (%3).',
                    (string) $value,
                    (int) $optionId,
                    CheckoutRequestValues::STORED_FORMAT,
                ));
            }
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_TEXT) {
                $text = $this->preparedText($option, $product, (string) $value);
                if ($text !== null) {
                    $chosen[(int) $optionId] = $text;
                }
                continue;
            }
            if ($option->getGroupByType() === ProductCustomOptionInterface::OPTION_GROUP_SELECT) {
                $valueIds = $this->valueIdsTheOptionHolds($option, (string) $value);
                if ($valueIds !== null) {
                    $chosen[(int) $optionId] = $valueIds;
                }
                continue;
            }
            $chosen[(int) $optionId] = (string) $value;
        }
        return $chosen;
    }

    /**
     * Gives a text as core's text option prepares it at checkout, or null when nothing of it is left.
     *
     * The cart preparation without the required check takes a text value as given. At checkout core's text
     * option takes the spaces off its ends, writes every newline as \n and refuses a text longer than the
     * option's limit; it does the same here. A text of spaces alone is left out, as at checkout, also where the
     * option is required.
     *
     * @param Option $option a Field or Area option
     * @param Product $product
     * @param string $value as posted
     * @return string|null
     * @throws LocalizedException a text longer than the option's limit; the row is
     *     left as posted, as the checkout refuses the line
     */
    private function preparedText(Option $option, Product $product, string $value): ?string
    {
        $type = $option->groupFactory($option->getType())
            ->setOption($option)
            ->setProduct($product)
            ->setProcessMode(AbstractType::PROCESS_MODE_LITE);
        $type->validateUserValue([$option->getId() => $value]);
        $prepared = $type->prepareForCart();
        return is_string($prepared) && $prepared !== '' ? $prepared : null;
    }

    /**
     * Gives the list with each photo's entry made for an order without a cart, or null when a photo is missing.
     *
     * A photo core's file type did not take (an extension the option doesn't allow, a size over its limit, a file
     * that isn't there) is left out of core's list; the row is then left as posted, never written without it.
     *
     * @param Product $product
     * @param array $chosen
     * @param array $options the list core made
     * @return array|null
     */
    private function withPhotoEntries(Product $product, array $chosen, array $options): ?array
    {
        $held = $this->catalogOptions->byId($product);
        $byOption = [];
        foreach ($options as $index => $entry) {
            $byOption[(int) ($entry['option_id'] ?? 0)] = $index;
        }
        foreach ($chosen as $optionId => $facts) {
            if (!is_array($facts)) {
                continue;
            }
            if (!isset($byOption[$optionId])) {
                return null;
            }
            $index = $byOption[$optionId];
            $options[$index] = $this->photoEntry->entry($held[$optionId], $product, $facts, $options[$index]);
        }
        return $options;
    }

    /**
     * Gives a list option's value ids as core's checkout validation accepts them, or null when it would not.
     *
     * Each id is taken without spaces and once, in the posted order. Every id has to be a value of the option,
     * as core's Select type checks at checkout, and a Drop-down or Radio Buttons option names exactly one.
     *
     * @param Option $option
     * @param string $valueIds comma-separated, as posted
     * @return string|null the ids comma-separated
     */
    private function valueIdsTheOptionHolds(Option $option, string $valueIds): ?string
    {
        $distinct = array_values(array_unique(array_map('trim', explode(',', $valueIds))));
        if (count($distinct) > 1 && in_array($option->getType(), self::SINGLE_SELECTION_TYPES, true)) {
            return null;
        }
        foreach ($distinct as $valueId) {
            if ($valueId === '' || $option->getValueById($valueId) === null) {
                return null;
            }
        }
        return implode(',', $distinct);
    }

    /**
     * Gives the product type whose custom option code formats the product.
     *
     * @param Product $product
     * @return AbstractType
     */
    private function optionCodeOf(Product $product): AbstractType
    {
        return in_array($product->getTypeId(), self::TYPES_WITH_OWN_OPTION_CODE, true)
            ? $product->getTypeInstance()
            : $this->simpleType;
    }
}
