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
use Hyva\OrderApiCustomOptions\Model\OptionOwner;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\CatalogMocks;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Catalog\Model\Product\Type\Simple;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The adapter: core's own option code makes the options list and the sku; the package only chooses what core
 * is given and takes the two results.
 */
class CoreOptionFormatterTest extends TestCase
{
    use CatalogMocks;

    /**
     * Core is given the options in lite mode without the required check and its list and sku are taken.
     */
    #[Test]
    public function coreIsGivenTheOptionsInLiteModeWithoutTheRequiredCheckAndItsListAndSkuAreTaken(): void
    {
        $list = [self::entry(5, 'Monogram', 'LBH'), self::entry(6, 'Embossing', 'Gold foil', 'drop_down')];
        $type = $this->coreType($list, '-GOLD');
        $product = $this->product(
            40,
            'cushion',
            'simple',
            [$this->option(5, 'text'), $this->option(6, 'select', [11, 12])],
            $type,
        );

        $result = $this->formatter()->format(new OptionOwner($product, 'cushion'), ['5' => 'LBH', '6' => '12'], 2.0);

        self::assertSame($list, $result->options);
        self::assertSame('cushion-GOLD', $result->sku);
        [$step, $prepared] = $this->typeCalls[0];
        self::assertSame('prepare', $step);
        self::assertSame([5 => 'LBH', 6 => '12'], $prepared['options']);
        self::assertSame(AbstractType::PROCESS_MODE_LITE, $prepared['mode']);
        self::assertTrue($prepared['skip_required']);
        self::assertSame(2.0, $prepared['qty']);
        self::assertSame(['prepare', 'getOrderOptions', 'getOptionSku'], array_column($this->typeCalls, 0));
    }

    /**
     * The sku parts go on the base sku given not on the rows sku.
     */
    #[Test]
    public function theSkuPartsGoOnTheBaseSkuGivenNotOnTheRowsSku(): void
    {
        $type = $this->coreType([self::entry(5, 'Monogram', 'A')], '-A');
        $product = $this->product(40, 'cushion-renamed', 'simple', [$this->option(5, 'text')], $type);

        $result = $this->formatter()->format(new OptionOwner($product, 'child-sku'), ['5' => 'A'], 1.0);

        self::assertSame(['getOptionSku', 'child-sku'], $this->typeCalls[2]);
        self::assertSame('child-sku-A', $result->sku);
    }

    /**
     * Product types other than simple and virtual.
     *
     * @return array
     */
    public static function typesWithoutTheirOwnOptionCode(): array
    {
        return [
            'bundle' => ['bundle'],
            'configurable' => ['configurable'],
            'downloadable' => ['downloadable'],
            'gift card' => ['giftcard'],
        ];
    }

    /**
     * A product of another type is formatted by cores simple type never its own.
     *
     * @param string $typeId
     */
    #[Test]
    #[DataProvider('typesWithoutTheirOwnOptionCode')]
    public function aProductOfAnotherTypeIsFormattedByCoresSimpleTypeNeverItsOwn(string $typeId): void
    {
        $ownType = $this->createMock(Simple::class);
        $ownType->expects(self::never())->method('getOrderOptions');
        $ownType->expects(self::never())->method('prepareForCartAdvanced');
        $simple = $this->coreType([self::entry(5, 'Wrapping', 'Paper', 'drop_down')], '-WRAP');
        $product = $this->product(170, 'set', $typeId, [$this->option(5, 'select', [9])], $ownType);

        $result = (new CoreOptionFormatter(
            new CatalogCustomOptions(),
            $simple,
            $this->requestValuesAsPosted(),
            $this->photoEntries(),
        ))
            ->format(new OptionOwner($product, 'set'), ['5' => '9'], 1.0);

        self::assertSame('set-WRAP', $result->sku);
    }

