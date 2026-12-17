<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\StorefrontEnvironment;
use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The options are formatted as a storefront request of the order's store view formats them: its locale and its
 * configuration, and the environment is put back after.
 */
class StorefrontEnvironmentTest extends TestCase
{
    /** @var string[] */
    private array $steps = [];

    /**
     * The work runs in the store views frontend and the environment is put back.
     */
    #[Test]
    public function theWorkRunsInTheStoreViewsFrontendAndTheEnvironmentIsPutBack(): void
    {
        $answer = (new StorefrontEnvironment($this->emulation()))->run(3, function (): string {
            $this->steps[] = 'work';
            return 'done';
        });

        self::assertSame('done', $answer);
        self::assertSame(['start 3 frontend forced', 'work', 'stop'], $this->steps);
    }

    /**
     * The environment is put back when the work throws.
     */
    #[Test]
    public function theEnvironmentIsPutBackWhenTheWorkThrows(): void
    {
        $environment = new StorefrontEnvironment($this->emulation());

        $this->expectExceptionMessage('core threw');
        try {
            $environment->run(3, $this->throwingWork(...));
        } finally {
            self::assertSame(['start 3 frontend forced', 'stop'], $this->steps);
        }
    }

    /**
     * The environment is put back when starting it throws, and the next store view's work runs in its own.
     */
    #[Test]
    public function theEnvironmentIsPutBackWhenStartingItThrows(): void
    {
        $failStart = true;
        $emulation = $this->createMock(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(
            function ($storeId) use (&$failStart): void {
                $this->steps[] = 'start ' . $storeId;
                if ($failStart) {
                    $failStart = false;
                    throw new \RuntimeException('the translation of store 3 could not be loaded');
                }
            },
        );
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation): Emulation {
            $this->steps[] = 'stop';
            return $emulation;
        });
        $environment = new StorefrontEnvironment($emulation);

        try {
            $environment->run(3, fn () => $this->steps[] = 'work 3');
            self::fail('the start\'s failure reaches the caller');
        } catch (\RuntimeException $failure) {
            self::assertSame('the translation of store 3 could not be loaded', $failure->getMessage());
        }
        $environment->run(4, fn () => $this->steps[] = 'work 4');

        self::assertSame(['start 3', 'stop', 'start 4', 'work 4', 'stop'], $this->steps);
    }

    /**
     * Throwing work.
     */
    private function throwingWork(): never
    {
        throw new \RuntimeException('core threw');
    }

    /**
     * Its emulation is an instance of its own.
     */
    #[Test]
    public function itsEmulationIsAnInstanceOfItsOwn(): void
    {
        $di = simplexml_load_file(__DIR__ . '/../../../src/etc/di.xml');
        $argument = $di->xpath(
            '//type[@name="Hyva\OrderApiCustomOptions\Model\StorefrontEnvironment"]'
                . '/arguments/argument[@name="emulation"]',
        );

        self::assertCount(1, $argument);
        self::assertSame('false', (string) $argument[0]['shared']);
        self::assertSame(Emulation::class, trim((string) $argument[0]));
    }

    /**
     * An emulation that records its steps.
     */
    private function emulation(): Emulation
    {
        $emulation = $this->createMock(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(
            function ($storeId, $area, $force): void {
                $this->steps[] = sprintf('start %d %s %s', $storeId, $area, $force ? 'forced' : 'not forced');
                self::assertSame(Area::AREA_FRONTEND, $area);
            },
        );
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation): Emulation {
            $this->steps[] = 'stop';
            return $emulation;
        });
        return $emulation;
    }
}
