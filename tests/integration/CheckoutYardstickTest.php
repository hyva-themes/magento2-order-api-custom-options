<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The yardstick: for the same product and choices, the row an order API client's sale leaves equals the row of
 * Magento's checkout, column by column and in the decoded product options. The cases of the spike of
 * 15 December 2026, run against the plugin.
 */
class CheckoutYardstickTest extends CustomOptionsStoreCase
{
    /**
     * Makes the cushion of the spike.
     *
     * Every option type, a reversed multiple choice, empty and hyphenated value skus, a percent price, HTML and an
     * ampersand in a text, a line break, a date, a date and time, and a time.
     *
     * @return array
     */
    private function cushion(): array
    {
        $product = $this->simpleWithOptions('Formatter cushion', [
            ['title' => 'Monogram', 'type' => 'field', 'price' => 12.00, 'max' => 3],
            ['title' => 'Dedication', 'type' => 'field', 'price' => 0.00],
            ['title' => 'Note', 'type' => 'area', 'price' => 0.00],
            ['title' => 'Embossing', 'type' => 'drop_down', 'values' => [
                ['title' => 'Blind', 'price' => 0.00, 'sku' => 'BLIND'],
                ['title' => 'Gold foil', 'price' => 8.00, 'sku' => 'GOLD-24K'],
            ]],
            ['title' => 'Piping', 'type' => 'radio', 'values' => [
                ['title' => 'Red, dark', 'price' => 2.00, 'sku' => 'RED'],
                ['title' => 'None', 'price' => 0.00, 'sku' => ''],
            ]],
            ['title' => 'Extras', 'type' => 'checkbox', 'values' => [
                ['title' => 'Gift box', 'price' => 5.00, 'sku' => 'BOX'],
                ['title' => 'Card', 'price' => 1.00, 'sku' => ''],
                ['title' => 'Ribbon', 'price' => 1.00, 'sku' => 'RIB'],
            ]],
            ['title' => 'Tassels', 'type' => 'multiple', 'values' => [
                ['title' => 'Short', 'price' => 0.00, 'sku' => 'TS'],
                ['title' => 'Long', 'price' => 0.00, 'sku' => 'TL'],
            ]],
            ['title' => 'Care plan', 'type' => 'drop_down', 'values' => [
                ['title' => 'Two years', 'price' => 10.0, 'price_type' => 'percent', 'sku' => 'CARE2'],
            ]],
            ['title' => 'Delivery day', 'type' => 'date', 'price' => 0.00, 'sku' => 'DAY'],
            ['title' => 'Pick-up slot', 'type' => 'date_time', 'price' => 0.00],
            ['title' => 'Call at', 'type' => 'time', 'price' => 0.00],
        ]);
        return ['product' => $product, 'options' => $this->readOptions($product['sku'])];
    }

    /**
     * The cushion's storefront buy request.
     *
     * @param array $o
     * @param bool $other
     * @return array
     */
    private function cushionRequest(array $o, bool $other = false): array
    {
        if ($other) {
            return ['qty' => 1, 'options' => [
                $o['Monogram']['id'] => 'ZZ',
                $o['Embossing']['id'] => (string) $o['Embossing']['values']['Blind'],
                $o['Piping']['id'] => (string) $o['Piping']['values']['None'],
                $o['Extras']['id'] => [(string) $o['Extras']['values']['Gift box']],
            ]];
        }
        return ['qty' => 1, 'options' => [
            $o['Monogram']['id'] => 'LBH',
            $o['Dedication']['id'] => '<b>Tom & Jerry</b>',
            $o['Note']['id'] => "Line one\nLine two",
            $o['Embossing']['id'] => (string) $o['Embossing']['values']['Gold foil'],
            $o['Piping']['id'] => (string) $o['Piping']['values']['Red, dark'],
            $o['Extras']['id'] => [
                (string) $o['Extras']['values']['Ribbon'],
                (string) $o['Extras']['values']['Card'],
                (string) $o['Extras']['values']['Gift box'],
            ],
            $o['Tassels']['id'] => [
                (string) $o['Tassels']['values']['Long'],
                (string) $o['Tassels']['values']['Short'],
            ],
            $o['Care plan']['id'] => (string) $o['Care plan']['values']['Two years'],
            $o['Delivery day']['id'] => ['month' => '12', 'day' => '24', 'year' => '2026'],
            $o['Pick-up slot']['id'] => [
                'month' => '12',
                'day' => '24',
                'year' => '2026',
                'hour' => '2',
                'minute' => '30',
                'day_part' => 'pm',
            ],
            $o['Call at']['id'] => ['hour' => '9', 'minute' => '5', 'day_part' => 'am'],
        ]];
    }