    /**
     * A virtual product uses its own type.
     */
    #[Test]
    public function aVirtualProductUsesItsOwnType(): void
    {
        $own = $this->coreType([self::entry(5, 'Name', 'Ann')], '-N');
        $simple = $this->createMock(Simple::class);
        $simple->expects(self::never())->method('prepareForCartAdvanced');
        $product = $this->product(41, 'voucher', 'virtual', [$this->option(5, 'text')], $own);

        $result = (new CoreOptionFormatter(
            new CatalogCustomOptions(),
            $simple,
            $this->requestValuesAsPosted(),
            $this->photoEntries(),
        ))
            ->format(new OptionOwner($product, 'voucher'), ['5' => 'Ann'], 1.0);

        self::assertSame('voucher-N', $result->sku);
    }

    /**
     * An option id the product does not hold is left out and the rest formatted.
     */
    #[Test]
    public function anOptionIdTheProductDoesNotHoldIsLeftOutAndTheRestFormatted(): void
    {
        $type = $this->coreType([self::entry(5, 'Initials', 'JD')]);
        $product = $this->product(40, 'pouch', 'simple', [$this->option(5, 'text')], $type);

        $result = $this->formatter()->format(
            new OptionOwner($product, 'pouch'),
            ['5' => 'JD', '2147480001' => 'gone'],
            1.0,
        );

        self::assertNotNull($result);
        self::assertSame([5 => 'JD'], $this->typeCalls[0][1]['options']);
    }

    /**
     * A list option naming a value the catalog no longer holds is left out.
     */
    #[Test]
    public function aListOptionNamingAValueTheCatalogNoLongerHoldsIsLeftOut(): void
    {
        $type = $this->coreType([self::entry(5, 'Initials', 'JD')]);
        $product = $this->product(40, 'pouch', 'simple', [
            $this->option(5, 'text'),
            $this->option(6, 'select', [21]),
            $this->option(7, 'select', [31, 32]),
        ], $type);

        $this->formatter()->format(new OptionOwner($product, 'pouch'), ['5' => 'JD', '6' => '23', '7' => '31,33'], 1.0);

        self::assertSame([5 => 'JD'], $this->typeCalls[0][1]['options']);
    }

    /**
     * A multiple choice is given to core in the posted order.
     */
    #[Test]
    public function aMultipleChoiceIsGivenToCoreInThePostedOrder(): void
    {
        $type = $this->coreType([self::entry(7, 'Extras', 'Ribbon, Gift box', 'checkbox')], '-RIB-BOX');
        $product = $this->product(40, 'cushion', 'simple', [$this->option(7, 'select', [31, 32, 33])], $type);

        $this->formatter()->format(new OptionOwner($product, 'cushion'), ['7' => '33,31'], 1.0);

        self::assertSame([7 => '33,31'], $this->typeCalls[0][1]['options']);
    }

    /**
     * List values as posted, with the value ids core is given and the buy request keeps.
     *
     * @return array
     */
    public static function listValuesToNormalise(): array
    {
        return [
            'a value twice' => ['checkbox', '33,33', '33'],
            'a value twice among others, the posted order kept' => ['checkbox', '33,31,33', '33,31'],
            'spaces after the commas' => ['multiple', '33, 31', '33,31'],
            'spaces around a drop-down value' => ['drop_down', ' 31 ', '31'],
            'a radio value twice' => ['radio', '31,31', '31'],
        ];
    }

    /**
     * Each value id is given to core once and without spaces, and the buy request keeps the same ids.
     *
     * @param string $type
     * @param string $posted
     * @param string $given
     */
    #[Test]
    #[DataProvider('listValuesToNormalise')]
    public function eachValueIdIsGivenToCoreOnceAndWithoutSpaces(string $type, string $posted, string $given): void
    {
        $core = $this->coreType([self::entry(7, 'Extras', 'Ribbon', $type)], '-RIB');
        $option = $this->option(7, 'select', [31, 32, 33]);
        $option->setData('type', $type);
        $product = $this->product(40, 'cushion', 'simple', [$option], $core);

        $result = $this->formatter()->format(new OptionOwner($product, 'cushion'), ['7' => $posted], 1.0);

        self::assertSame([7 => $given], $this->typeCalls[0][1]['options']);
        self::assertSame([7 => $given], $result->buyRequestValues);
    }

