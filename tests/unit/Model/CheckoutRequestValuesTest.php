<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\CheckoutRequestValues;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Type\Date;
use Magento\Catalog\Model\Product\Option\Type\DefaultType;
use Magento\Catalog\Model\Product\Option\Type\Select;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The buy request keeps a value in the shape the checkout keeps it: a list of value ids for a Checkbox or
 * Multiple Select, the storefront's drop-down fields and date_internal for a date or time.
 */
class CheckoutRequestValuesTest extends TestCase
{
    /**
     * Shapes of list options, through core's own Select type.
     *
     * @return array
     */
    public static function listOptions(): array
    {
        return [
            'checkbox' => ['checkbox', '33,31', ['33', '31']],
            'multiple select' => ['multiple', '7', ['7']],
            'drop-down' => ['drop_down', '12', '12'],
            'radio buttons' => ['radio', '12', '12'],
        ];
    }

    /**
     * A list option is shaped by core's Select type.
     *
     * @param string $type
     * @param string $value
     * @param string|array $expected
     */
    #[Test]
    #[DataProvider('listOptions')]
    public function aListOptionIsShapedByCoresSelectType(string $type, string $value, string|array $expected): void
    {
        $select = $this->getMockBuilder(Select::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        // What core's constructor sets when di.xml gives no list.
        (new \ReflectionProperty(Select::class, 'singleSelectionTypes'))
            ->setValue($select, ['drop_down' => 'drop_down', 'radio' => 'radio']);

        self::assertSame($expected, $this->shape($type, 'select', $select, $value));
    }

    /**
     * Shapes of dates and times in a store view that enters them in drop-downs.
     *
     * @return array
     */
    public static function datesAndTimes(): array
    {
        return [
            'date' => ['date', '2026-12-24 00:00:00', '12h', 'm,d,y',
                ['month' => '12', 'day' => '24', 'year' => '2026', 'date_internal' => '2026-12-24 00:00:00']],
            'date and time, 12-hour store' => ['date_time', '2026-12-24 14:30:00', '12h', 'm,d,y',
                ['month' => '12', 'day' => '24', 'year' => '2026', 'hour' => '2', 'minute' => '30',
                    'day_part' => 'pm', 'date_internal' => '2026-12-24 14:30:00']],
            'date and time, 24-hour store' => ['date_time', '2026-12-24 14:30:00', '24h', 'm,d,y',
                ['month' => '12', 'day' => '24', 'year' => '2026', 'hour' => '14', 'minute' => '30',
                    'date_internal' => '2026-12-24 14:30:00']],
            'time, morning, 12-hour store' => ['time', '2026-12-15 09:05:00', '12h', 'm,d,y',
                ['hour' => '9', 'minute' => '5', 'day_part' => 'am', 'date_internal' => '2026-12-15 09:05:00']],
            'time, midnight, 12-hour store' => ['time', '2026-12-15 00:00:00', '12h', 'm,d,y',
                ['hour' => '12', 'minute' => '0', 'day_part' => 'am', 'date_internal' => '2026-12-15 00:00:00']],
            'time, midnight, 24-hour store' => ['time', '2026-12-15 00:00:00', '24h', 'm,d,y',
                ['hour' => '0', 'minute' => '0', 'date_internal' => '2026-12-15 00:00:00']],
            'date, day first' => ['date', '2026-03-04 00:00:00', '12h', 'd,m,y',
                ['day' => '4', 'month' => '3', 'year' => '2026', 'date_internal' => '2026-03-04 00:00:00']],
        ];
    }

    /**
     * A date or time gets the storefront's drop-down fields and date_internal.
     *
     * @param string $type
     * @param string $value
     * @param string $timeFormat
     * @param string $fieldsOrder
     * @param array $expected
     */
    #[Test]
    #[DataProvider('datesAndTimes')]
    public function aDateOrTimeGetsTheStorefrontsDropDownFields(
        string $type,
        string $value,
        string $timeFormat,
        string $fieldsOrder,
        array $expected,
    ): void {
        $date = $this->date(['use_calendar' => '0', 'time_format' => $timeFormat, 'date_fields_order' => $fieldsOrder]);

        self::assertSame($expected, $this->shape($type, 'date', $date, $value));
    }

    /**
     * A store view that enters dates in a calendar keeps the posted value.
     */
    #[Test]
    public function aStoreViewWithACalendarKeepsThePostedValue(): void
    {
        $date = $this->date(['use_calendar' => '1', 'time_format' => '12h', 'date_fields_order' => 'm,d,y']);

        self::assertSame('2026-12-24 00:00:00', $this->shape('date', 'date', $date, '2026-12-24 00:00:00'));
    }

    /**
     * A value that is no stored date keeps its posted form.
     */
    #[Test]
    public function aValueThatIsNoStoredDateKeepsItsPostedForm(): void
    {
        $date = $this->date(['use_calendar' => '0', 'time_format' => '12h', 'date_fields_order' => 'm,d,y']);

        self::assertSame('Dec 24, 2026', $this->shape('date', 'date', $date, 'Dec 24, 2026'));
    }

    /**
     * A text keeps its posted form, and core's type is not asked.
     */
    #[Test]
    public function aTextKeepsItsPostedForm(): void
    {
        $option = $this->getMockBuilder(Option::class)->disableOriginalConstructor()
            ->onlyMethods(['getGroupByType', 'groupFactory'])->getMock();
        $option->method('getGroupByType')->willReturn('text');
        $option->expects(self::never())->method('groupFactory');

        self::assertSame('a, b', (new CheckoutRequestValues())->forBuyRequest($option, $this->product(), 'a, b'));
    }

    /**
     * Core's date type answering the store view's settings.
     *
     * @param array $config
     * @return Date
     */
    private function date(array $config): Date
    {
        $date = $this->getMockBuilder(Date::class)->disableOriginalConstructor()
            ->onlyMethods(['getConfigData'])->getMock();
        $date->method('getConfigData')->willReturnCallback(static fn (string $key) => $config[$key] ?? null);
        return $date;
    }

    /**
     * Shapes a value of an option of the type through the given core type.
     *
     * @param string $type
     * @param string $group
     * @param DefaultType $coreType
     * @param string $value
     * @return string|array
     */
    private function shape(string $type, string $group, DefaultType $coreType, string $value): string|array
    {
        $option = $this->getMockBuilder(Option::class)->disableOriginalConstructor()
            ->onlyMethods(['getGroupByType', 'groupFactory'])->getMock();
        $option->setData('type', $type);
        $option->method('getGroupByType')->willReturn($group);
        $option->method('groupFactory')->with($type)->willReturn($coreType);

        return (new CheckoutRequestValues())->forBuyRequest($option, $this->product(), $value);
    }

    /**
     * A product.
     *
     * @return Product
     */
    private function product(): Product
    {
        return $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    }
}
