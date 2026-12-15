<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 *
 * Places one checkout order for the integration tests as a storefront request does: Magento booted in the
 * frontend area with that area's configuration, so the product page's form (a date as month, day and year) is
 * read by the classes the storefront uses. The tests run in the REST area, where Magento reads dates and times
 * with its Web API class instead. Started by CustomOptionsStoreCase::checkout() with the job as base64 JSON
 * (store_id, customer_id, lines); answers one line, STOREFRONT_CHECKOUT {"order_id": ...} or {"error": ...}.
 */

declare(strict_types=1);

use Hyva\OrderApiCustomOptions\Test\Integration\StorefrontCheckout;

$root = getenv('MAGENTO_ROOT') ?: '/var/www/html';
require $root . '/app/bootstrap.php';
$loader = require $root . '/vendor/autoload.php';
$loader->addPsr4('Hyva\\OrderApiCustomOptions\\Test\\Integration\\', __DIR__ . '/');
$objectManager = \Magento\Framework\App\Bootstrap::create($root, $_SERVER)->getObjectManager();
$objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
$objectManager->configure(
    $objectManager->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('frontend')
);

/**
 * Lets the customer session be built in a process of its own.
 *
 * On Adobe Commerce 2.4.9 the customer session's CutoffValidator reaches the session again through its
 * arguments when the first one is built outside a web request. Its three arguments are given as Magento's lazy
 * proxies, so nothing behind them is built until a started session validates. A store without the class, or
 * with other arguments, is left to its own configuration.
 *
 * @param \Magento\Framework\ObjectManagerInterface $objectManager
 * @return void
 */
function storefrontCheckoutSeedCutoffValidator(\Magento\Framework\ObjectManagerInterface $objectManager): void
{
    $validator = 'Magento\\Customer\\Model\\Session\\Validators\\CutoffValidator';
    $proxies = [
        'customerResource' => 'Magento\\Customer\\Model\\ResourceModel\\Customer\\Proxy',
        'visitorResource' => 'Magento\\Customer\\Model\\ResourceModel\\Visitor\\Proxy',
        'visitorSession' => 'Magento\\Framework\\Session\\Generic\\Proxy',
    ];
    if (!class_exists($validator)) {
        return;
    }
    $constructor = (new \ReflectionClass($validator))->getConstructor();
    $names = $constructor === null ? [] : array_map(static fn ($p) => $p->getName(), $constructor->getParameters());
    if ($names !== array_keys($proxies)) {
        return;
    }
    foreach ($proxies as $proxy) {
        if (!class_exists($proxy)) {
            return;
        }
    }
    $config = $objectManager->get(\Magento\Framework\ObjectManager\ConfigInterface::class);
    if ($config instanceof \Magento\Framework\ObjectManager\Config\Compiled) {
        $objectManager->configure(['arguments' => [$validator => array_map(
            static fn ($p) => ['_i_' => $p],
            $proxies,
        )]]);
    } else {
        $objectManager->configure([$validator => ['arguments' => array_map(
            static fn ($p) => ['instance' => $p],
            $proxies,
        )]]);
    }
}

try {
    storefrontCheckoutSeedCutoffValidator($objectManager);
    $job = json_decode((string) base64_decode((string) ($argv[1] ?? '')), true);
    if (!is_array($job)) {
        throw new \InvalidArgumentException('no job given');
    }
    $orderId = (new StorefrontCheckout($objectManager))->place(
        (int) $job['store_id'],
        (int) $job['customer_id'],
        (array) $job['lines'],
    );
    fwrite(STDOUT, StorefrontCheckout::RESULT . json_encode(['order_id' => $orderId]) . "\n");
} catch (\Throwable $e) {
    $error = get_class($e) . ': ' . $e->getMessage();
    fwrite(STDOUT, StorefrontCheckout::RESULT . json_encode(['error' => $error]) . "\n");
}
