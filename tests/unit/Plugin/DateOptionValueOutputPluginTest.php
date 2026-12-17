<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Plugin;

use Hyva\OrderApiCustomOptions\Plugin\DateOptionValueOutputPlugin;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Model\CustomOptions\CustomOption;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An order read through the Web API gives each custom option's option_value as the string its contract declares,
 * so the order can be posted back. A date or time the buy request keeps as the storefront's fields with
 * date_internal is given as its date_internal; the buy request itself stays as stored.
 */
class DateOptionValueOutputPluginTest extends TestCase
{
    /**
     * The object manager set before the case, if any.
     *
     * @var ObjectManagerInterface|null
     */
    private ?ObjectManagerInterface $objectManagerBefore = null;

    /**
     * Date and time values as the buy request keeps them, with the string they are read as.
     *
     * @return array
     */
    public static function storedDates(): array
    {
        return [
            'date' => [
                ['month' => '12', 'day' => '24', 'year' => '2026', 'date_internal' => '2026-12-24 00:00:00'],
                '2026-12-24 00:00:00',
            ],
            'date and time at midnight' => [
                ['month' => '12', 'day' => '24', 'year' => '2026', 'hour' => '0', 'minute' => '0',
                    'date_internal' => '2026-12-24 00:00:00'],
                '2026-12-24 00:00:00',
            ],
            'date and time, 12-hour' => [
                ['month' => '12', 'day' => '24', 'year' => '2026', 'hour' => '2', 'minute' => '30',
                    'day_part' => 'pm', 'date_internal' => '2026-12-24 14:30:00'],
                '2026-12-24 14:30:00',
            ],
            'time' => [
                ['hour' => '14', 'minute' => '30', 'date_internal' => '2026-12-15 14:30:00'],
                '2026-12-15 14:30:00',
            ],
        ];
    }

    /**
     * Core's own output gives a stored date as a list, which the order API refuses when it is posted back.
     *
     * @param array $stored
     */
    #[Test]
    #[DataProvider('storedDates')]
    public function coresOutputGivesAStoredDateAsAList(array $stored): void
    {
        $output = $this->processor()->buildOutputDataArray($this->customOption('8', $stored), CustomOptionInterface::class);

        self::assertSame(array_values($stored), $output['option_value']);
    }

    /**
     * A stored date is read as its date_internal.
     *
     * @param array $stored
     * @param string $read
     */
    #[Test]
    #[DataProvider('storedDates')]
    public function aStoredDateIsReadAsItsDateInternal(array $stored, string $read): void
    {
        $option = $this->customOption('8', $stored);
        $processor = $this->processor();

        $output = (new DateOptionValueOutputPlugin())->afterBuildOutputDataArray(
            $processor,
            $processor->buildOutputDataArray($option, CustomOptionInterface::class),
            $option,
            CustomOptionInterface::class,
        );

        self::assertSame(['option_id' => '8', 'option_value' => $read], $output);
        self::assertSame($stored, $option->getData(CustomOptionInterface::OPTION_VALUE));
    }

    /**
     * Other values are read as core gives them.
     *
     * @return array
     */
    public static function otherValues(): array
    {
        return [
            'text' => ['LBH'],
            'list' => ['33,31'],
            'a list without date_internal' => [['33', '31']],
            'an empty date_internal' => [['hour' => '14', 'minute' => '30', 'date_internal' => '']],
        ];
    }

    /**
     * Another value is read as core gives it.
     *
     * @param mixed $value
     */
    #[Test]
    #[DataProvider('otherValues')]
    public function anotherValueIsReadAsCoreGivesIt(mixed $value): void
    {
        $option = $this->customOption('5', $value);
        $processor = $this->processor();
        $core = $processor->buildOutputDataArray($option, CustomOptionInterface::class);

        $output = (new DateOptionValueOutputPlugin())->afterBuildOutputDataArray(
            $processor,
            $core,
            $option,
            CustomOptionInterface::class,
        );

        self::assertSame($core, $output);
    }

    /**
     * Another data object is left as core gives it.
     */
    #[Test]
    public function anotherDataObjectIsLeftAsCoreGivesIt(): void
    {
        $core = ['option_value' => ['date_internal' => '2026-12-24 00:00:00']];

        $output = (new DateOptionValueOutputPlugin())->afterBuildOutputDataArray(
            $this->createMock(DataObjectProcessor::class),
            $core,
            new \Magento\Framework\DataObject(['option_value' => ['date_internal' => '2026-12-24 00:00:00']]),
            'Some\Other\Interface',
        );

        self::assertSame($core, $output);
    }

    /**
     * A custom option as core's ProductOptionProcessor builds it from a buy request.
     *
     * @param string $optionId
     * @param mixed $value
     * @return CustomOption
     */
    private function customOption(string $optionId, mixed $value): CustomOption
    {
        $option = $this->getMockBuilder(CustomOption::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getExtensionAttributes'])
            ->getMock();
        $option->method('getExtensionAttributes')->willReturn(null);
        $option->setOptionId($optionId)->setOptionValue($value);
        return $option;
    }

    /**
     * Gives core's MethodsMap the serializer it asks Magento's object manager for.
     */
    protected function setUp(): void
    {
        try {
            $this->objectManagerBefore = ObjectManager::getInstance();
        } catch (\RuntimeException) {
            $this->objectManagerBefore = null;
        }
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->with(SerializerInterface::class)->willReturn(new Json());
        ObjectManager::setInstance($objectManager);
    }

    /**
     * Puts back the object manager there was.
     */
    protected function tearDown(): void
    {
        if ($this->objectManagerBefore !== null) {
            ObjectManager::setInstance($this->objectManagerBefore);
        }
    }

    /**
     * Core's own output processor, reading the interface by reflection as the Web API does.
     *
     * @return DataObjectProcessor
     */
    private function processor(): DataObjectProcessor
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $methodsMap = new MethodsMap(
            $cache,
            new TypeProcessor(),
            $this->createMock(AttributeTypeResolverInterface::class),
            new FieldNamer(),
        );
        return new DataObjectProcessor(
            $methodsMap,
            new TypeCaster(new Json()),
            new FieldNamer(),
            $this->createMock(CustomAttributesProcessor::class),
            $this->createMock(ExtensionAttributesProcessor::class),
        );
    }
}