    /**
     * A drop-down or radio option naming two values is left out, as it names no value the option holds.
     */
    #[Test]
    public function aSingleChoiceNamingTwoValuesIsLeftOut(): void
    {
        $core = $this->coreType([self::entry(5, 'Initials', 'JD')]);
        $dropDown = $this->option(6, 'select', [31, 32]);
        $dropDown->setData('type', 'drop_down');
        $radio = $this->option(7, 'select', [31, 32]);
        $radio->setData('type', 'radio');
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text'), $dropDown, $radio], $core);

        $this->formatter()->format(
            new OptionOwner($product, 'cushion'),
            ['5' => 'JD', '6' => '31,32', '7' => '32, 31'],
            1.0,
        );

        self::assertSame([5 => 'JD'], $this->typeCalls[0][1]['options']);
    }

    /**
     * A list naming no value id at all is left out.
     */
    #[Test]
    public function aListNamingAnEmptyValueIdIsLeftOut(): void
    {
        $core = $this->coreType([self::entry(5, 'Initials', 'JD')]);
        $option = $this->option(7, 'select', [31, 32]);
        $option->setData('type', 'checkbox');
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text'), $option], $core);

        $this->formatter()->format(new OptionOwner($product, 'cushion'), ['5' => 'JD', '7' => '31,,32'], 1.0);

        self::assertSame([5 => 'JD'], $this->typeCalls[0][1]['options']);
    }

    /**
     * Nothing left after the catalog check gives nothing and core is not asked.
     */
    #[Test]
    public function nothingLeftAfterTheCatalogCheckGivesNothingAndCoreIsNotAsked(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')]);
        $product = $this->product(40, 'pouch', 'simple', [$this->option(6, 'select', [21])], $type);

        self::assertNull($this->formatter()->format(
            new OptionOwner($product, 'pouch'),
            ['6' => '22', '9' => 'x'],
            1.0,
        ));
        self::assertSame([], $this->typeCalls);
    }

    /**
     * The date and time option types with a stored value.
     *
     * @return array
     */
    public static function datesAndTimes(): array
    {
        return [
            'date' => ['date', '2026-12-24 00:00:00'],
            'date and time' => ['date_time', '2026-12-24 14:30:00'],
            'time' => ['time', '2026-12-15 09:05:00'],
        ];
    }

    /**
     * A date or time is given to core as posted like any other option.
     *
     * @param string $type
     * @param string $value
     */
    #[Test]
    #[DataProvider('datesAndTimes')]
    public function aDateOrTimeIsGivenToCoreAsPostedLikeAnyOtherOption(string $type, string $value): void
    {
        $core = $this->coreType([self::entry(8, 'When', 'Dec 24, 2026', $type)]);
        $product = $this->product(42, 'voucher', 'simple', [$this->option(8, 'date')], $core);

        $result = $this->formatter()->format(new OptionOwner($product, 'voucher'), ['8' => $value], 1.0);

        self::assertNotNull($result);
        self::assertSame([8 => $value], $this->typeCalls[0][1]['options']);
    }

    /**
     * A date PHP would correct into another day is refused, so the row is left as posted, and core is not asked.
     */
    #[Test]
    public function aDatePhpWouldCorrectIsRefusedAndCoreIsNotAsked(): void
    {
        $core = $this->coreType([self::entry(8, 'When', 'Mar 3, 2026', 'date'), self::entry(5, 'Name', 'Ann')]);
        $product = $this->product(42, 'voucher', 'simple', [$this->option(5, 'text'), $this->option(8, 'date')], $core);

        try {
            $this->formatter()->format(
                new OptionOwner($product, 'voucher'),
                ['5' => 'Ann', '8' => '2026-02-31 00:00:00'],
                1.0,
            );
            self::fail('a date that names no day is refused');
        } catch (LocalizedException $refusal) {
            self::assertStringContainsString('2026-02-31 00:00:00', $refusal->getMessage());
        }
        self::assertSame([], $this->typeCalls);
    }

