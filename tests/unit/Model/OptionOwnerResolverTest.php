<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\CatalogCustomOptions;
use Hyva\OrderApiCustomOptions\Model\FreshCatalogProduct;
use Hyva\OrderApiCustomOptions\Model\OptionOwnerResolver;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\CatalogMocks;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable as ConfigurableLinks;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whose options a row names: its own product's, or, for a configurable sold as one child row, its one parent's.
 */
class OptionOwnerResolverTest extends TestCase
{
    use CatalogMocks;

    /** @var array<int, Product> the catalog by product id */
    private array $catalog = [];

    /** @var array<int, int[]> child id => what getParentIdsByChild answers */
    private array $parents = [];

    /** @var array<int, array{0: int, 1: int}> every load: product id, store id */
    private array $loads = [];

    /**
     * A product that holds the options owns them with its own catalog sku as the base.
     */
    #[Test]
    public function aProductThatHoldsTheOptionsOwnsThemWithItsOwnCatalogSkuAsTheBase(): void
    {
        $this->catalog[40] = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text')]);

        $owner = $this->resolver()->resolve(40, 3, [5, 99]);

        self::assertSame($this->catalog[40], $owner->product);
        self::assertSame('cushion', $owner->baseSku);
        self::assertSame([[40, 3]], $this->loads);
    }

    /**
     * A product the catalog does not hold has no owner.
     */
    #[Test]
    public function aProductTheCatalogDoesNotHoldHasNoOwner(): void
    {
        self::assertNull($this->resolver()->resolve(404, 1, [5]));
    }

    /**
     * The child of one configurable is formatted through its parent on the childs sku.
     */
    #[Test]
    public function theChildOfOneConfigurableIsFormattedThroughItsParentOnTheChildsSku(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', []);
        $this->catalog[51] = $this->product(
            51,
            'shirt',
            'configurable',
            [$this->option(7, 'text'), $this->option(8, 'select', [1])],
        );
        $this->parents[50] = [51];

        $owner = $this->resolver()->resolve(50, 1, [7, 8]);

        self::assertSame($this->catalog[51], $owner->product);
        self::assertSame('shirt-blue', $owner->baseSku);
    }

    /**
     * A configurable row linked to its child owns its options with the childs sku as the base.
     */
    #[Test]
    public function aConfigurableRowLinkedToItsChildOwnsItsOptionsWithTheChildsSkuAsTheBase(): void
    {
        $this->catalog[51] = $this->product(51, 'shirt', 'configurable', [$this->option(7, 'text')]);

        $owner = $this->resolver()->resolve(51, 1, [7], 'shirt-blue');

        self::assertSame($this->catalog[51], $owner->product);
        self::assertSame('shirt-blue', $owner->baseSku);
        self::assertSame([[51, 1]], $this->loads);
    }

    /**
     * A configurable row without a linked child keeps its own catalog sku as the base.
     */
    #[Test]
    public function aConfigurableRowWithoutALinkedChildKeepsItsOwnCatalogSkuAsTheBase(): void
    {
        $this->catalog[51] = $this->product(51, 'shirt', 'configurable', [$this->option(7, 'text')]);

        self::assertSame('shirt', $this->resolver()->resolve(51, 1, [7])->baseSku);
        self::assertSame('shirt', $this->resolver()->resolve(51, 1, [7], null)->baseSku);
    }

    /**
     * One parent listed once per stored version counts once.
     */
    #[Test]
    public function oneParentListedOncePerStoredVersionCountsOnce(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', []);
        $this->catalog[51] = $this->product(51, 'shirt', 'configurable', [$this->option(7, 'text')]);
        $this->parents[50] = ['51', '51'];

        self::assertSame($this->catalog[51], $this->resolver()->resolve(50, 1, [7])->product);
    }

