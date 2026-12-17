<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Plugin;

use Hyva\OrderApiBundles\Plugin\RestoreStoredItemOptionsPlugin as BundlesRestore;
use Hyva\OrderApiCustomOptions\Model\StoredItemOptions;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order\Relation;
use Magento\Sales\Plugin\Model\ResourceModel\Order\Relation\AddExistingItemProductOptions;

/**
 * Gives every order item posted through the web API with an item id the product options its row is stored with.
 *
 * An item the webapi builds from a request body carries no product options. Without them, the order item
 * repository saves the row with options rebuilt from the posted product_option alone, and the row loses its
 * options list. With the stored options in place, the repository merges the rebuilt buy request into them.
 *
 * Magento 2.4.9 and higher do this in core (magento/magento2#38251), and so does
 * hyva-themes/magento2-order-api-bundles. Where either does, this plugin does nothing, so the stored options
 * are read and set once.
 */
class RestoreStoredItemOptionsPlugin
{
    private const BUNDLES_MODULE = 'Hyva_OrderApiBundles';

    /**
     * Whether core or the bundles package restores the options; worked out once.
     *
     * @var bool|null
     */
    private ?bool $restoredElsewhere = null;

    /**
     * Takes the stored options reader and where to look for the same fix.
     *
     * @param StoredItemOptions $storedItemOptions
     * @param ModuleManager $moduleManager
     * @param string $coreFix the class of core's own plugin, which Magento 2.4.9 added
     * @param string $bundlesFix the class of the same plugin in hyva-themes/magento2-order-api-bundles
     */
    public function __construct(
        private readonly StoredItemOptions $storedItemOptions,
        private readonly ModuleManager $moduleManager,
        private readonly string $coreFix = AddExistingItemProductOptions::class,
        private readonly string $bundlesFix = BundlesRestore::class,
    ) {
    }

    /**
     * Restores the stored options of the order's stored rows before they are saved.
     *
     * @param Relation $subject
     * @param AbstractModel $object
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeProcessRelation(Relation $subject, AbstractModel $object): void
    {
        if (!$object instanceof OrderInterface || !$object->getId() || !$object->getItems()
            || $this->restoredElsewhere()
        ) {
            return;
        }
        $storedItems = [];
        foreach ($object->getItems() as $item) {
            if ($item instanceof Item && (int) $item->getItemId() > 0) {
                $storedItems[] = $item;
            }
        }
        if ($storedItems === []) {
            return;
        }
        $stored = $this->storedItemOptions->read(
            (int) $object->getId(),
            array_map(static fn (Item $item): int => (int) $item->getItemId(), $storedItems),
        );
        foreach ($storedItems as $item) {
            if (isset($stored[(int) $item->getItemId()])) {
                $item->setProductOptions($stored[(int) $item->getItemId()]);
            }
        }
    }

    /**
     * Says whether core's plugin exists, or the bundles package's is enabled.
     *
     * @return bool
     */
    private function restoredElsewhere(): bool
    {
        return $this->restoredElsewhere ??= class_exists($this->coreFix)
            || (class_exists($this->bundlesFix) && $this->moduleManager->isEnabled(self::BUNDLES_MODULE));
    }
}
