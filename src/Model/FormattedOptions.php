<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

/**
 * What core's option code made of a row's custom options: the options list and the sku.
 */
class FormattedOptions
{
    /**
     * Holds the options list and the sku.
     *
     * @param array $options the entries of product_options.options, each with the seven keys core writes:
     *     label, value, print_value, option_id, option_type, option_value, custom_view
     * @param string $sku the base sku with the options' parts, at most 255 characters
     * @param array $buyRequestValues option id => the value in the shape the checkout keeps it in the buy
     *     request, for each option whose shape differs from the posted string
     */
    public function __construct(
        public readonly array $options,
        public readonly string $sku,
        public readonly array $buyRequestValues = [],
    ) {
    }
}