    /**
     * A posted row equals the checkouts row.
     */
    public function testAPostedRowEqualsTheCheckoutsRow(): void
    {
        $this->setConfig('catalog/custom_options/time_format', '12h');
        ['product' => $product, 'options' => $o] = $this->cushion();
        $checkoutRow = $this->topRows($this->checkout([[$product['id'], $this->cushionRequest($o)]]))[0];
        self::assertCount(11, $this->options($checkoutRow)['options'] ?? [], 'the checkout stores every option');

        $postedRow = $this->topRows($this->post([$this->itemLike($checkoutRow)]))[0];

        $this->expectSameRow('every option type', $checkoutRow, $postedRow);
        $this->expect('the sku', (string) $checkoutRow['sku'], (string) $postedRow['sku']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * Two rows of one product each equal their checkout row and share nothing.
     */
    public function testTwoRowsOfOneProductEachEqualTheirCheckoutRowAndShareNothing(): void
    {
        ['product' => $product, 'options' => $o] = $this->cushion();
        $checkoutRows = $this->topRows($this->checkout([
            [$product['id'], $this->cushionRequest($o)],
            [$product['id'], $this->cushionRequest($o, true)],
        ]));
        self::assertCount(2, $checkoutRows, 'the checkout keeps two rows');

        $postedRows = $this->topRows($this->post([
            $this->itemLike($checkoutRows[0]),
            $this->itemLike($checkoutRows[1]),
        ]));

        $this->expectSameRow('first row', $checkoutRows[0], $postedRows[0]);
        $this->expectSameRow('second row', $checkoutRows[1], $postedRows[1]);
        $this->expect('first sku', (string) $checkoutRows[0]['sku'], (string) $postedRows[0]['sku']);
        $this->expect('second sku', (string) $checkoutRows[1]['sku'], (string) $postedRows[1]['sku']);
        $cached = self::$objectManager->get(ProductRepositoryInterface::class)->getById(
            $product['id'],
            false,
            $this->storeId(),
        );
        $this->expect(
            'the repository\'s product carries no chosen options',
            null,
            $cached->getCustomOption('option_ids'),
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * Both time formats with how the storefront posts 14:30.
     *
     * @return array
     */
    public static function timeFormats(): array
    {
        return [
            '12-hour store' => ['12h', ['hour' => '2', 'minute' => '30', 'day_part' => 'pm']],
            '24-hour store' => ['24h', ['hour' => '14', 'minute' => '30']],
        ];
    }

    /**
     * A date and time equals the checkouts in a store of either time format.
     *
     * @param string $format
     * @param array $time how the storefront form posts 14:30 in this store
     */
    #[DataProvider('timeFormats')]
    public function testADateAndTimeEqualsTheCheckoutsInAStoreOfEitherTimeFormat(string $format, array $time): void
    {
        $this->setConfig('catalog/custom_options/time_format', $format);
        $product = $this->simpleWithOptions('Formatter slot ' . $format, [
            ['title' => 'Pick-up slot', 'type' => 'date_time', 'price' => 0.00],
            ['title' => 'Call at', 'type' => 'time', 'price' => 0.00],
        ]);
        $o = $this->readOptions($product['sku']);
        $checkoutRow = $this->topRows($this->checkout([[$product['id'], ['qty' => 1, 'options' => [
            $o['Pick-up slot']['id'] => ['month' => '12', 'day' => '24', 'year' => '2026'] + $time,
            $o['Call at']['id'] => $time,
        ]]]]))[0];

        $postedRow = $this->topRows($this->post([$this->itemLike($checkoutRow)]))[0];

        $this->expectSameRow('date and time, ' . $format, $checkoutRow, $postedRow);
        $entries = array_column($this->options($postedRow)['options'] ?? [], null, 'label');
        $this->expect(
            'the stored date and time',
            '2026-12-24 14:30:00',
            $entries['Pick-up slot']['option_value'] ?? null,
        );
        $this->expect('the stored time', '14:30:00', substr((string) ($entries['Call at']['option_value'] ?? ''), -8));
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A time equals the checkout's in a store that enters dates in a calendar, in either time format.
     *
     * The calendar replaces only the date drop-downs; the storefront posts a time in its drop-downs either way.
     *
     * @param string $format
     * @param array $time how the storefront form posts 14:30 in this store
     */
    #[DataProvider('timeFormats')]
    public function testATimeEqualsTheCheckoutsInAStoreWithACalendar(string $format, array $time): void
    {
        $this->setConfig('catalog/custom_options/use_calendar', '1');
        $this->setConfig('catalog/custom_options/time_format', $format);
        $product = $this->simpleWithOptions('Formatter calendar time ' . $format, [
            ['title' => 'Call at', 'type' => 'time', 'price' => 0.00],
        ]);
        $o = $this->readOptions($product['sku']);
        $checkoutRow = $this->topRows($this->checkout([[$product['id'], ['qty' => 1, 'options' => [
            $o['Call at']['id'] => $time,
        ]]]]))[0];

        $postedRow = $this->topRows($this->post([$this->itemLike($checkoutRow)]))[0];

        $this->expectSameRow('time with a calendar, ' . $format, $checkoutRow, $postedRow);
        $request = $this->options($postedRow)['info_buyRequest']['options'][$o['Call at']['id']] ?? null;
        $this->expect('the buy request keeps the time\'s fields', true, is_array($request) && isset($request['hour']));
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A store views titles and locale equal the checkouts.
     */
    public function testAStoreViewsTitlesAndLocaleEqualTheCheckouts(): void
    {
        $storeId = $this->storeId();
        $this->setStoreConfig('general/locale/code', 'nl_NL', $storeId);
        $product = $this->simpleWithOptions('Formatter translated', [
            ['title' => 'Monogram', 'type' => 'field', 'price' => 0.00],
            [
                'title' => 'Embossing',
                'type' => 'drop_down',
                'values' => [['title' => 'Gold foil', 'price' => 0.00, 'sku' => 'G']],
            ],
            ['title' => 'Delivery day', 'type' => 'date', 'price' => 0.00],
            ['title' => 'Pick-up slot', 'type' => 'date_time', 'price' => 0.00],
        ], 'simple', 30.0);
        $o = $this->readOptions($product['sku']);
        $this->titleInStore($storeId, $o['Monogram']['id'], 'Monogram (NL)');
        $this->titleInStore(
            $storeId,
            $o['Embossing']['id'],
            'Opdruk',
            [$o['Embossing']['values']['Gold foil'] => 'Goudfolie'],
        );
        $checkoutRow = $this->topRows($this->checkout([[$product['id'], ['qty' => 1, 'options' => [
            $o['Monogram']['id'] => 'AB',
            $o['Embossing']['id'] => (string) $o['Embossing']['values']['Gold foil'],
            $o['Delivery day']['id'] => ['month' => '12', 'day' => '24', 'year' => '2026'],
            $o['Pick-up slot']['id'] => [
                'month' => '12',
                'day' => '24',
                'year' => '2026',
                'hour' => '2',
                'minute' => '30',
                'day_part' => 'pm',
            ],
        ]]]], $storeId))[0];

        $postedRow = $this->topRows($this->post([$this->itemLike($checkoutRow)], $storeId))[0];

        $this->expectSameRow('store view titles and locale', $checkoutRow, $postedRow);
        $labels = array_column($this->options($postedRow)['options'] ?? [], 'value', 'label');
        $this->expect('the store view\'s titles', ['Monogram (NL)', 'Opdruk'], array_slice(array_keys($labels), 0, 2));
        $this->expect('the store view\'s value title', 'Goudfolie', $labels['Opdruk'] ?? null);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A configurable sold as its child gets the checkouts parent row options and sku.
     */
    public function testAConfigurableSoldAsItsChildGetsTheCheckoutsParentRowOptionsAndSku(): void
    {
        $child = $this->simpleWithOptions('Formatter configurable child', [], 'simple', 40.0);
        $configurable = $this->configurableWithOptions('Formatter configurable', $child, [
            ['title' => 'Monogram', 'type' => 'field', 'price' => 5.00, 'max' => 3],
            [
                'title' => 'Embossing',
                'type' => 'drop_down',
                'values' => [['title' => 'Gold foil', 'price' => 8.00, 'sku' => 'GOLD']],
            ],
        ]);
        if ($configurable === null) {
            self::markTestSkipped('the store has no global select attribute with values in the default attribute set');
        }
        $o = $this->readOptions($configurable['sku']);
        $parentRow = $this->topRows($this->checkout([[$configurable['id'], ['qty' => 1,
            'super_attribute' => [$configurable['attribute_id'] => $configurable['value_index']],
            'options' => [
                $o['Monogram']['id'] => 'CFG',
                $o['Embossing']['id'] => (string) $o['Embossing']['values']['Gold foil'],
            ],
        ]]]))[0];

        $postedRow = $this->topRows($this->post([$this->itemLike($parentRow, [
            'product_id' => $child['id'],
            'product_type' => 'simple',
            'sku' => $child['sku'],
            'name' => $child['name'],
        ])]))[0];

        $this->expect(
            'the options list',
            $this->options($parentRow)['options'] ?? null,
            $this->options($postedRow)['options'] ?? null,
        );
        $this->expect('the sku', (string) $parentRow['sku'], (string) $postedRow['sku']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A configurable with options posted as two rows equals the checkouts rows.
     *
     * Needs hyva-themes/magento2-order-api-configurables enabled, which links the child under the configurable row
     * before this module completes the row. The options list sits on the configurable row, the child carries none,
     * and the configurable row's sku is the child's with the options' parts.
     */
    public function testAConfigurableWithOptionsPostedAsTwoRowsEqualsTheCheckoutsRows(): void
    {
        if (!$this->moduleEnabled('Hyva_OrderApiConfigurables')) {
            self::markTestSkipped('hyva-themes/magento2-order-api-configurables is not enabled');
        }
        $child = $this->simpleWithOptions('Formatter linked child', [], 'simple', 40.0);
        $configurable = $this->configurableWithOptions('Formatter linked configurable', $child, [
            ['title' => 'Monogram', 'type' => 'field', 'price' => 5.00, 'max' => 3, 'sku' => 'MONO'],
            [
                'title' => 'Embossing',
                'type' => 'drop_down',
                'values' => [['title' => 'Gold foil', 'price' => 8.00, 'sku' => 'GOLD']],
            ],
        ]);
        if ($configurable === null) {
            self::markTestSkipped('the store has no global select attribute with values in the default attribute set');
        }
        $o = $this->readOptions($configurable['sku']);
        // The chosen value as a product page's form posts it, a string; core stores what the request holds.
        $checkoutId = $this->checkout([[$configurable['id'], ['qty' => 1,
            'super_attribute' => [(string) $configurable['attribute_id'] => (string) $configurable['value_index']],
            'options' => [
                $o['Monogram']['id'] => 'CFG',
                $o['Embossing']['id'] => (string) $o['Embossing']['values']['Gold foil'],
            ],
        ]]]);
        [$parentRow, $childRow] = $this->allRows($checkoutId);
        self::assertSame($child['sku'] . '-MONO-GOLD', (string) $parentRow['sku'], 'the checkout\'s base is the child');

        $parentItem = $this->itemLike($parentRow, ['sku' => $child['sku']]);
        $parentItem['product_option']['extension_attributes']['configurable_item_options'] = [[
            'option_id' => (string) $configurable['attribute_id'],
            'option_value' => $configurable['value_index'],
        ]];
        $childItem = $this->itemLike($childRow, [
            'parent_item' => [
                'sku' => $child['sku'],
                'product_id' => $configurable['id'],
                'product_type' => 'configurable',
            ],
            'extension_attributes' => ['configurable_link' => true],
        ]);
        $postedRows = $this->allRows($this->post([$parentItem, $childItem]));

        self::assertCount(2, $postedRows);
        $this->expect('the sku', (string) $parentRow['sku'], (string) $postedRows[0]['sku']);
        $this->expectSameRow('a configurable posted as two rows', $parentRow, $postedRows[0], [
            'parent_item_id' => 'another row',
        ]);
        $this->expectSameRow('its child', $childRow, $postedRows[1], ['parent_item_id' => 'another row']);
        $this->expect('the child is linked', (int) $postedRows[0]['item_id'], (int) $postedRows[1]['parent_item_id']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A fixed sku bundle row equals the checkouts in options and sku.
     */
    public function testAFixedSkuBundleRowEqualsTheCheckoutsInOptionsAndSku(): void
    {
        $this->expectBundleRow(false);
    }

    /**
     * A dynamic sku bundle row has the checkouts options and its sku up to the selection skus.
     */
    public function testADynamicSkuBundleRowHasTheCheckoutsOptionsAndItsSkuUpToTheSelectionSkus(): void
    {
        $this->expectBundleRow(true);
    }

    /**
     * A sku over two hundred fifty five characters is stored as the checkout stores it.
     */
    public function testASkuOverTwoHundredFiftyFiveCharactersIsStoredAsTheCheckoutStoresIt(): void
    {
        $product = $this->simpleWithOptions('Formatter long sku', [
            ['title' => 'Parts', 'type' => 'checkbox', 'values' => array_map(
                static fn (int $n): array => [
                    'title' => 'Part ' . $n,
                    'price' => 0.00,
                    'sku' => str_repeat((string) $n, 63) . 'X',
                ],
                [1, 2, 3, 4],
            )],
        ], 'simple', 10.0);
        $o = $this->readOptions($product['sku']);
        $checkoutRow = $this->topRows($this->checkout([[$product['id'], ['qty' => 1, 'options' => [
            $o['Parts']['id'] => array_map('strval', array_values($o['Parts']['values'])),
        ]]]]))[0];

        $postedRow = $this->topRows($this->post([$this->itemLike($checkoutRow)]))[0];

        $this->expect('the checkout stores 255 characters', 255, mb_strlen((string) $checkoutRow['sku']));
        $this->expect('the sku', (string) $checkoutRow['sku'], (string) $postedRow['sku']);
        $this->expectSameRow('long sku', $checkoutRow, $postedRow);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * Compares a posted bundle row with the checkout's.
     *
     * With hyva-themes/magento2-order-api-bundles enabled, the bundle is posted with its components and linked;
     * its keys stay beside the options list. Without it, the bundle row is posted alone and formatted all the
     * same.
     *
     * @param bool $dynamicSku
     */
    private function expectBundleRow(bool $dynamicSku): void
    {
        $lamp = $this->simpleWithOptions('Formatter lamp ' . ($dynamicSku ? 'd' : 'f'), [], 'simple', 50.0);
        $book = $this->simpleWithOptions('Formatter book ' . ($dynamicSku ? 'd' : 'f'), [], 'simple', 10.0);
        $name = 'Formatter set ' . ($dynamicSku ? 'dynamic' : 'fixed');
        $bundle = $this->bundleWithOptions($name, $dynamicSku, [$lamp, $book], [
            ['title' => 'Monogram', 'type' => 'field', 'price' => 3.00],
            [
                'title' => 'Wrapping',
                'type' => 'drop_down',
                'values' => [['title' => 'Paper', 'price' => 1.00, 'sku' => 'WRAP']],
            ],
        ]);
        $o = $this->readOptions($bundle['sku']);
        $selections = $this->bundleSelections($bundle['sku']);
        $orderId = $this->checkout([[$bundle['id'], [
            'qty' => 1,
            'bundle_option' => array_column($selections, 'selection_id', 'option_id'),
            'bundle_option_qty' => array_fill_keys(array_column($selections, 'option_id'), 1),
            'options' => [
                $o['Monogram']['id'] => 'BUN',
                $o['Wrapping']['id'] => (string) $o['Wrapping']['values']['Paper'],
            ],
        ]]]);
        $bundleRow = $this->topRows($orderId)[0];
        $components = $this->childRows((int) $bundleRow['item_id']);

        $linked = $this->moduleEnabled('Hyva_OrderApiBundles');
        $bundleItem = $this->itemLike($bundleRow);
        $bundleItem['product_option']['extension_attributes']['bundle_options'] = array_map(
            static fn (array $selection): array => [
                'option_id' => $selection['option_id'],
                'option_qty' => 1,
                'option_selections' => [$selection['selection_id']],
            ],
            array_values($selections),
        );
        $items = [$bundleItem];
        if ($linked) {
            foreach ($components as $component) {
                $items[] = $this->itemLike($component, ['parent_item' => [
                    'sku' => $bundleItem['sku'],
                    'product_id' => $bundle['id'],
                    'product_type' => 'bundle',
                ]]);
            }
        }
        $postedRow = $this->topRows($this->post($items))[0];

        $this->expect(
            'the options list',
            $this->options($bundleRow)['options'] ?? null,
            $this->options($postedRow)['options'] ?? null,
        );
        if ($dynamicSku) {
            $selectionPart = '-' . implode('-', array_column($components, 'sku'));
            $this->expect(
                'the sku, up to the selection skus',
                (string) $bundleRow['sku'],
                $postedRow['sku'] . $selectionPart,
            );
        } else {
            $this->expect('the sku', (string) $bundleRow['sku'], (string) $postedRow['sku']);
        }
        if ($linked) {
            $posted = $this->options($postedRow);
            foreach (['bundle_options', 'product_calculations', 'shipment_type'] as $key) {
                $this->expect('the bundles package\'s ' . $key . ' stays', true, array_key_exists($key, $posted));
            }
            $this->expect(
                'linked components',
                count($components),
                count($this->childRows((int) $postedRow['item_id'])),
            );
        }
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }
}
