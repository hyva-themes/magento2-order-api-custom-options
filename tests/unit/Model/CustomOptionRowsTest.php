<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\CatalogCustomOptions;
use Hyva\OrderApiCustomOptions\Model\CoreOptionFormatter;
use Hyva\OrderApiCustomOptions\Model\CustomOptionRows;
use Hyva\OrderApiCustomOptions\Model\LinkedConfigurableChild;
use Hyva\OrderApiCustomOptions\Model\OptionOwner;
use Hyva\OrderApiCustomOptions\Model\OptionOwnerResolver;
use Hyva\OrderApiCustomOptions\Model\PostedCustomOptions;
use Hyva\OrderApiCustomOptions\Model\StorefrontEnvironment;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\CatalogMocks;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\OrderRows;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Hyva\OrderApiCustomOptions\Model\PhotoCopy;
use Hyva\OrderApiCustomOptions\Model\PostedPhoto;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * A posted row with custom options gets the options list and the sku the checkout writes, or stays exactly as
 * posted: the order is never refused over its custom options.
 */
class CustomOptionRowsTest extends TestCase
{
    use CatalogMocks;
    use OrderRows;

    private const LIST = [
        ['label' => 'Monogram', 'value' => 'LBH', 'print_value' => 'LBH', 'option_id' => '5',
            'option_type' => 'field', 'option_value' => 'LBH', 'custom_view' => false],
        ['label' => 'Embossing', 'value' => 'Gold foil', 'print_value' => 'Gold foil', 'option_id' => '6',
            'option_type' => 'drop_down', 'option_value' => '12', 'custom_view' => false],
    ];

    /** @var array<int, array{0: int, 1: int, 2: int[]}> every owner asked: product id, store id, option ids */
    private array $resolved = [];

    /** @var array<int, string|null> the linked child's sku every owner was asked with */
    private array $childSkus = [];

    /** @var int[] the store views the formatting ran in */
    private array $storefronts = [];

    /** @var array<int, array{0: string, 1: array}> */
    private array $logged = [];

    /** @var array option id => the image posted for it */
    private array $images = [];

    /** @var array the facts of every photo stored */
    private array $stored = [];

    /** @var string[] the titles of the photos copied to the order folder */
    private array $copied = [];

    /** @var array<int, array{0: string, 1: array}> the errors logged */
    private array $errors = [];

    /** @var bool whether the copy leaves the order folder without the file, as core does when it gives up */
    private bool $copyFails = false;

    /** @var callable[] what runs when the order's save commits */
    private array $commitCallbacks = [];

    /**
     * Option id => the value the buy request is to keep, where its shape differs from the posted string.
     *
     * @var array
     */
    private array $shaped = [];

    /** @var callable(int, int, ?string): ?OptionOwner */
    private $owner;

    /**
     * Starts a case.
     */
    protected function setUp(): void
    {
        $this->owner = fn (int $productId, int $storeId, ?string $childSku): ?OptionOwner
            => new OptionOwner($this->cushion(), $childSku ?? 'cushion');
    }

    /**
     * A posted row gets the options list and the sku and keeps what it was posted with.
     */
    #[Test]
    public function aPostedRowGetsTheOptionsListAndTheSkuAndKeepsWhatItWasPostedWith(): void
    {
        $row = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);
        $productOption = $row->getProductOption();

        $this->rows()->complete($this->order([$row]));

