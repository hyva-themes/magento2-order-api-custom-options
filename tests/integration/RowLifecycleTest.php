<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Hyva\OrderApiCustomOptions\Model\CustomOptionRows;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * A completed row keeps its options list and its sku through every later save: an order read over the API and
 * posted back, the same unsaved order saved twice, an invoice. Run it on Magento 2.4.8 and 2.4.9, with and
 * without hyva-themes/magento2-order-api-bundles enabled.
 */
class RowLifecycleTest extends CustomOptionsStoreCase
{
    /**
     * A product with two options and the row a client posts for it.
     *
     * @return array
     */
    private function postedRow(): array
    {
        $product = $this->simpleWithOptions('Lifecycle mug', [
            ['title' => 'Name', 'type' => 'field', 'price' => 0.00],
            [
                'title' => 'Colour',
                'type' => 'drop_down',
                'values' => [['title' => 'Blue', 'price' => 0.00, 'sku' => 'BLU']],
            ],
        ], 'simple', 12.0);
        $o = $this->readOptions($product['sku']);
        return [
            'product' => $product,
            'item' => $this->plainItem($product, [
                $o['Name']['id'] => 'Ann',
                $o['Colour']['id'] => (string) $o['Colour']['values']['Blue'],
            ], 12.0),
            'sku' => $product['sku'] . '-BLU',
        ];
    }

    /**
     * A posted row gets its list and sku on both versions.
     */
    public function testAPostedRowGetsItsListAndSkuOnBothVersions(): void
    {
        ['item' => $item, 'sku' => $sku] = $this->postedRow();

        $row = $this->topRows($this->post([$item]))[0];

        $this->expect('the sku', $sku, (string) $row['sku']);
        $this->expect('the labels', ['Name', 'Colour'], array_column($this->options($row)['options'] ?? [], 'label'));
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * An order read over the api and posted back keeps its list and its sku.
     */
    public function testAnOrderReadOverTheApiAndPostedBackKeepsItsListAndItsSku(): void
    {
        ['item' => $item, 'sku' => $sku] = $this->postedRow();
        $orderId = $this->post([$item]);
        $stored = $this->allRows($orderId);
        $read = $this->readOverTheApi($orderId);
        $this->expect('the read row carries its options', 2, count(
            $read['items'][0]['product_option']['extension_attributes']['custom_options'] ?? [],
        ));

        $this->expect('posted back: refused with', '', $this->refusal(fn () => $this->postBody($read)));

        $after = $this->allRows($orderId);
        $this->expect('posted back: the row count', count($stored), count($after));
        $this->expect('posted back: the sku', $sku, (string) $after[0]['sku']);
        $this->expect(
            'posted back: the options list',
            $this->options($stored[0])['options'] ?? null,
            $this->options($after[0])['options'] ?? null,
        );
        $this->expect(
            'posted back: the buy request\'s options',
            $this->options($stored[0])['info_buyRequest']['options'] ?? null,
            $this->options($after[0])['info_buyRequest']['options'] ?? null,
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * The same unsaved order completed twice and saved twice is suffixed once.
     */
    public function testTheSameUnsavedOrderCompletedTwiceAndSavedTwiceIsSuffixedOnce(): void
    {
        ['item' => $item, 'sku' => $sku] = $this->postedRow();
        $order = $this->deserialize($this->payload([$item], $this->storeId()));
        $rows = self::$objectManager->get(CustomOptionRows::class);
        $rows->complete($order);
        $rows->complete($order);

        $repository = self::$objectManager->get(OrderRepositoryInterface::class);
        $orderId = (int) $repository->save($order)->getEntityId();
        $first = $this->allRows($orderId);
        $repository->save($order);
        $this->forgetLoadedOrders();
        $second = $this->allRows($orderId);

        $this->expect('one row', 1, count($second));
        $this->expect('the sku after the first save', $sku, (string) $first[0]['sku']);
        $this->expect('the sku after the second save', $sku, (string) $second[0]['sku']);
        $this->expect(
            'the list after the second save',
            $this->options($first[0])['options'] ?? null,
            $this->options($second[0])['options'] ?? null,
        );
        $this->expect('one entry per option', 2, count($this->options($second[0])['options'] ?? []));
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * An invoice shows what the row shows and the row keeps it.
     */
    public function testAnInvoiceShowsWhatTheRowShowsAndTheRowKeepsIt(): void
    {
        ['item' => $item, 'sku' => $sku] = $this->postedRow();
        $orderId = $this->post([$item]);
        $before = $this->allRows($orderId)[0];

        $invoiceId = (int) self::$objectManager->get(InvoiceOrderInterface::class)->execute($orderId, true);

        $this->forgetLoadedOrders();
        $after = $this->allRows($orderId)[0];
        $connection = $this->connection();
        $invoiceSku = (string) $connection->fetchOne(
            $connection->select()->from($this->table('sales_invoice_item'), ['sku'])
                ->where('parent_id = ?', $invoiceId),
        );
        $this->expect('the invoice item\'s sku', $sku, $invoiceSku);
        $this->expect('the row\'s sku after the invoice', $sku, (string) $after['sku']);
        $this->expect(
            'the row\'s list after the invoice',
            $this->options($before)['options'] ?? null,
            $this->options($after)['options'] ?? null,
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }
}