    /**
     * A child of two configurables has no owner.
     */
    #[Test]
    public function aChildOfTwoConfigurablesHasNoOwner(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', []);
        $this->catalog[51] = $this->product(51, 'shirt', 'configurable', [$this->option(7, 'text')]);
        $this->catalog[52] = $this->product(52, 'shirt-two', 'configurable', [$this->option(7, 'text')]);
        $this->parents[50] = [51, 52];

        self::assertNull($this->resolver()->resolve(50, 1, [7]));
    }

    /**
     * A product without the options and without a parent has no owner.
     */
    #[Test]
    public function aProductWithoutTheOptionsAndWithoutAParentHasNoOwner(): void
    {
        $this->catalog[50] = $this->product(50, 'mug', 'simple', [$this->option(1, 'text')]);

        self::assertNull($this->resolver()->resolve(50, 1, [7]));
    }

    /**
     * A parent that holds only some of the options is no owner.
     */
    #[Test]
    public function aParentThatHoldsOnlySomeOfTheOptionsIsNoOwner(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', []);
        $this->catalog[51] = $this->product(51, 'shirt', 'configurable', [$this->option(7, 'text')]);
        $this->parents[50] = [51];

        self::assertNull($this->resolver()->resolve(50, 1, [7, 8]));
    }

    /**
     * A parent that is no configurable is no owner.
     */
    #[Test]
    public function aParentThatIsNoConfigurableIsNoOwner(): void
    {
        $this->catalog[50] = $this->product(50, 'lamp', 'simple', []);
        $this->catalog[51] = $this->product(51, 'set', 'bundle', [$this->option(7, 'text')]);
        $this->parents[50] = [51];

        self::assertNull($this->resolver()->resolve(50, 1, [7]));
    }

    /**
     * A parent the catalog no longer holds is no owner.
     */
    #[Test]
    public function aParentTheCatalogNoLongerHoldsIsNoOwner(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', []);
        $this->parents[50] = [51];

        self::assertNull($this->resolver()->resolve(50, 1, [7]));
    }

    /**
     * A product holding some of the options owns them and its parent is not asked.
     */
    #[Test]
    public function aProductHoldingSomeOfTheOptionsOwnsThemAndItsParentIsNotAsked(): void
    {
        $this->catalog[50] = $this->product(50, 'shirt-blue', 'simple', [$this->option(7, 'text')]);
        $this->parents[50] = [51];

        $owner = $this->resolver()->resolve(50, 1, [7, 8]);

        self::assertSame($this->catalog[50], $owner->product);
        self::assertSame([[50, 1]], $this->loads);
    }

    /**
     * Options the product loaded without are read from its collection.
     */
    #[Test]
    public function optionsTheProductLoadedWithoutAreReadFromItsCollection(): void
    {
        $option = $this->option(7, 'text');
        $product = $this->product(50, 'mug', 'simple', []);
        $product->unsetData('options');
        $product->setData('has_options', true);
        $product->method('getProductOptionsCollection')->willReturn([$option]);
        $this->catalog[50] = $product;

        $owner = $this->resolver()->resolve(50, 1, [7]);

        self::assertSame($product, $owner->product);
        self::assertSame([$option], $product->getOptions());
        self::assertSame($product, $option->getProduct());
    }

    /**
     * The resolver on the test's catalog.
     */
    private function resolver(): OptionOwnerResolver
    {
        $catalogProduct = $this->createMock(FreshCatalogProduct::class);
        $catalogProduct->method('load')->willReturnCallback(function (int $id, int $storeId): ?Product {
            $this->loads[] = [$id, $storeId];
            return $this->catalog[$id] ?? null;
        });
        $links = $this->createMock(ConfigurableLinks::class);
        $links->method('getParentIdsByChild')->willReturnCallback(
            fn ($childId): array => $this->parents[(int) $childId] ?? [],
        );
        return new OptionOwnerResolver($catalogProduct, new CatalogCustomOptions(), $links);
    }
}
