<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 *
 * Bootstrap for the module's standalone unit tests: Magento's vendor
 * autoloader for the framework classes the tests use, found through
 * MAGENTO_VENDOR_PATH or a sibling Magento install, plus this checkout's own
 * namespaces.
 */

declare(strict_types=1);

$moduleRoot = __DIR__ . '/..';
$vendorPath = getenv('MAGENTO_VENDOR_PATH') ?: null;
if ($vendorPath !== null && !is_file($vendorPath)) {
    fwrite(STDERR, sprintf(
        "tests: MAGENTO_VENDOR_PATH is \"%s\", which is not a file."
        . " Set it to a Magento install's vendor/autoload.php, not the vendor directory.\n",
        $vendorPath,
    ));
    // phpcs:ignore Magento2.Security.LanguageConstruct.ExitUsage
    exit(1);
}
$candidates = [
    $vendorPath,
    realpath($moduleRoot . '/../../vendor/autoload.php'),
    realpath($moduleRoot . '/vendor/autoload.php'),
];
$autoload = null;
foreach ($candidates as $candidate) {
    if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    fwrite(STDERR, "tests: set MAGENTO_VENDOR_PATH to a Magento vendor/autoload.php\n");
    // phpcs:ignore Magento2.Security.LanguageConstruct.ExitUsage
    exit(1);
}
$loader = require $autoload;
$loader->addPsr4('Hyva\\OrderApiCustomOptions\\', $moduleRoot . '/src/', true);
$loader->addPsr4('Hyva\\OrderApiCustomOptions\\Test\\Unit\\', $moduleRoot . '/tests/unit/', true);

// Magento generates the product factory and the extension interfaces on demand. A vendor tree without its
// store's generated code gets a declaration of the generated shape, so the mocks can be built.
$stubs = [
    \Magento\Catalog\Model\ProductFactory::class => 'ProductFactory.php',
    \Magento\Catalog\Api\Data\ProductOptionExtensionInterface::class => 'ProductOptionExtensionInterface.php',
];
foreach ($stubs as $generated => $stub) {
    if (!class_exists($generated) && !interface_exists($generated)) {
        require __DIR__ . '/stubs/' . $stub;
    }
}
