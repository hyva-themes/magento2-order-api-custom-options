<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\PostedCustomOptions;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\OrderRows;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Api\Data\ProductOptionExtensionInterface;
use Magento\Catalog\Api\Data\ProductOptionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The options a client posted, read as Magento keeps them in the row's buy request.
 */
class PostedCustomOptionsTest extends TestCase
{
    use OrderRows;

    /**
     * They are read by option id as posted.
     */
    #[Test]
    public function theyAreReadByOptionIdAsPosted(): void
    {
        $row = $this->posted(40, 'cushion', ['5' => 'LBH', '7' => '33,31', '8' => '2026-12-24 00:00:00']);

        self::assertSame(
            ['5' => 'LBH', '7' => '33,31', '8' => '2026-12-24 00:00:00'],
            (new PostedCustomOptions())->read($row),
        );
    }

    /**
     * The value file is read without cores file handling.
     */
    #[Test]
    public function theValueFileIsReadWithoutCoresFileHandling(): void
    {
        // CustomOption::getOptionValue would store a posted file_info in the media folder; the model built here has
        // no file processor, so calling it would fail.
        $row = $this->posted(43, 'print', ['9' => 'file']);

        self::assertSame(['9' => 'file'], (new PostedCustomOptions())->read($row));
    }

    /**
     * An option of another implementation is read through the interface.
     */
    #[Test]
    public function anOptionOfAnotherImplementationIsReadThroughTheInterface(): void
    {
        $option = $this->createMock(CustomOptionInterface::class);
        $option->method('getOptionId')->willReturn('5');
        $option->method('getOptionValue')->willReturn('AB');
        $extension = $this->createMock(ProductOptionExtensionInterface::class);
        $extension->method('getCustomOptions')->willReturn([$option]);
        $productOption = $this->createMock(ProductOptionInterface::class);
        $productOption->method('getExtensionAttributes')->willReturn($extension);
        $row = self::item(['product_option' => $productOption]);

        self::assertSame(['5' => 'AB'], (new PostedCustomOptions())->read($row));
    }

    /**
     * A row without custom options gives none.
     */
    #[Test]
    public function aRowWithoutCustomOptionsGivesNone(): void
    {
        $extension = $this->createMock(ProductOptionExtensionInterface::class);
        $extension->method('getCustomOptions')->willReturn(null);
        $productOption = $this->createMock(ProductOptionInterface::class);
        $productOption->method('getExtensionAttributes')->willReturn($extension);

        self::assertSame([], (new PostedCustomOptions())->read(self::item(['sku' => 'mug'])));
        self::assertSame([], (new PostedCustomOptions())->read(self::item(['product_option' => $productOption])));
    }
}
