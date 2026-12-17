<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Plugin;

use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Reflection\DataObjectProcessor;

/**
 * Gives a date or time custom option of a Web API response as its stored value, the string the contract declares.
 *
 * The buy request keeps a date or time as the storefront's fields with date_internal beside them, at checkout and
 * on a row this module completes. Core's ProductOptionProcessor hands that array to the custom option it builds
 * for a read order, and the Web API writes it as a list of the field values: a value of the wrong type, which the
 * order API refuses when the order is posted back. The response gets date_internal instead. Only the response
 * changes: the custom option object, and the buy request a later save of the order rebuilds from it, keep the
 * array.
 */
class DateOptionValueOutputPlugin
{
    /**
     * Writes date_internal as the option_value of a custom option holding a date or time.
     *
     * @param DataObjectProcessor $subject
     * @param array $result the output core built
     * @param mixed $dataObject the object the output was built from
     * @param mixed $dataObjectType
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterBuildOutputDataArray(
        DataObjectProcessor $subject,
        array $result,
        mixed $dataObject,
        mixed $dataObjectType,
    ): array {
        if (!$dataObject instanceof CustomOptionInterface || !$dataObject instanceof DataObject
            || !array_key_exists(CustomOptionInterface::OPTION_VALUE, $result)
        ) {
            return $result;
        }
        $stored = $dataObject->getData(CustomOptionInterface::OPTION_VALUE);
        $dateInternal = is_array($stored) ? ($stored['date_internal'] ?? null) : null;
        if (is_string($dateInternal) && $dateInternal !== '') {
            $result[CustomOptionInterface::OPTION_VALUE] = $dateInternal;
        }
        return $result;
    }
}
