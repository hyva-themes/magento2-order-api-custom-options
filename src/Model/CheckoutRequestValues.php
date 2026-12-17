<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use DateTimeImmutable;
use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Type\DefaultType;

/**
 * Gives an option's value in the shape the checkout keeps it in the row's buy request.
 *
 * The order API keeps every posted value as the string it was posted as. The checkout keeps what the product
 * page's form posted: the value ids of a Checkbox or Multiple Select as a list, and a date or time as the form's
 * fields with the stored value beside them.
 *
 * - A list option: core's own Select::prepareOptionValueForRequest, which Magento's admin uses to rebuild a
 *   buy request from a stored value.
 * - A Time, and a Date or Date & Time where the store view enters dates in drop-downs
 *   (catalog/custom_options/use_calendar off, Magento's default): the fields the storefront's drop-downs post
 *   (Block\Product\View\Options\Type\Date: month, day and year in the order of
 *   catalog/custom_options/date_fields_order, then hour, minute and, in a 12-hour store, day_part; numbers without
 *   leading zeros), then date_internal, which core's Date::prepareForCart adds. The calendar setting changes only
 *   the date part of the form, so a Time is entered in drop-downs either way.
 * - Every other value, and a Date or Date & Time where the store view enters dates in a calendar: as posted. The
 *   calendar posts the date as the browser's date picker writes it.
 */
class CheckoutRequestValues
{
    /**
     * How Magento stores a date or time option's value after the checkout.
     */
    public const STORED_FORMAT = 'Y-m-d H:i:s';

    /**
     * The order of the date drop-downs where the store view sets none, as core's Date type reads it.
     */
    private const DEFAULT_DATE_FIELDS_ORDER = 'm,d,y';

    /**
     * The value of catalog/custom_options/time_format for a 24-hour clock.
     */
    private const TWENTY_FOUR_HOUR_FORMAT = '24h';

    /**
     * Gives the value as the checkout's buy request keeps it.
     *
     * @param Option $option an option of the product
     * @param Product $product the product the option belongs to
     * @param string $value the stored value: what the row's options list holds as option_value
     */
    public function forBuyRequest(Option $option, Product $product, string $value): string|array
    {
        $group = $option->getGroupByType();
        if ($group !== ProductCustomOptionInterface::OPTION_GROUP_SELECT
            && $group !== ProductCustomOptionInterface::OPTION_GROUP_DATE
        ) {
            return $value;
        }
        $type = $option->groupFactory($option->getType())->setOption($option)->setProduct($product);
        if ($group === ProductCustomOptionInterface::OPTION_GROUP_SELECT) {
            return $type->prepareOptionValueForRequest($value);
        }
        return $this->dateForm($option, $type, $value);
    }

    /**
     * Gives the date a stored date or time value names, or null when the value is not a stored date.
     *
     * PHP's parser reads 2026-02-31 as 3 March and 24:00 as the next day. A value is a stored date only when it
     * reads back exactly as posted, so a date that names no day of the calendar is never written as another one.
     */
    public function storedDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . self::STORED_FORMAT, $value);
        return $date !== false && $date->format(self::STORED_FORMAT) === $value ? $date : null;
    }

    /**
     * Gives a date or time as the storefront's drop-downs post it, with the stored value beside it.
     *
     * @param DefaultType $type core's date option type, for the store view's settings
     * @return string|array the value as posted for an option with a date where the store view uses a calendar, or
     *     for a value that is not a stored date
     */
    private function dateForm(Option $option, DefaultType $type, string $value): string|array
    {
        $date = $this->storedDate($value);
        $optionType = $option->getType();
        if ($date === null
            || ($optionType !== ProductCustomOptionInterface::OPTION_TYPE_TIME
                && (bool) $type->getConfigData('use_calendar'))
        ) {
            return $value;
        }
        $form = [];
        if ($optionType !== ProductCustomOptionInterface::OPTION_TYPE_TIME) {
            $fields = ['m' => ['month', 'n'], 'd' => ['day', 'j'], 'y' => ['year', 'Y']];
            $order = (string) ($type->getConfigData('date_fields_order') ?: self::DEFAULT_DATE_FIELDS_ORDER);
            foreach (array_map('trim', explode(',', $order)) as $letter) {
                if (isset($fields[$letter])) {
                    [$field, $format] = $fields[$letter];
                    $form[$field] = $date->format($format);
                }
            }
        }
        if ($optionType !== ProductCustomOptionInterface::OPTION_TYPE_DATE) {
            $twentyFourHours = $type->getConfigData('time_format') === self::TWENTY_FOUR_HOUR_FORMAT;
            $form['hour'] = $date->format($twentyFourHours ? 'G' : 'g');
            $form['minute'] = (string) (int) $date->format('i');
            if (!$twentyFourHours) {
                $form['day_part'] = $date->format('a');
            }
        }
        $form['date_internal'] = $value;
        return $form;
    }
}
