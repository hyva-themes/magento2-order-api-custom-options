<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;

/**
 * Runs work in the environment a storefront request of the store view has: its locale and its configuration.
 *
 * Core formats a date by the locale, and reads how a time is entered from the store view's configuration. At
 * checkout both are the store view's own. An order API call runs in the locale and store of the call, which
 * may be another store view.
 */
class StorefrontEnvironment
{
    /**
     * Takes an emulation of its own.
     *
     * @param Emulation $emulation an instance of its own (di.xml), so this never ends an emulation someone
     *     else started
     */
    public function __construct(
        private readonly Emulation $emulation,
    ) {
    }

    /**
     * Runs the work as a storefront request of the store view, and puts the environment back after it.
     *
     * The environment is put back also when starting it throws: core records the environment it found before
     * it changes the store, the design and the locale, and starts no other emulation until it is stopped.
     *
     * @param int $storeId
     * @param callable $work
     * @return mixed what the work returns
     */
    public function run(int $storeId, callable $work): mixed
    {
        try {
            $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            return $work();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
