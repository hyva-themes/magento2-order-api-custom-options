<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Api\Data\CustomOptionExtensionInterface;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Framework\Api\AbstractSimpleObject;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\DataObject;
use Magento\Sales\Api\Data\OrderItemInterface;

/**
 * Reads the custom options a client posted on an order item, as Magento keeps them in the row's buy request.
 */
class PostedCustomOptions
{
    /**
     * Gives product_option.extension_attributes.custom_options as option id => option_value.
     *
     * The value is read as posted. Core's own reading of the value "file" with a file_info stores the file in
     * the media folder; this read has no side effects, as core's cart processor reads a value of no file option.
     *
     * @param OrderItemInterface $item
     * @return array<int|string, mixed> empty when the row carries none
     */
    public function read(OrderItemInterface $item): array
    {
        $posted = $item->getProductOption()?->getExtensionAttributes()?->getCustomOptions();
        if (!is_array($posted)) {
            return [];
        }
        $options = [];
        foreach ($posted as $customOption) {
            if (!$customOption instanceof CustomOptionInterface) {
                continue;
            }
            $options[$customOption->getOptionId()] = $customOption instanceof DataObject
                ? $customOption->getData(CustomOptionInterface::OPTION_VALUE)
                : $customOption->getOptionValue();
        }
        return $options;
    }

    /**
     * Gives the image posted for an option in core's file_info field, when the option was posted as "file".
     *
     * @param OrderItemInterface $item
     * @param int $optionId
     * @return ImageContentInterface|null
     */
    public function fileInfo(OrderItemInterface $item, int $optionId): ?ImageContentInterface
    {
        $posted = $item->getProductOption()?->getExtensionAttributes()?->getCustomOptions();
        foreach (is_array($posted) ? $posted : [] as $customOption) {
            if (!$customOption instanceof CustomOptionInterface || (int) $customOption->getOptionId() !== $optionId) {
                continue;
            }
            $value = $customOption instanceof DataObject
                ? $customOption->getData(CustomOptionInterface::OPTION_VALUE)
                : $customOption->getOptionValue();
            $image = $customOption->getExtensionAttributes()?->getFileInfo();
            return $value === 'file' && $image instanceof ImageContentInterface ? $image : null;
        }
        return null;
    }

    /**
     * Gives posted options the value the row's buy request is to keep, in place of the posted string.
     *
     * Core's order item repository builds the buy request from these objects when it saves the row
     * (ProductOptionProcessor::convertToBuyRequest), so the buy request gets the given shape. Only the CustomOption
     * models Magento's deserialization builds are changed; another implementation keeps its value.
     *
     * @param OrderItemInterface $item
     * @param array $values option id => value
     * @return void
     */
    public function replaceValues(OrderItemInterface $item, array $values): void
    {
        $posted = $item->getProductOption()?->getExtensionAttributes()?->getCustomOptions();
        if ($values === [] || !is_array($posted)) {
            return;
        }
        foreach ($posted as $customOption) {
            if ($customOption instanceof DataObject && $customOption instanceof CustomOptionInterface
                && array_key_exists((int) $customOption->getOptionId(), $values)
            ) {
                $value = $values[(int) $customOption->getOptionId()];
                $customOption->setData(CustomOptionInterface::OPTION_VALUE, $value);
            }
        }
    }

    /**
     * Takes the posted image off every option that is no File option of the product, and gives their ids.
     *
     * Core's CustomOption::getOptionValue stores the image of any option posted as "file" with a file_info while
     * the row is saved, whatever the catalog's option is, and puts its facts in the buy request. Without the
     * image the option keeps the value it was posted with. Only extension attributes of Magento's generated
     * kind are changed; another implementation keeps its image.
     *
     * @param OrderItemInterface $item
     * @param int[] $fileOptionIds the product's File options
     * @return int[] the ids of the options whose image was taken off
     */
    public function dropFileInfoOfOtherOptions(OrderItemInterface $item, array $fileOptionIds): array
    {
        $posted = $item->getProductOption()?->getExtensionAttributes()?->getCustomOptions();
        $dropped = [];
        foreach (is_array($posted) ? $posted : [] as $customOption) {
            if (!$customOption instanceof CustomOptionInterface
                || in_array((int) $customOption->getOptionId(), $fileOptionIds, true)
            ) {
                continue;
            }
            $extension = $customOption->getExtensionAttributes();
            if ($extension instanceof CustomOptionExtensionInterface && $extension instanceof AbstractSimpleObject
                && $extension->getFileInfo() !== null
            ) {
                $extension->setData('file_info', null);
                $dropped[] = (int) $customOption->getOptionId();
            }
        }
        return $dropped;
    }
}
