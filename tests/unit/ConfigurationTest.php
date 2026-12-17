<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit;

use Hyva\OrderApiCustomOptions\Plugin\CompleteCustomOptionRowsPlugin;
use Hyva\OrderApiCustomOptions\Plugin\DateOptionValueOutputPlugin;
use Hyva\OrderApiCustomOptions\Plugin\DownloadPhotoOfOrderPlugin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where the package hooks in, and what it requires.
 */
class ConfigurationTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /**
     * The rows are completed at sort order fourteen on the order repository in every area.
     */
    #[Test]
    public function theRowsAreCompletedAtSortOrderFourteenOnTheOrderRepositoryInEveryArea(): void
    {
        $di = simplexml_load_file(self::ROOT . '/src/etc/di.xml');
        $plugins = $di->xpath('//type[@name="Magento\Sales\Api\OrderRepositoryInterface"]/plugin');

        self::assertCount(1, $plugins);
        self::assertSame(CompleteCustomOptionRowsPlugin::class, (string) $plugins[0]['type']);
        // After an around plugin at 10 or below that answers a repeated request, after the bundles package's
        // linking at 12 and after 13: deterministic, and the last to touch the sku before the save.
        self::assertSame('14', (string) $plugins[0]['sortOrder']);
        foreach (['webapi_rest', 'webapi_soap'] as $area) {
            $areaDi = simplexml_load_file(self::ROOT . '/src/etc/' . $area . '/di.xml');
            self::assertSame([], $areaDi->xpath('//type[@name="Magento\Sales\Api\OrderRepositoryInterface"]'), $area);
        }
    }

    /**
     * The photo download answers core's own download route, in the storefront area only.
     */
    #[Test]
    public function thePhotoDownloadAnswersCoresDownloadRouteInTheStorefrontArea(): void
    {
        $di = simplexml_load_file(self::ROOT . '/src/etc/frontend/di.xml');
        $plugins = $di->xpath('//type[@name="Magento\Sales\Controller\Download\DownloadCustomOption"]/plugin');

        self::assertCount(1, $plugins);
        self::assertSame(DownloadPhotoOfOrderPlugin::class, (string) $plugins[0]['type']);
    }

    /**
     * A date option of a read order is given as a string in the Web API areas only.
     */
    #[Test]
    public function aDateOptionOfAReadOrderIsGivenAsAStringInTheWebApiAreasOnly(): void
    {
        $type = '//type[@name="Magento\Framework\Reflection\DataObjectProcessor"]/plugin';
        foreach (['webapi_rest', 'webapi_soap'] as $area) {
            $plugins = simplexml_load_file(self::ROOT . '/src/etc/' . $area . '/di.xml')->xpath($type);
            self::assertCount(1, $plugins, $area);
            self::assertSame(DateOptionValueOutputPlugin::class, (string) $plugins[0]['type'], $area);
        }
        foreach (['', '/frontend'] as $area) {
            self::assertSame([], simplexml_load_file(self::ROOT . '/src/etc' . $area . '/di.xml')->xpath($type));
        }
    }

    /**
     * The package needs neither the pos module nor the bundles package.
     */
    #[Test]
    public function thePackageNeedsNeitherThePosModuleNorTheBundlesPackage(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true);
        $module = (string) file_get_contents(self::ROOT . '/src/etc/module.xml');

        self::assertSame('hyva-themes/magento2-order-api-custom-options', $composer['name']);
        foreach (array_keys($composer['require']) as $package) {
            self::assertStringNotContainsString('hyva-themes/', $package);
        }
        self::assertStringNotContainsString('Hyva_', str_replace('Hyva_OrderApiCustomOptions', '', $module));
        self::assertSame('>=103.0.7', $composer['require']['magento/module-sales'], 'Magento 2.4.7 and higher');
    }
}
