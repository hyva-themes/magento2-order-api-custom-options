<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Registry;

/**
 * A sale is never refused over its custom options. What core cannot format leaves the row as core's order API
 * stores it: the options in the buy request, no options list, the product's own sku. What the catalog no longer
 * holds is left out of the list and the sku, and the rest is written.
 */
class FallbackTest extends CustomOptionsStoreCase
{
    /**
     * A deleted value and an unknown option are left out and the rest written.
     */
    public function testADeletedValueAndAnUnknownOptionAreLeftOutAndTheRestWritten(): void
    {
        $product = $this->simpleWithOptions('Fallback pouch', [
            ['title' => 'Colour', 'type' => 'drop_down', 'values' => [
                ['title' => 'Blue', 'price' => 0.00, 'sku' => 'BLU'],
                ['title' => 'Green', 'price' => 0.00, 'sku' => 'GRN'],
            ]],
            ['title' => 'Initials', 'type' => 'field', 'price' => 0.00, 'sku' => 'INI'],
        ]);
        $o = $this->readOptions($product['sku']);
        $green = (string) $o['Colour']['values']['Green'];
        $this->connection()->delete(
            $this->table('catalog_product_option_type_value'),
            ['option_type_id = ?' => $green],
        );
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
        $posted = [$o['Colour']['id'] => $green, $o['Initials']['id'] => 'JD', '2147480001' => 'not in the catalog'];

        $row = $this->topRows($this->post([$this->plainItem($product, $posted)]))[0];

        $options = $this->options($row);
        $this->expect('only the option still held', ['Initials'], array_column($options['options'] ?? [], 'label'));
        $this->expect('the sku without the deleted value', $product['sku'] . '-INI', (string) $row['sku']);
        $this->expect(
            'the buy request keeps all three',
            [(string) $o['Colour']['id'], (string) $o['Initials']['id'], '2147480001'],
            array_map('strval', array_keys($options['info_buyRequest']['options'] ?? [])),
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A date core cannot read leaves the row as posted.
     */
    public function testADateCoreCannotReadLeavesTheRowAsPosted(): void
    {
        $product = $this->simpleWithOptions('Fallback voucher', [
            ['title' => 'Valid from', 'type' => 'date', 'price' => 0.00, 'sku' => 'VF'],
            ['title' => 'Name', 'type' => 'field', 'price' => 0.00],
        ]);
        $o = $this->readOptions($product['sku']);

        $row = $this->topRows($this->post([$this->plainItem($product, [
            $o['Valid from']['id'] => 'not a date',
            $o['Name']['id'] => 'Ann',
        ])]))[0];

        $this->expectLeftAsPosted($row, $product['sku'], ['not a date', 'Ann']);
    }

    /**
     * A valid date is formatted by core.
     */
    public function testAValidDateIsFormattedByCore(): void
    {
        $product = $this->simpleWithOptions('Dated voucher', [
            ['title' => 'Valid from', 'type' => 'date', 'price' => 0.00, 'sku' => 'VF'],
        ]);
        $o = $this->readOptions($product['sku']);

        $row = $this->topRows($this->post([$this->plainItem(
            $product,
            [$o['Valid from']['id'] => '2026-12-24 00:00:00'],
        )]))[0];

        $entry = $this->options($row)['options'][0] ?? [];
        $this->expect('the stored value', '2026-12-24 00:00:00', $entry['option_value'] ?? null);
        $this->expect('the type', 'date', $entry['option_type'] ?? null);
        $this->expect('the sku', $product['sku'] . '-VF', (string) $row['sku']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A file option leaves the row as posted.
     */
    public function testAFileOptionLeavesTheRowAsPosted(): void
    {
        $product = $this->simpleWithOptions('Fallback print', [
            ['title' => 'Artwork', 'type' => 'file', 'price' => 0.00, 'file_extension' => 'png, jpg'],
            ['title' => 'Title', 'type' => 'field', 'price' => 0.00],
        ]);
        $o = $this->readOptions($product['sku']);
        $value = (string) json_encode([
            'type' => 'image/png',
            'title' => 'art.png',
            'secret_key' => 'abcdef0123456789abcd',
        ]);

        $row = $this->topRows($this->post([$this->plainItem($product, [
            $o['Artwork']['id'] => $value,
            $o['Title']['id'] => 'Dawn',
        ])]))[0];

        $this->expectLeftAsPosted($row, $product['sku'], [$value, 'Dawn']);
    }

    /**
     * A child of two configurables leaves the row as posted.
     */
    public function testAChildOfTwoConfigurablesLeavesTheRowAsPosted(): void
    {
        $child = $this->simpleWithOptions('Fallback shared child', [], 'simple', 40.0);
        $options = [['title' => 'Monogram', 'type' => 'field', 'price' => 0.00, 'sku' => 'MONO']];
        $first = $this->configurableWithOptions('Fallback first parent', $child, $options);
        $second = $this->configurableWithOptions('Fallback second parent', $child, $options);
        if ($first === null || $second === null) {
            self::markTestSkipped('the store has no global select attribute with values in the default attribute set');
        }
        $o = $this->readOptions($first['sku']);

        $row = $this->topRows($this->post([$this->plainItem($child, [$o['Monogram']['id'] => 'AB'])]))[0];

        $this->expectLeftAsPosted($row, $child['sku'], ['AB']);
    }

    /**
     * A product the catalog no longer holds leaves the row as posted.
     */
    public function testAProductTheCatalogNoLongerHoldsLeavesTheRowAsPosted(): void
    {
        $product = $this->simpleWithOptions(
            'Fallback gone',
            [['title' => 'Name', 'type' => 'field', 'price' => 0.00, 'sku' => 'N']],
        );
        $o = $this->readOptions($product['sku']);
        $registry = self::$objectManager->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        try {
            self::$objectManager->get(ProductRepositoryInterface::class)->deleteById($product['sku']);
        } finally {
            $registry->unregister('isSecureArea');
        }

        $row = $this->topRows($this->post([$this->plainItem($product, [$o['Name']['id'] => 'Ann'])]))[0];

        $this->expectLeftAsPosted($row, $product['sku'], ['Ann']);
    }

    /**
     * A row whose options the product does not hold is left as posted.
     */
    public function testARowWhoseOptionsTheProductDoesNotHoldIsLeftAsPosted(): void
    {
        $product = $this->simpleWithOptions(
            'Fallback plain',
            [['title' => 'Name', 'type' => 'field', 'price' => 0.00]],
        );

        $row = $this->topRows($this->post([$this->plainItem($product, ['2147480001' => 'x'])]))[0];

        $this->expectLeftAsPosted($row, $product['sku'], ['x']);
    }

    /**
     * Expects the row as core's order API stores it without this module.
     *
     * The row as core's order API stores it without this module: the posted values in the buy request, no list,
     * the product's own sku.
     *
     * @param array $row
     * @param string $sku
     * @param string[] $postedValues
     */
    private function expectLeftAsPosted(array $row, string $sku, array $postedValues): void
    {
        $options = $this->options($row);
        $this->expect('no options list', false, array_key_exists('options', $options));
        $this->expect('the product\'s own sku', $sku, (string) $row['sku']);
        $this->expect(
            'the buy request keeps the posted values',
            $postedValues,
            array_values($options['info_buyRequest']['options'] ?? []),
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }
}