        self::assertSame(['options' => self::LIST], $row->getProductOptions());
        self::assertSame('cushion-GOLD', $row->getSku());
        self::assertSame($productOption, $row->getProductOption());
        self::assertSame(
            ['5' => 'LBH', '6' => '12'],
            (new PostedCustomOptions())->read($row),
            'the posted options, which core turns into the buy request, are left as posted',
        );
        self::assertSame([[40, 1, [5, 6]]], $this->resolved);
    }

    /**
     * The keys another module wrote on the row stay.
     */
    #[Test]
    public function theKeysAnotherModuleWroteOnTheRowStay(): void
    {
        $bundleKeys = [
            'bundle_options' => [9 => ['option_id' => 9, 'label' => 'Lamp', 'value' => []]],
            'product_calculations' => 1,
            'shipment_type' => 0,
            'additional_options' => [['label' => 'Length', 'value' => '2 m']],
        ];
        $row = $this->posted(170, 'set', ['5' => 'LBH', '6' => '12'], ['product_type' => 'bundle']);
        $row->setProductOptions($bundleKeys);

        $this->rows()->complete($this->order([$row]));

        self::assertSame($bundleKeys + ['options' => self::LIST], $row->getProductOptions());
    }

    /**
     * A row without custom options is left alone.
     */
    #[Test]
    public function aRowWithoutCustomOptionsIsLeftAlone(): void
    {
        $row = $this->posted(40, 'mug', []);

        $this->rows()->complete($this->order([$row]));

        self::assertNull($row->getProductOptions());
        self::assertSame('mug', $row->getSku());
        self::assertSame([], $this->resolved);
    }

    /**
     * A stored row is left alone.
     */
    #[Test]
    public function aStoredRowIsLeftAlone(): void
    {
        $row = $this->posted(40, 'cushion', ['5' => 'LBH'], ['item_id' => 301]);

        $this->rows()->complete($this->order([$row]));

        self::assertNull($row->getProductOptions());
        self::assertSame('cushion', $row->getSku());
        self::assertSame([], $this->resolved);
    }

    /**
     * A row under a parent row is left as core leaves it.
     */
    #[Test]
    public function aRowUnderAParentRowIsLeftAsCoreLeavesIt(): void
    {
        $underParent = $this->posted(50, 'shirt-blue', ['7' => 'A']);
        $underParent->setData(
            OrderItemInterface::PARENT_ITEM,
            self::item(['sku' => 'shirt', 'product_type' => 'configurable']),
        );
        $withParentId = $this->posted(51, 'shirt-red', ['7' => 'A'], ['parent_item_id' => 300]);

        $this->rows()->complete($this->order([$underParent, $withParentId]));

        self::assertNull($underParent->getProductOptions());
        self::assertNull($withParentId->getProductOptions());
        self::assertSame([], $this->resolved);
    }

    /**
     * A configurable row linked to its child gets the childs sku with the options parts and the child is left alone.
     */
    #[Test]
    public function aConfigurableRowLinkedToItsChildGetsTheChildsSkuWithTheOptionsPartsAndTheChildIsLeftAlone(): void
    {
        $linked = [
            'attributes_info' => [['label' => 'Colour', 'value' => 'Blue']],
            'simple_name' => 'Shirt blue',
            'simple_sku' => 'shirt-blue',
            'product_calculations' => 1,
            'shipment_type' => 0,
        ];
        $row = $this->posted(51, 'shirt-blue', ['5' => 'LBH', '6' => '12'], ['product_type' => 'configurable']);
        $row->setProductOptions($linked);
        $child = $this->posted(50, 'shirt-blue', []);
        $child->setParentItem($row);

        $this->rows()->complete($this->order([$row, $child]));

        self::assertSame('shirt-blue-GOLD', $row->getSku());
        self::assertSame($linked + ['options' => self::LIST], $row->getProductOptions());
        self::assertSame([[51, 1, [5, 6]]], $this->resolved);
        self::assertSame(['shirt-blue'], $this->childSkus);
        self::assertSame('shirt-blue', $child->getSku());
        self::assertNull($child->getProductOptions());
    }

    /**
     * A row with no child linked to it is asked for with no child sku.
     */
    #[Test]
    public function aRowWithNoChildLinkedToItIsAskedForWithNoChildSku(): void
    {
        $alone = $this->posted(51, 'shirt', ['5' => 'LBH'], ['product_type' => 'configurable']);
        $childAlone = $this->posted(50, 'shirt-blue', ['5' => 'LBH']);

        $this->rows()->complete($this->order([$alone, $childAlone]));

        self::assertSame([null, null], $this->childSkus);
    }

    /**
     * A row that has its list is not written again nor its sku suffixed again.
     */
    #[Test]
    public function aRowThatHasItsListIsNotWrittenAgainNorItsSkuSuffixedAgain(): void
    {
        $row = $this->posted(40, 'cushion-GOLD', ['5' => 'LBH', '6' => '12']);
        $row->setProductOptions(['info_buyRequest' => ['qty' => 1], 'options' => self::LIST]);

        $this->rows()->complete($this->order([$row]));

        self::assertSame('cushion-GOLD', $row->getSku());
        self::assertSame(['info_buyRequest' => ['qty' => 1], 'options' => self::LIST], $row->getProductOptions());
        self::assertSame([], $this->resolved);
    }

    /**
     * The same unsaved order completed twice is completed once.
     */
    #[Test]
    public function theSameUnsavedOrderCompletedTwiceIsCompletedOnce(): void
    {
        $row = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);
        $order = $this->order([$row]);

        $this->rows()->complete($order);
        $this->rows()->complete($order);

        self::assertSame('cushion-GOLD', $row->getSku());
        self::assertSame(['options' => self::LIST], $row->getProductOptions());
        self::assertCount(1, $this->resolved);
    }

    /**
     * Two rows of one product are each formatted on a product of their own.
     */
    #[Test]
    public function twoRowsOfOneProductAreEachFormattedOnAProductOfTheirOwn(): void
    {
        $products = [];
        $this->owner = function () use (&$products): OptionOwner {
            $products[] = $product = $this->cushion();
            return new OptionOwner($product, 'cushion');
        };
        $first = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);
        $second = $this->posted(40, 'cushion', ['5' => 'ZZ']);

        $this->rows()->complete($this->order([$first, $second]));

        self::assertCount(2, $products);
        self::assertNotSame($products[0], $products[1]);
        $isPreparation = static fn (array $call): bool => $call[0] === 'prepare';
        $prepared = array_values(array_filter($this->typeCalls, $isPreparation));
        self::assertSame($products[0], $prepared[0][1]['product']);
        self::assertSame($products[1], $prepared[1][1]['product']);
        self::assertSame([5 => 'ZZ'], $prepared[1][1]['options']);
    }

    /**
     * A row without an owner stays exactly as posted.
     */
    #[Test]
    public function aRowWithoutAnOwnerStaysExactlyAsPosted(): void
    {
        $this->owner = static fn (): ?OptionOwner => null;
        $row = $this->posted(404, 'gone', ['5' => 'LBH']);
        $before = $row->getData();

        $this->rows()->complete($this->order([$row]));

        self::assertSame($before, $row->getData());
        self::assertSame([], $this->logged);
    }

    /**
     * What core throws leaves the row as posted is logged and the next row is still completed.
     */
    #[Test]
    public function whatCoreThrowsLeavesTheRowAsPostedIsLoggedAndTheNextRowIsStillCompleted(): void
    {
        $failing = $this->posted(42, 'voucher', ['8' => '2026-12-24 00:00:00']);
        $before = $failing->getData();
        $next = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);
        $this->owner = function (int $productId): OptionOwner {
            if ($productId !== 42) {
                return new OptionOwner($this->cushion(), 'cushion');
            }
            $type = $this->createMock(Simple::class);
            $type->method('prepareForCartAdvanced')->willReturnCallback(static fn ($request, $product) => [$product]);
            $type->method('getOrderOptions')->willThrowException(
                new \Exception('Failed to parse time string (not a date)'),
            );
            return new OptionOwner(
                $this->product(42, 'voucher', 'simple', [$this->option(8, 'date')], $type),
                'voucher',
            );
        };

        $this->rows()->complete($this->order([$failing, $next]));

        self::assertSame($before, $failing->getData());
        self::assertSame('cushion-GOLD', $next->getSku());
        self::assertCount(1, $this->logged);
        self::assertSame('voucher', $this->logged[0][1]['sku']);
        self::assertSame('Failed to parse time string (not a date)', $this->logged[0][1]['exception']->getMessage());
    }

    /**
     * A failure after the list was made writes nothing.
     */
    #[Test]
    public function aFailureAfterTheListWasMadeWritesNothing(): void
    {
        $this->owner = function (): OptionOwner {
            $type = $this->createMock(Simple::class);
            $type->method('prepareForCartAdvanced')->willReturnCallback(static fn ($request, $product) => [$product]);
            $type->method('getOrderOptions')->willReturn(['options' => self::LIST]);
            $type->method('getOptionSku')->willThrowException(new \TypeError('sku'));
            return new OptionOwner(
                $this->product(40, 'cushion', 'simple', [$this->option(5, 'text')], $type),
                'cushion',
            );
        };
        $row = $this->posted(40, 'cushion', ['5' => 'LBH']);

        $this->rows()->complete($this->order([$row]));

        self::assertNull($row->getProductOptions());
        self::assertSame('cushion', $row->getSku());
    }

    /**
     * A database error while reading the catalog leaves the row as posted.
     */
    #[Test]
    public function aDatabaseErrorWhileReadingTheCatalogLeavesTheRowAsPosted(): void
    {
        $this->owner = static function (): never {
            throw new \Zend_Db_Statement_Exception('SQLSTATE[HY000]: General error');
        };
        $row = $this->posted(40, 'cushion', ['5' => 'LBH']);

        $this->rows()->complete($this->order([$row]));

        self::assertNull($row->getProductOptions());
        self::assertCount(1, $this->logged);
    }

    /**
     * The rows store view is used and otherwise the orders.
     */
    #[Test]
    public function theRowsStoreViewIsUsedAndOtherwiseTheOrders(): void
    {
        $own = $this->posted(40, 'cushion', ['5' => 'LBH'], ['store_id' => 3]);
        $none = $this->posted(40, 'cushion', ['5' => 'LBH'], ['store_id' => null]);

        $this->rows()->complete($this->order([$own, $none], 2));

        self::assertSame([3, 2], $this->storefronts);
        self::assertSame([3, 2], array_column($this->resolved, 1));
    }

    /**
     * A row that is no order item model is left alone.
     */
    #[Test]
    public function aRowThatIsNoOrderItemModelIsLeftAlone(): void
    {
        $row = $this->createMock(OrderItemInterface::class);
        $row->expects(self::never())->method('setSku');

        $this->rows()->complete($this->order([$row]));

        self::assertSame([], $this->resolved);
    }

    /**
     * The buy request gets the checkout's shape through the posted options core reads it from.
     */
    #[Test]
    public function theBuyRequestGetsTheCheckoutsShapeThroughThePostedOptions(): void
    {
        $this->shaped = [6 => ['12']];
        $row = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);

        $this->rows()->complete($this->order([$row]));

        $values = [];
        foreach ($row->getProductOption()->getExtensionAttributes()->getCustomOptions() as $option) {
            $values[$option->getOptionId()] = $option->getOptionValue();
        }
        self::assertSame(['5' => 'LBH', '6' => ['12']], $values);
    }

    /**
     * A row left as posted keeps the posted strings in its buy request.
     */
    #[Test]
    public function aRowLeftAsPostedKeepsThePostedStrings(): void
    {
        $this->shaped = [6 => ['12']];
        $this->owner = static fn (): ?OptionOwner => null;
        $row = $this->posted(40, 'cushion', ['5' => 'LBH', '6' => '12']);

        $this->rows()->complete($this->order([$row]));

        self::assertSame(['5' => 'LBH', '6' => '12'], (new PostedCustomOptions())->read($row));
    }

    /**
     * A posted photo is stored once, written as the checkout writes it, and copied once the save commits.
     */
    #[Test]
    public function aPhotoIsStoredWrittenAndCopiedWhenTheSaveCommits(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(5, 'Title', 'Dawn'),
            self::entryOf(9, 'Artwork', 'art.png', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.png');
        $row = $this->posted(43, 'print', ['5' => 'Dawn', '9' => 'file']);

        $this->rows()->complete($this->order([$row]));

        self::assertCount(1, $this->stored);
        $entries = array_column($row->getProductOptions()['options'], null, 'label');
        self::assertSame('photo art.png', $entries['Artwork']['value']);
        self::assertSame(self::photoFacts('art.png'), (new PostedCustomOptions())->read($row)['9']);
        self::assertSame([], $this->copied, 'nothing is copied before the save commits');
        self::assertCount(1, $this->commitCallbacks);
        $row->setItemId(301);
        ($this->commitCallbacks[0])();
        self::assertSame(['art.png'], $this->copied);
    }

    /**
     * A photo the copy did not put in the order folder is logged with what to copy where.
     */
    #[Test]
    public function aPhotoTheCopyDidNotPutInTheOrderFolderIsLogged(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(9, 'Artwork', 'art.png', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.png');
        $this->copyFails = true;
        $row = $this->posted(43, 'print', ['9' => 'file']);
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getIncrementId')->willReturn('000000042');
        $row->setOrder($order);

        $this->rows()->complete($this->order([$row]));
        $row->setItemId(301);
        ($this->commitCallbacks[0])();

        self::assertCount(1, $this->errors);
        [$message, $context] = $this->errors[0];
        self::assertStringContainsString('was not copied to the order folder', $message);
        self::assertSame('000000042', $context['order']);
        self::assertSame('custom_options/quote/a/r/art.png', $context['quote_path']);
        self::assertSame('custom_options/order/a/r/art.png', $context['order_path']);
    }

    /**
     * A save that never stored the row copies nothing.
     */
    #[Test]
    public function aSaveThatNeverStoredTheRowCopiesNothing(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(9, 'Artwork', 'art.png', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.png');
        $row = $this->posted(43, 'print', ['9' => 'file']);

        $this->rows()->complete($this->order([$row]));
        ($this->commitCallbacks[0])();

        self::assertSame([], $this->copied);
    }

    /**
     * A photo the option does not take leaves the row as posted, stored once, and is logged.
     */
    #[Test]
    public function aPhotoTheOptionDoesNotTakeLeavesTheRowAsPostedStoredOnce(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(5, 'Title', 'Dawn'),
        ]]), 'print');
        $this->images[9] = $this->image('huge.png');
        $row = $this->posted(43, 'print', ['5' => 'Dawn', '9' => 'file']);

        $this->rows()->complete($this->order([$row]));

        self::assertNull($row->getProductOptions());
        self::assertSame('print', $row->getSku());
        self::assertCount(1, $this->stored);
        self::assertSame(
            ['5' => 'Dawn', '9' => self::photoFacts('huge.png')],
            (new PostedCustomOptions())->read($row),
            'core gets the stored facts and does not store the image a second time',
        );
        self::assertSame([], $this->commitCallbacks);
        self::assertSame('A photo of an order row left as posted: the option does not take it.', $this->logged[0][0]);
    }

    /**
     * A file option not posted as an image, or two file options, leave the row to core.
     */
    #[Test]
    public function aFileOptionWithoutAnImageOrTwoFileOptionsLeaveTheRowToCore(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(9, 'Artwork', 'art.png', 'file'),
        ]]), 'print');
        $named = $this->posted(43, 'print', ['9' => 'art.png']);
        $this->images[9] = $this->image('a.png');
        $this->images[10] = $this->image('b.png');
        $two = $this->posted(43, 'print', ['9' => 'file', '10' => 'file']);

        $this->rows()->complete($this->order([$named, $two]));

        self::assertNull($named->getProductOptions());
        self::assertNull($two->getProductOptions());
        self::assertSame([], $this->stored);
        self::assertSame(['9' => 'file', '10' => 'file'], (new PostedCustomOptions())->read($two));
    }

    /**
     * A file_info posted on an option that is no File option, or on an option the product does not hold, is
     * dropped before Magento's save could store the image; the posted value stays.
     */
    #[Test]
    public function aFileInfoOnAnOptionThatIsNoFileOptionIsDroppedAndItsValueKept(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(5, 'Title', 'file'),
            self::entryOf(9, 'Artwork', 'art.png', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.png');
        $row = $this->posted(
            43,
            'print',
            ['5' => 'file', '77' => 'file', '9' => 'file'],
            [],
            ['5' => $this->image('text.png'), '77' => $this->image('unknown.png'), '9' => $this->images[9]],
        );

        $this->rows()->complete($this->order([$row]));

        self::assertNull($this->fileInfoOf($row, 5));
        self::assertNull($this->fileInfoOf($row, 77));
        self::assertSame(['5' => 'file', '77' => 'file', '9' => self::photoFacts('art.png')], (new PostedCustomOptions())->read($row));
        self::assertCount(1, $this->stored);
        self::assertSame(
            'An image posted in file_info for an option that is no File option of the product was not stored.',
            $this->logged[0][0],
        );
        self::assertSame([5, 77], $this->logged[0][1]['option_ids']);
    }

    /**
     * A photo posted with a protected extension is never stored, and the row is left as posted.
     */
    #[Test]
    public function aPhotoWithAProtectedExtensionIsNeverStored(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(9, 'Artwork', 'art.php', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.php');
        $row = $this->posted(43, 'print', ['9' => 'file'], [], ['9' => $this->images[9]]);

        $this->rows()->complete($this->order([$row]));

        self::assertSame([], $this->stored);
        self::assertNull($this->fileInfoOf($row, 9), 'the save stores nothing either');
        self::assertNull($row->getProductOptions());
        self::assertSame(['9' => 'file'], (new PostedCustomOptions())->read($row));
        self::assertStringContainsString('protected extension', $this->logged[0][0]);
    }

    /**
     * A photo whose name has an extension the option does not allow is stored once and the row left as posted.
     */
    #[Test]
    public function aPhotoWithAnExtensionTheOptionDoesNotAllowLeavesTheRowAsPosted(): void
    {
        $this->owner = fn (): OptionOwner => new OptionOwner($this->print(['options' => [
            self::entryOf(9, 'Artwork', 'art.bmp', 'file'),
        ]]), 'print');
        $this->images[9] = $this->image('art.bmp');
        $row = $this->posted(43, 'print', ['9' => 'file']);

        $this->rows()->complete($this->order([$row]));

        self::assertCount(1, $this->stored);
        self::assertNull($row->getProductOptions());
        self::assertSame(['9' => self::photoFacts('art.bmp')], (new PostedCustomOptions())->read($row));
        self::assertSame('A photo of an order row left as posted: the option does not take it.', $this->logged[0][0]);
    }

    /**
     * A file_info on a row whose product is not found is left to core.
     */
    #[Test]
    public function aFileInfoOnARowWithoutAnOwnerIsLeftToCore(): void
    {
        $this->owner = static fn (): ?OptionOwner => null;
        $image = $this->image('art.png');
        $row = $this->posted(43, 'print', ['9' => 'file'], [], ['9' => $image]);

        $this->rows()->complete($this->order([$row]));

        self::assertSame($image, $this->fileInfoOf($row, 9));
    }

    /**
     * The image a posted option carries in its file_info.
     *
     * @param Item $row
     * @param int $optionId
     * @return ImageContentInterface|null
     */
    private function fileInfoOf(Item $row, int $optionId): ?ImageContentInterface
    {
        foreach ($row->getProductOption()->getExtensionAttributes()->getCustomOptions() as $option) {
            if ((int) $option->getOptionId() === $optionId) {
                return $option->getExtensionAttributes()->getFileInfo();
            }
        }
        return null;
    }

    /**
     * A cushion whose type makes the list above and appends -GOLD.
     */
    private function cushion(): \Magento\Catalog\Model\Product
    {
        return $this->product(
            40,
            'cushion',
            'simple',
            [$this->option(5, 'text'), $this->option(6, 'select', [11, 12])],
            $this->coreType(self::LIST, '-GOLD'),
        );
    }

    /**
     * A print with a text option, two file options and a type that makes the given list.
     *
     * @param array $orderOptions what getOrderOptions answers
     * @return \Magento\Catalog\Model\Product
     */
    private function print(array $orderOptions): \Magento\Catalog\Model\Product
    {
        return $this->product(
            43,
            'print',
            'simple',
            [$this->option(5, 'text'), $this->option(9, 'file'), $this->option(10, 'file')],
            $this->coreType($orderOptions['options']),
        );
    }

    /**
     * An options list entry.
     *
     * @param int $optionId
     * @param string $label
     * @param string $value
     * @param string $type
     * @return array
     */
    private static function entryOf(int $optionId, string $label, string $value, string $type = 'field'): array
    {
        return self::entry($optionId, $label, $value, $type);
    }

    /**
     * A posted image.
     *
     * @param string $name
     * @return ImageContentInterface
     */
    private function image(string $name): ImageContentInterface
    {
        $image = $this->createMock(ImageContentInterface::class);
        $image->method('getName')->willReturn($name);
        return $image;
    }

    /**
     * The completion with the test's owners, storefront and logger.
     */
    private function rows(): CustomOptionRows
    {
        $owners = $this->createMock(OptionOwnerResolver::class);
        $owners->method('resolve')->willReturnCallback(function (
            int $productId,
            int $storeId,
            array $optionIds,
            ?string $childSku = null,
        ): ?OptionOwner {
            $this->resolved[] = [$productId, $storeId, $optionIds];
            $this->childSkus[] = $childSku;
            return ($this->owner)($productId, $storeId, $childSku);
        });
        $storefront = $this->createMock(StorefrontEnvironment::class);
        $storefront->method('run')->willReturnCallback(function (int $storeId, callable $work): mixed {
            $this->storefronts[] = $storeId;
            return $work();
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function ($message, array $context): void {
            $this->logged[] = [$message, $context];
        });
        $logger->method('error')->willReturnCallback(function ($message, array $context): void {
            $this->errors[] = [$message, $context];
        });
        return new CustomOptionRows(
            new PostedCustomOptions(),
            $owners,
            new CoreOptionFormatter(
                new CatalogCustomOptions(),
                $this->createMock(Simple::class),
                $this->requestValuesAsPosted($this->shaped),
                $this->photoEntries(),
            ),
            $storefront,
            $logger,
            new CatalogCustomOptions(),
            new LinkedConfigurableChild(),
            $this->postedPhoto(),
            $this->photoCopy(),
            $this->orderResource(),
        );
    }

    /**
     * A photo store that records what it stored: the facts of a photo titled after the image's name.
     *
     * @return PostedPhoto
     */
    private function postedPhoto(): PostedPhoto
    {
        $photo = $this->createMock(PostedPhoto::class);
        $photo->method('postedImage')->willReturnCallback(
            fn ($item, int $optionId): ?ImageContentInterface
                => ((new PostedCustomOptions())->read($item)[$optionId] ?? null) === 'file'
                    ? $this->images[$optionId] ?? null
                    : null,
        );
        $photo->method('nameRefusal')->willReturnCallback(
            static fn ($option, ImageContentInterface $image): ?string => match (true) {
                str_ends_with((string) $image->getName(), '.php') => PostedPhoto::PROTECTED_EXTENSION,
                str_ends_with((string) $image->getName(), '.bmp') => PostedPhoto::EXTENSION_NOT_ALLOWED,
                default => null,
            },
        );
        $photo->method('store')->willReturnCallback(function (ImageContentInterface $image): array {
            $facts = self::photoFacts((string) $image->getName());
            $this->stored[] = $facts;
            return $facts;
        });
        return $photo;
    }

    /**
     * A copy that records what it copied.
     *
     * @return PhotoCopy
     */
    private function photoCopy(): PhotoCopy
    {
        $copy = $this->createMock(PhotoCopy::class);
        $copy->method('toOrderFolder')->willReturnCallback(function (array $facts): bool {
            $this->copied[] = $facts['title'];
            return !$this->copyFails;
        });
        return $copy;
    }

    /**
     * An order table that keeps the commit callbacks.
     *
     * @return OrderResource
     */
    private function orderResource(): OrderResource
    {
        $resource = $this->createMock(OrderResource::class);
        $resource->method('addCommitCallback')->willReturnCallback(function (callable $callback) use ($resource) {
            $this->commitCallbacks[] = $callback;
            return $resource;
        });
        return $resource;
    }

    /**
     * The facts core's processor gives for a stored photo.
     *
     * @param string $title
     * @return array
     */
    private static function photoFacts(string $title): array
    {
        return [
            'type' => 'image/png', 'title' => $title, 'quote_path' => 'custom_options/quote/a/r/' . $title,
            'order_path' => 'custom_options/order/a/r/' . $title,
            'fullpath' => '/media/custom_options/quote/a/r/' . $title,
            'size' => 122, 'width' => 40, 'height' => 30, 'secret_key' => 'd83f5bc5ef5207a50ed3',
        ];
    }
}
