<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 *
 * Bootstrap for the integration tests: a live Magento with the module installed, found through
 * MAGENTO_ROOT (default /var/www/html), booted the way bin/magento is, then put in the REST area with
 * that area's configuration, as a call to /rest/V1 has it.
 */

declare(strict_types=1);

$root = getenv('MAGENTO_ROOT') ?: '/var/www/html';
if (!is_file($root . '/app/bootstrap.php')) {
    fwrite(STDERR, "tests: set MAGENTO_ROOT to a Magento install\n");
    // phpcs:ignore Magento2.Security.LanguageConstruct.ExitUsage
    exit(1);
}
require $root . '/app/bootstrap.php';
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('Hyva\\OrderApiCustomOptions\\Test\\Integration\\', __DIR__ . '/');
$objectManager = \Magento\Framework\App\Bootstrap::create($root, $_SERVER)->getObjectManager();
try {
    $objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('webapi_rest');
} catch (\Magento\Framework\Exception\LocalizedException) {
    // already set
}
$objectManager->configure(
    $objectManager->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('webapi_rest')
);
\Hyva\OrderApiCustomOptions\Test\Integration\CustomOptionsStoreCase::boot($objectManager);
