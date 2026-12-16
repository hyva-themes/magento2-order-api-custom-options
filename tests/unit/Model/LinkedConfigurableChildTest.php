<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\LinkedConfigurableChild;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\OrderRows;
use Magento\Sales\Api\Data\OrderItemInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The sku a configurable row's options are appended to, where the row is linked to its child as at checkout: the
 * child's, as core's configurable type passes it on.
 */
class LinkedConfigurableChildTest extends TestCase
{
    use OrderRows;

    /**
     * A configurable row linked to its child gives the child's sku core wrote on it.
     */
    #[Test]
    public function aConfigurableRowLinkedToItsChildGivesTheChildsSkuCoreWroteOnIt(): void
    {
        $row = $this->configurableRow(['simple_sku' => 'shirt-blue', 'simple_name' => 'Shirt blue']);
        $this->posted(50, 'shirt-blue', [])->setParentItem($row);

        self::assertSame('shirt-blue', (new LinkedConfigurableChild())->sku($row));
    }

    /**
     * A configurable row no child is linked to gives none.
     */
    #[Test]
    public function aConfigurableRowNoChildIsLinkedToGivesNone(): void
    {
        $row = $this->configurableRow(['simple_sku' => 'shirt-blue']);

        self::assertNull((new LinkedConfigurableChild())->sku($row));
    }

    /**
     * A child that names a copy of the configurable row, as the webapi hands it over, links nothing.
     */
    #[Test]
    public function aChildThatNamesACopyOfTheConfigurableRowLinksNothing(): void
    {
        $row = $this->configurableRow([]);
        $child = $this->posted(50, 'shirt-blue', []);
        $child->setData(
            OrderItemInterface::PARENT_ITEM,
            self::item(['sku' => 'shirt-blue', 'product_id' => 51, 'product_type' => 'configurable']),
        );

        self::assertNull((new LinkedConfigurableChild())->sku($row));
    }

    /**
     * A linked configurable row without the child's sku gives none.
     */
    #[Test]
    public function aLinkedConfigurableRowWithoutTheChildsSkuGivesNone(): void
    {
        foreach ([null, ['simple_name' => 'Shirt blue'], ['simple_sku' => ''], ['simple_sku' => ['x']]] as $options) {
            $row = $this->configurableRow($options);
            $this->posted(50, 'shirt-blue', [])->setParentItem($row);

            self::assertNull((new LinkedConfigurableChild())->sku($row), json_encode($options));
        }
    }

    /**
     * A row of another type with a row under it gives none.
     */
    #[Test]
    public function aRowOfAnotherTypeWithARowUnderItGivesNone(): void
    {
        $bundle = $this->posted(170, 'set', [], ['product_type' => 'bundle']);
        $bundle->setProductOptions(['simple_sku' => 'lamp']);
        $this->posted(171, 'lamp', [])->setParentItem($bundle);
        $childAlone = $this->posted(50, 'shirt-blue', []);

        self::assertNull((new LinkedConfigurableChild())->sku($bundle));
        self::assertNull((new LinkedConfigurableChild())->sku($childAlone));
    }

    /**
     * A configurable row as the configurables package leaves it: the child's sku, its product options.
     *
     * @param array|null $productOptions
     * @return \Magento\Sales\Model\Order\Item
     */
    private function configurableRow(?array $productOptions): \Magento\Sales\Model\Order\Item
    {
        $row = $this->posted(51, 'shirt-blue', ['7' => 'A'], ['product_type' => 'configurable']);
        if ($productOptions !== null) {
            $row->setProductOptions($productOptions);
        }
        return $row;
    }
}
