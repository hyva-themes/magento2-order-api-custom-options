<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Plugin;

use Hyva\OrderApiCustomOptions\Model\CustomOptionRows;
use Hyva\OrderApiCustomOptions\Plugin\CompleteCustomOptionRowsPlugin;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rows are completed just before the repository saves the order, and the order goes on to the save as it is.
 */
class CompleteCustomOptionRowsPluginTest extends TestCase
{
    /**
     * The order is completed and handed on to the save.
     */
    #[Test]
    public function theOrderIsCompletedAndHandedOnToTheSave(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $rows = $this->createMock(CustomOptionRows::class);
        $rows->expects(self::once())->method('complete')->with($order);
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects(self::never())->method(self::anything());

        self::assertSame([$order], (new CompleteCustomOptionRowsPlugin($rows))->beforeSave($repository, $order));
    }
}
