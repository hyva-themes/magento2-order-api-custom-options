<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Plugin;

use Hyva\OrderApiCustomOptions\Model\StoredItemOptions;
use Hyva\OrderApiCustomOptions\Plugin\RestoreStoredItemOptionsPlugin;
use Hyva\OrderApiCustomOptions\Test\Unit\Fixture\CustomOptionsTestCase;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;
use Magento\Sales\Model\ResourceModel\Order\Relation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * An order read with GET /V1/orders/{id} and posted back with its item ids, on a Magento without core's own fix:
 * every row the database holds gets back the product options it is stored with, its options list included. Done
 * once: not where core does it, and not where the bundles package does it.
 */
class RestoreStoredItemOptionsPluginTest extends CustomOptionsTestCase
{
    private const ABSENT = 'Hyva\OrderApiCustomOptions\Test\Unit\Plugin\NoSuchClass';

    private const STORED = [
        'info_buyRequest' => ['qty' => 1, 'options' => ['5' => 'LBH', '6' => '12']],
        'options' => [
            ['label' => 'Monogram', 'value' => 'LBH', 'print_value' => 'LBH', 'option_id' => '5',
                'option_type' => 'field', 'option_value' => 'LBH', 'custom_view' => false],
        ],
    ];

    /**
     * The database the stored options are read from.
     *
     * @var AdapterInterface|MockObject
     */
    private MockObject $connection;

    /** @var string[][] */
    private array $queriedFor = [];

    /** @var array<int, array<string, mixed>> the conditions of each query, by the query's object id */
    private array $conditions = [];

    /** @var array<int, array{0: int, 1: array}> item id => its order id and its stored options */
    private array $rows = [];

    /**
     * A stored row gets its options list back.
     */
    #[Test]
    public function aStoredRowGetsItsOptionsListBack(): void
    {
        $row = $this->postedBack(301);
        $this->stored([301 => self::STORED]);

        $this->restore($this->storedOrder([$row]));

        self::assertSame(self::STORED, $row->getProductOptions());
    }

    /**
     * A row posted with the item id of another order's row gets nothing of that row.
     */
    #[Test]
    public function aRowPostedWithAnotherOrdersItemIdGetsNothingOfThatRow(): void
    {
        $own = $this->postedBack(301);
        $foreign = $this->postedBack(901);
        $this->stored([301 => self::STORED]);
        $this->stored([901 => ['info_buyRequest' => ['options' => ['5' => 'SECRET']]]], 8);

        $this->restore($this->storedOrder([$own, $foreign]));

        self::assertSame(self::STORED, $own->getProductOptions());
        self::assertNull($foreign->getProductOptions());
    }

    /**
     * An order not stored yet reads no stored row, whatever item ids it names.
     */
    #[Test]
    public function anOrderNotStoredYetReadsNoStoredRow(): void
    {
        $this->stored([301 => self::STORED]);
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($this->connection);

        self::assertSame([], (new StoredItemOptions($resource, new Json()))->read(0, [301]));
        self::assertSame([], $this->queriedFor);
    }

    /**
     * A new row on the same order is left as posted.
     */
    #[Test]
    public function aNewRowOnTheSameOrderIsLeftAsPosted(): void
    {
        $stored = $this->postedBack(301);
        $new = $this->posted(40, 'cushion', ['5' => 'A']);
        $this->stored([301 => self::STORED]);

        $this->restore($this->storedOrder([$stored, $new]));

        self::assertNull($new->getProductOptions());
        self::assertSame([['301']], $this->queriedFor);
    }

    /**
     * A new order is not read at all.
     */
    #[Test]
    public function aNewOrderIsNotReadAtAll(): void
    {
        $this->connection->expects(self::never())->method('fetchPairs');

        $this->restore($this->storedOrder([$this->posted(40, 'cushion', ['5' => 'A'])], null));
    }

    /**
     * Rows stored without options or with options that do not decode are left as posted.
     */
    #[Test]
    public function rowsStoredWithoutOptionsOrWithOptionsThatDoNotDecodeAreLeftAsPosted(): void
    {
        $empty = $this->postedBack(301);
        $broken = $this->postedBack(302);
        $this->connection->method('fetchPairs')->willReturn([301 => '[]', 302 => '{not json']);

        $this->restore($this->storedOrder([$empty, $broken]));

        self::assertNull($empty->getProductOptions());
        self::assertNull($broken->getProductOptions());
    }

    /**
     * All rows are read in one query.
     */
    #[Test]
    public function allRowsAreReadInOneQuery(): void
    {
        $rows = array_map(fn (int $id): Item => $this->postedBack($id), [501, 502, 503]);
        $this->connection->expects(self::once())->method('fetchPairs')->willReturn([]);

        $this->restore($this->storedOrder($rows));

        self::assertSame([['501', '502', '503']], $this->queriedFor);
    }

    /**
     * Nothing is done where core restores the options.
     */
    #[Test]
    public function nothingIsDoneWhereCoreRestoresTheOptions(): void
    {
        $row = $this->postedBack(301);
        $this->connection->expects(self::never())->method('fetchPairs');

        $this->restore($this->storedOrder([$row]), coreFix: self::class);

        self::assertNull($row->getProductOptions());
    }