    /**
     * An empty date is left out, as core leaves out an empty value.
     */
    #[Test]
    public function anEmptyDateIsLeftOut(): void
    {
        $core = $this->coreType([self::entry(5, 'Name', 'Ann')]);
        $product = $this->product(42, 'voucher', 'simple', [$this->option(5, 'text'), $this->option(8, 'date')], $core);

        self::assertNotNull($this->formatter()->format(new OptionOwner($product, 'voucher'), ['5' => 'Ann', '8' => ''], 1.0));
        self::assertSame([5 => 'Ann'], $this->typeCalls[0][1]['options']);
    }

    /**
     * A row with a file option is left as posted and core is not asked.
     */
    #[Test]
    public function aRowWithAFileOptionIsLeftAsPostedAndCoreIsNotAsked(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')]);
        $product = $this->product(43, 'print', 'simple', [$this->option(5, 'text'), $this->option(9, 'file')], $type);

        self::assertNull($this->formatter()->format(
            new OptionOwner($product, 'print'),
            ['5' => 'A', '9' => 'art.png'],
            1.0,
        ));
        self::assertSame([], $this->typeCalls);
    }

    /**
     * A stored photo goes to core as its facts, and its entry is the photo entry's.
     */
    #[Test]
    public function aStoredPhotoGoesToCoreAsItsFactsAndGetsThePhotoEntry(): void
    {
        $facts = ['type' => 'image/png', 'title' => 'art.png', 'secret_key' => 'd83f5bc5ef5207a50ed3'];
        $type = $this->coreType(
            [self::entry(5, 'Title', 'A'), self::entry(9, 'Artwork', 'core\'s link', 'file')],
            '-ART',
        );
        $product = $this->product(43, 'print', 'simple', [$this->option(5, 'text'), $this->option(9, 'file')], $type);

        $result = $this->formatter()->format(new OptionOwner($product, 'print'), ['5' => 'A', '9' => $facts], 1.0);

        self::assertSame([5 => 'A', 9 => $facts], $this->typeCalls[0][1]['options']);
        self::assertSame('photo art.png', $result->options[1]['value']);
        self::assertSame('Artwork', $result->options[1]['label']);
        self::assertSame('print-ART', $result->sku);
        self::assertSame([], $result->buyRequestValues);
    }

    /**
     * A photo core's file type did not take leaves the row as posted.
     */
    #[Test]
    public function aPhotoCoreDidNotTakeLeavesTheRowAsPosted(): void
    {
        $facts = ['type' => 'image/png', 'title' => 'huge.png', 'secret_key' => 'd83f5bc5ef5207a50ed3'];
        $type = $this->coreType([self::entry(5, 'Title', 'A')]);
        $product = $this->product(43, 'print', 'simple', [$this->option(5, 'text'), $this->option(9, 'file')], $type);

        self::assertNull($this->formatter()->format(
            new OptionOwner($product, 'print'),
            ['5' => 'A', '9' => $facts],
            1.0,
        ));
    }

    /**
     * A file option the row does not name is no reason to leave the row.
     */
    #[Test]
    public function aFileOptionTheRowDoesNotNameIsNoReasonToLeaveTheRow(): void
    {
        $type = $this->coreType([self::entry(5, 'Title', 'A')]);
        $product = $this->product(43, 'print', 'simple', [$this->option(5, 'text'), $this->option(9, 'file')], $type);

        self::assertNotNull($this->formatter()->format(new OptionOwner($product, 'print'), ['5' => 'A'], 1.0));
    }

    /**
     * A refusal by cores preparation gives nothing.
     */
    #[Test]
    public function aRefusalByCoresPreparationGivesNothing(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')], '', 'The product has required options.');
        $product = $this->product(40, 'pouch', 'simple', [$this->option(5, 'text')], $type);

        self::assertNull($this->formatter()->format(new OptionOwner($product, 'pouch'), ['5' => 'A'], 1.0));
    }

