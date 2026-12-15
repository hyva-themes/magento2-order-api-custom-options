<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Plugin;

use Hyva\OrderApiCustomOptions\Model\CustomOptionRows;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Writes the options list and the sku of a posted row with custom options before the order repository saves
 * the order. Nothing is saved, wrapped or retried here.
 */
class CompleteCustomOptionRowsPlugin
{
    /**
     * Takes the completion.
     *
     * @param CustomOptionRows $rows
     */
    public function __construct(
        private readonly CustomOptionRows $rows,
    ) {
    }

    /**
     * Completes the order's rows before it is saved.
     *
     * @param OrderRepositoryInterface $subject
     * @param OrderInterface $order
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeSave(OrderRepositoryInterface $subject, OrderInterface $order): array
    {
        $this->rows->complete($order);
        return [$order];
    }
}