    /**
     * Nothing is done where the bundles package restores the options.
     */
    #[Test]
    public function nothingIsDoneWhereTheBundlesPackageRestoresTheOptions(): void
    {
        $row = $this->postedBack(301);
        $this->connection->expects(self::never())->method('fetchPairs');

        $this->restore($this->storedOrder([$row]), bundlesFix: self::class, bundlesEnabled: true);

        self::assertNull($row->getProductOptions());
    }

    /**
     * The options are restored where the bundles package is installed but disabled.
     */
    #[Test]
    public function theOptionsAreRestoredWhereTheBundlesPackageIsInstalledButDisabled(): void
    {
        $row = $this->postedBack(301);
        $this->stored([301 => self::STORED]);

        $this->restore($this->storedOrder([$row]), bundlesFix: self::class, bundlesEnabled: false);

        self::assertSame(self::STORED, $row->getProductOptions());
    }

    /**
     * The options are restored where the bundles module is enabled without the plugin.
     */
    #[Test]
    public function theOptionsAreRestoredWhereTheBundlesModuleIsEnabledWithoutThePlugin(): void
    {
        $row = $this->postedBack(301);
        $this->stored([301 => self::STORED]);

        $this->restore($this->storedOrder([$row]), bundlesEnabled: true);

        self::assertSame(self::STORED, $row->getProductOptions());
    }

    /**
     * It runs in the web api areas on the relation as cores fix does.
     */
    #[Test]
    public function itRunsInTheWebApiAreasOnTheRelationAsCoresFixDoes(): void
    {
        foreach (['webapi_rest', 'webapi_soap'] as $area) {
            $di = simplexml_load_file(__DIR__ . '/../../../src/etc/' . $area . '/di.xml');
            $plugin = $di->xpath('//type[@name="Magento\Sales\Model\ResourceModel\Order\Relation"]/plugin');
            self::assertCount(1, $plugin, $area);
            self::assertSame(RestoreStoredItemOptionsPlugin::class, (string) $plugin[0]['type'], $area);
        }
        $global = simplexml_load_file(__DIR__ . '/../../../src/etc/di.xml');
        self::assertSame([], $global->xpath('//type[@name="Magento\Sales\Model\ResourceModel\Order\Relation"]'));
    }

    /**
     * Starts a case.
     */
    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(function (): Select {
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnSelf();
            $select->method('where')->willReturnCallback(function (string $condition, $value) use ($select): Select {
                if (str_starts_with($condition, 'item_id')) {
                    $this->queriedFor[] = array_map('strval', (array) $value);
                }
                $this->conditions[spl_object_id($select)][$condition] = $value;
                return $select;
            });
            return $select;
        });
        $this->connection->method('fetchPairs')->willReturnCallback(function (Select $select): array {
            $conditions = $this->conditions[spl_object_id($select)] ?? [];
            $pairs = [];
            foreach ($this->rows as $itemId => [$orderId, $options]) {
                if (in_array($itemId, array_map('intval', (array) ($conditions['item_id IN (?)'] ?? [])), true)
                    && (!array_key_exists('order_id = ?', $conditions) || (int) $conditions['order_id = ?'] === $orderId)
                ) {
                    $pairs[$itemId] = json_encode($options);
                }
            }
            return $pairs;
        });
    }

    /**
     * What the database holds per item id, each row of order 7 unless the order is given.
     *
     * @param array $rows item id => options
     * @param int $orderId
     */
    private function stored(array $rows, int $orderId = 7): void
    {
        foreach ($rows as $itemId => $options) {
            $this->rows[$itemId] = [$orderId, $options];
        }
    }

    /**
     * Runs the plugin on the order.
     *
     * @param Order $order
     * @param string $coreFix
     * @param string $bundlesFix
     * @param bool $bundlesEnabled
     */
    private function restore(
        Order $order,
        string $coreFix = self::ABSENT,
        string $bundlesFix = self::ABSENT,
        bool $bundlesEnabled = false,
    ): void {
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getMainTable')->willReturn('sales_order_item');
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->willReturnCallback(
            static fn (string $module): bool => $module === 'Hyva_OrderApiBundles' && $bundlesEnabled,
        );
        $plugin = new RestoreStoredItemOptionsPlugin(
            new StoredItemOptions($resource, new Json()),
            $modules,
            $coreFix,
            $bundlesFix,
        );

        $plugin->beforeProcessRelation($this->createMock(Relation::class), $order);
    }

    /**
     * A row posted back with its item id.
     *
     * @param int $itemId
     */
    private function postedBack(int $itemId): Item
    {
        return $this->posted(40, 'cushion', ['5' => 'LBH'], ['item_id' => $itemId]);
    }

    /**
     * A stored order holding the rows.
     *
     * @param Item[] $items
     * @param int|null $orderId
     */
    private function storedOrder(array $items, ?int $orderId = 7): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn($orderId);
        $order->method('getItems')->willReturn($items);
        return $order;
    }
}