    /**
     * An empty list from core gives nothing.
     */
    #[Test]
    public function anEmptyListFromCoreGivesNothing(): void
    {
        $type = $this->coreType([]);
        $product = $this->product(40, 'pouch', 'simple', [$this->option(5, 'text')], $type);

        self::assertNull($this->formatter()->format(new OptionOwner($product, 'pouch'), ['5' => ''], 1.0));
    }

    /**
     * An error core reports while making the sku gives nothing.
     */
    #[Test]
    public function anErrorCoreReportsWhileMakingTheSkuGivesNothing(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')], '-X');
        $product = $this->product(40, 'pouch', 'simple', [$this->option(5, 'text')], $type);
        $product->setHasError(true);

        self::assertNull($this->formatter()->format(new OptionOwner($product, 'pouch'), ['5' => 'A'], 1.0));
    }

    /**
     * What core throws reaches the caller.
     */
    #[Test]
    public function whatCoreThrowsReachesTheCaller(): void
    {
        $type = $this->createMock(Simple::class);
        $type->method('prepareForCartAdvanced')->willReturnCallback(static fn ($request, $product) => [$product]);
        $type->method('getOrderOptions')->willThrowException(
            new \Exception('Failed to parse time string (not a date)'),
        );
        $product = $this->product(42, 'voucher', 'simple', [$this->option(8, 'date')], $type);

        $this->expectExceptionMessage('not a date');
        $this->formatter()->format(new OptionOwner($product, 'voucher'), ['8' => '2026-12-24 00:00:00'], 1.0);
    }

    /**
     * A sku over two hundred fifty five characters is stored as the checkout stores it.
     */
    #[Test]
    public function aSkuOverTwoHundredFiftyFiveCharactersIsStoredAsTheCheckoutStoresIt(): void
    {
        $parts = '';
        foreach (['1', '2', '3', '4'] as $digit) {
            $parts .= '-' . str_repeat($digit, 63) . 'X';
        }
        $type = $this->coreType([self::entry(5, 'Parts', 'all', 'checkbox')], $parts);
        $product = $this->product(
            44,
            'proof-cf-long-20261215184056',
            'simple',
            [$this->option(5, 'select', [1, 2, 3, 4])],
            $type,
        );

        $result = $this->formatter()->format(
            new OptionOwner($product, 'proof-cf-long-20261215184056'),
            ['5' => '1,2,3,4'],
            1.0,
        );

        self::assertSame(255, mb_strlen($result->sku));
        self::assertSame(mb_substr('proof-cf-long-20261215184056' . $parts, 0, 255), $result->sku);
    }

    /**
     * A sku is cut by characters not bytes.
     */
    #[Test]
    public function aSkuIsCutByCharactersNotBytes(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')], '-' . str_repeat('é', 300));
        $product = $this->product(44, 'café', 'simple', [$this->option(5, 'text')], $type);

        $sku = $this->formatter()->format(new OptionOwner($product, 'café'), ['5' => 'A'], 1.0)->sku;

        self::assertSame(255, mb_strlen($sku));
        self::assertTrue(mb_check_encoding($sku, 'UTF-8'));
    }

    /**
     * A value that is no text gives nothing.
     */
    #[Test]
    public function aValueThatIsNoTextGivesNothing(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')]);
        $product = $this->product(40, 'pouch', 'simple', [$this->option(5, 'text')], $type);

        self::assertNull($this->formatter()->format(new OptionOwner($product, 'pouch'), ['5' => ['day' => 1]], 1.0));
        self::assertSame([], $this->typeCalls);
    }

    /**
     * Without a base sku nothing is given.
     */
    #[Test]
    public function withoutABaseSkuNothingIsGiven(): void
    {
        $type = $this->coreType([self::entry(5, 'x', 'y')]);
        $product = $this->product(40, '', 'simple', [$this->option(5, 'text')], $type);

        self::assertNull($this->formatter()->format(new OptionOwner($product, ''), ['5' => 'A'], 1.0));
    }

