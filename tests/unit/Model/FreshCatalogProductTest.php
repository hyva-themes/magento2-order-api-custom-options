<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\FreshCatalogProduct;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ProductFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every row is formatted on a product instance of its own, never on the one the product repository keeps: core's
 * option code leaves the chosen options on the instance, and two rows of one product share nothing.
 */
class FreshCatalogProductTest extends TestCase
{
    /** @var array<int, Product> */
    private array $created = [];

    /**
     * Every load is a new instance in the store view asked.
     */
    #[Test]
    public function everyLoadIsANewInstanceInTheStoreViewAsked(): void
    {
        $loader = new FreshCatalogProduct($this->factory(40));

        $first = $loader->load(40, 3);
        $second = $loader->load(40, 3);

        self::assertNotSame($first, $second);
        self::assertCount(2, $this->created);
        self::assertSame(3, $first->getData('store_id'));
        self::assertSame(3, $second->getData('store_id'));
    }

    /**
     * An id the catalog does not hold gives nothing.
     */
    #[Test]
    public function anIdTheCatalogDoesNotHoldGivesNothing(): void
    {
        self::assertNull((new FreshCatalogProduct($this->factory(null)))->load(404, 1));
    }

    /**
     * A product factory that records what it creates.
     *
     * @param int|null $loadedId
     */
    private function factory(?int $loadedId): ProductFactory
    {
        $factory = $this->createMock(ProductFactory::class);
        $factory->method('create')->willReturnCallback(function () use ($loadedId): Product {
            $product = $this->getMockBuilder(Product::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['load', 'getId'])
                ->getMock();
            $product->expects(self::once())->method('load')->willReturnSelf();
            $product->method('getId')->willReturn($loadedId);
            $this->created[] = $product;
            return $product;
        });
        return $factory;
    }
}