    /**
     * The same input gives the same answer every time.
     */
    #[Test]
    public function theSameInputGivesTheSameAnswerEveryTime(): void
    {
        $type = $this->coreType([self::entry(5, 'Monogram', 'A')], '-A');
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text')], $type);
        $owner = new OptionOwner($product, 'cushion');

        $first = $this->formatter()->format($owner, ['5' => 'A'], 1.0);
        $second = $this->formatter()->format($owner, ['5' => 'A'], 1.0);

        self::assertEquals($first, $second);
        self::assertSame('cushion-A', $second->sku);
    }

    /**
     * Text as posted, with what core's text option makes of it at checkout.
     *
     * @return array
     */
    public static function textsCoreTrims(): array
    {
        return [
            'spaces around' => ['  LBH  ', 'LBH'],
            'windows newlines' => ["  First\r\nSecond  ", "First\nSecond"],
            'old mac newlines' => ["First\rSecond", "First\nSecond"],
            'multibyte' => ['ÄÖÜ', 'ÄÖÜ'],
        ];
    }

    /**
     * A text is given to core as core's text option prepares it at checkout, and the buy request keeps it as posted.
     *
     * @param string $posted
     * @param string $prepared
     */
    #[Test]
    #[DataProvider('textsCoreTrims')]
    public function aTextIsGivenToCoreAsCoresTextOptionPreparesIt(string $posted, string $prepared): void
    {
        $type = $this->coreType([self::entry(5, 'Monogram', $prepared)]);
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text', [], 13)], $type);

        $result = $this->formatter()->format(new OptionOwner($product, 'cushion'), ['5' => $posted], 1.0);

        self::assertSame([5 => $prepared], $this->typeCalls[0][1]['options']);
        self::assertArrayNotHasKey(5, $result->buyRequestValues, 'the buy request keeps the text as posted');
    }

    /**
     * A text of spaces alone is left out, as core leaves it out at checkout, also when the option is required.
     */
    #[Test]
    public function aTextOfSpacesAloneIsLeftOut(): void
    {
        $type = $this->coreType([self::entry(6, 'Dedication', 'For Ann')]);
        $product = $this->product(40, 'cushion', 'simple', [
            $this->option(5, 'text', [], 0, true),
            $this->option(6, 'text'),
        ], $type);

        $result = $this->formatter()->format(
            new OptionOwner($product, 'cushion'),
            ['5' => '   ', '6' => 'For Ann'],
            1.0,
        );

        self::assertNotNull($result);
        self::assertSame([6 => 'For Ann'], $this->typeCalls[0][1]['options']);
    }

    /**
     * A text over the option's limit is refused as the checkout refuses it, and core is not asked.
     */
    #[Test]
    public function aTextOverTheOptionsLimitIsRefusedAsTheCheckoutRefusesIt(): void
    {
        $type = $this->coreType([self::entry(5, 'Monogram', 'ABCDE')]);
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text', [], 3)], $type);

        try {
            $this->formatter()->format(new OptionOwner($product, 'cushion'), ['5' => 'ABCDE'], 1.0);
            self::fail('an over-long text is refused');
        } catch (LocalizedException $refusal) {
            self::assertSame('The text is too long. Shorten the text and try again.', $refusal->getMessage());
        }
        self::assertSame([], $this->typeCalls);
    }

    /**
     * The limit counts characters, after the spaces around are taken off.
     */
    #[Test]
    public function theLimitCountsCharactersAfterTheSpacesAroundAreTakenOff(): void
    {
        $type = $this->coreType([self::entry(5, 'Monogram', 'ÄÖÜ')]);
        $product = $this->product(40, 'cushion', 'simple', [$this->option(5, 'text', [], 3)], $type);

        self::assertNotNull($this->formatter()->format(new OptionOwner($product, 'cushion'), ['5' => ' ÄÖÜ '], 1.0));
        self::assertSame([5 => 'ÄÖÜ'], $this->typeCalls[0][1]['options']);
    }

    /**
     * The adapter with a Simple type that is never asked.
     */
    private function formatter(): CoreOptionFormatter
    {
        return new CoreOptionFormatter(
            new CatalogCustomOptions(),
            $this->createMock(Simple::class),
            $this->requestValuesAsPosted(),
            $this->photoEntries(),
        );
    }
}
