<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Unit\Model;

use Hyva\OrderApiCustomOptions\Model\PhotoCopy;
use Hyva\OrderApiCustomOptions\Model\PhotoDownload;
use Hyva\OrderApiCustomOptions\Model\PhotoEntry;
use Hyva\OrderApiCustomOptions\Model\PostedCustomOptions;
use Hyva\OrderApiCustomOptions\Model\PostedPhoto;
use Hyva\OrderApiCustomOptions\Plugin\DownloadPhotoOfOrderPlugin;
use Magento\Catalog\Api\Data\CustomOptionExtensionInterface;
use Magento\Catalog\Api\Data\CustomOptionInterface;
use Magento\Catalog\Api\Data\ProductOptionExtensionInterface;
use Magento\Catalog\Api\Data\ProductOptionInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Option;
use Magento\Catalog\Model\Product\Option\Type\Factory as OptionTypeFactory;
use Magento\Catalog\Model\Product\Option\Type\File;
use Magento\Catalog\Model\Webapi\Product\Option\Type\File\Processor;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\Api\ImageContent;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\File\Mime;
use Magento\Framework\File\Uploader;
use Magento\Framework\Math\Random;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\Io\File as IoFile;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Url\Decoder;
use Magento\Framework\Url\Encoder;
use Magento\Framework\UrlInterface;
use Magento\MediaStorage\Model\File\Validator\NotProtectedExtension;
use Magento\Sales\Controller\Download\DownloadCustomOption;
use Magento\Sales\Model\Download;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A photo posted for a file option: stored by core's processor, its entry made by core's file type with a link
 * that needs no cart, copied to the order folder by core, and served by core's download through that link.
 */
class PhotoTest extends TestCase
{
    private const CONTENT = 'png bytes';

    /** @var string[] the names core's processor was given */
    private array $namesGivenToCore = [];

    /**
     * Core's facts come in the storefront's order, with the order path in the order folder on 2.4.8 too.
     */
    #[Test]
    public function coresFactsComeInTheStorefrontsOrderWithTheOrderPathInTheOrderFolder(): void
    {
        $processor = $this->createMock(Processor::class);
        $processor->method('processFileContent')->willReturn([
            'type' => 'image/png', 'title' => 'art.png', 'fullpath' => '/m/custom_options/quote/a/r/art.png',
            'quote_path' => 'custom_options/quote/a/r/art.png', 'order_path' => 'custom_options/quote/a/r/art.png',
            'size' => 122, 'width' => 40, 'height' => 30, 'secret_key' => 'd83f5bc5ef5207a50ed3',
        ]);

        $facts = $this->postedPhoto($processor)->store($this->image('art.png'));

        self::assertSame(
            ['type', 'title', 'quote_path', 'order_path', 'fullpath', 'size', 'width', 'height', 'secret_key'],
            array_keys($facts),
        );
        self::assertSame('custom_options/order/a/r/art.png', $facts['order_path']);
        self::assertSame('custom_options/quote/a/r/art.png', $facts['quote_path']);
    }

    /**
     * Two photos posted under the same name, the first's quote copy gone, get order files of their own.
     */
    #[Test]
    public function twoPhotosOfTheSameNameGetOrderFilesOfTheirOwn(): void
    {
        $orderFiles = [];
        $posted = $this->postedPhoto($this->coresProcessor(), $orderFiles);

        $first = $posted->store($this->image('artwork.png'));
        $orderFiles[] = $first['order_path'];
        $second = $posted->store($this->image('artwork.png'));

        self::assertNotSame($first['order_path'], $second['order_path']);
        self::assertNotSame($first['quote_path'], $second['quote_path']);
        foreach ([$first, $second] as $facts) {
            self::assertSame('artwork.png', $facts['title'], 'the name the photo was posted with');
            self::assertSame(
                str_replace('custom_options/quote/', 'custom_options/order/', $facts['quote_path']),
                $facts['order_path'],
                'the order path mirrors the quote path, as core\'s copy requires',
            );
            self::assertMatchesRegularExpression('#^custom_options/order/[a-z0-9]/[a-z0-9]/[a-z0-9]{32}\.png$#', $facts['order_path']);
        }
    }

    /**
     * The stored file takes its extension from the image's type, which core checked against the bytes, never from
     * the posted name.
     *
     * @param string $postedName
     * @param string $type
     * @param string $extension
     */
    #[Test]
    #[DataProvider('postedNames')]
    public function theStoredFileTakesItsExtensionFromTheImagesType(
        string $postedName,
        string $type,
        string $extension,
    ): void {
        $image = new ImageContent(['name' => $postedName, 'type' => $type, 'base64_encoded_data' => 'cG5n']);

        $facts = $this->postedPhoto($this->coresProcessor())->store($image);

        self::assertMatchesRegularExpression('/^[a-z0-9]{32}$/', $this->namesGivenToCore[0]);
        self::assertStringEndsWith('.' . $extension, $facts['quote_path']);
        self::assertStringEndsWith('.' . $extension, $facts['order_path']);
        self::assertSame($postedName, $facts['title']);
    }

    /**
     * Posted names with the image type, and the extension the stored file gets.
     *
     * @return array
     */
    public static function postedNames(): array
    {
        return [
            'php' => ['art.php', 'image/png', 'png'],
            'phtml' => ['art.phtml', 'image/gif', 'gif'],
            'phar' => ['art.phar', 'image/jpeg', 'jpg'],
            'a png named jpg' => ['art.jpg', 'image/png', 'png'],
            'no extension' => ['art', 'image/png', 'png'],
        ];
    }

    /**
     * Posted names checked against a File option's own extensions and the store's protected extensions.
     *
     * @return array
     */
    public static function namesForTheOption(): array
    {
        return [
            'allowed' => ['art.PNG', 'png, jpg', null],
            'no list of its own' => ['art.bmp', '', null],
            'not in the list' => ['art.gif', 'png, jpg', PostedPhoto::EXTENSION_NOT_ALLOWED],
            'no extension with a list' => ['art', 'png', PostedPhoto::EXTENSION_NOT_ALLOWED],
            'protected' => ['art.php', '', PostedPhoto::PROTECTED_EXTENSION],
            'protected in capitals' => ['art.PHTML', '', PostedPhoto::PROTECTED_EXTENSION],
            'protected though listed' => ['art.php', 'png, php', PostedPhoto::PROTECTED_EXTENSION],
        ];
    }

    /**
     * A posted name is refused as the checkout's upload refuses it.
     *
     * @param string $postedName
     * @param string $optionExtensions
     * @param string|null $refusal
     */
    #[Test]
    #[DataProvider('namesForTheOption')]
    public function aPostedNameIsRefusedAsTheCheckoutsUploadRefusesIt(
        string $postedName,
        string $optionExtensions,
        ?string $refusal,
    ): void {
        $option = $this->getMockBuilder(Option::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $option->setData('file_extension', $optionExtensions);
        $image = new ImageContent(['name' => $postedName, 'type' => 'image/png']);

        self::assertSame($refusal, $this->postedPhoto($this->coresProcessor())->nameRefusal($option, $image));
    }

    /**
     * The posted image keeps the name it was posted with.
     */
    #[Test]
    public function thePostedImageKeepsTheNameItWasPostedWith(): void
    {
        $image = $this->image('artwork.png');

        $this->postedPhoto($this->coresProcessor())->store($image);

        self::assertSame('artwork.png', $image->getName());
    }

    /**
     * An order path another file already holds is never handed out.
     */
    #[Test]
    public function anOrderPathAnotherFileHoldsIsNeverHandedOut(): void
    {
        $taken = [];
        $processor = $this->createMock(Processor::class);
        $processor->method('processFileContent')->willReturnCallback(
            static function () use (&$taken): array {
                $taken[] = 'custom_options/order/a/r/art.png';
                return ['type' => 'image/png', 'title' => 'x', 'fullpath' => '/m/custom_options/quote/a/r/art.png',
                    'quote_path' => 'custom_options/quote/a/r/art.png',
                    'order_path' => 'custom_options/order/a/r/art.png',
                    'size' => 1, 'width' => 1, 'height' => 1, 'secret_key' => 'd83f5bc5ef5207a50ed3'];
            },
        );
        $posted = $this->postedPhoto($processor, $taken);

        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $posted->store($this->image('art.png'));
    }

    /**
     * The posted photo, over a media folder whose order folder holds the given files.
     *
     * @param Processor $processor
     * @param string[] $orderFiles read when asked, so a test can add to it
     * @return PostedPhoto
     */
    private function postedPhoto(Processor $processor, array &$orderFiles = []): PostedPhoto
    {
        $media = $this->createMock(ReadInterface::class);
        $media->method('isExist')->willReturnCallback(
            static function (?string $path) use (&$orderFiles): bool {
                return in_array($path, $orderFiles, true);
            },
        );
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($media);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn(['php' => 'php', 'phtml' => 'phtml', 'phar' => 'phar']);
        return new PostedPhoto(
            $processor,
            new PostedCustomOptions(),
            $filesystem,
            new Random(),
            new NotProtectedExtension($config),
        );
    }

    /**
     * Core's processor as it stores an image: under the quote folder, by the image's name, with the order path
     * mirroring it as Magento 2.4.9 gives it. The quote folder holds nothing, as after a cleanup.
     *
     * @return Processor
     */
    private function coresProcessor(): Processor
    {
        $processor = $this->createMock(Processor::class);
        $processor->method('processFileContent')->willReturnCallback(
            function (ImageContentInterface $image): array {
                $this->namesGivenToCore[] = (string) $image->getName();
                $name = (string) $image->getName();
                if (!str_contains($name, '.')) {
                    // ImageProcessor::getFileName gives a name without an extension that of the image's type.
                    $name .= '.' . ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'][$image->getType()];
                }
                $name = Uploader::getCorrectFileName($name);
                $relative = Uploader::getDispersionPath($name) . '/' . $name;
                return [
                    'type' => $image->getType(), 'title' => $image->getName(),
                    'fullpath' => '/media/custom_options/quote' . $relative,
                    'quote_path' => 'custom_options/quote' . $relative,
                    'order_path' => 'custom_options/order' . $relative,
                    'size' => 122, 'width' => 40, 'height' => 30, 'secret_key' => 'd83f5bc5ef5207a50ed3',
                ];
            },
        );
        return $processor;
    }

    /**
     * A posted image.
     *
     * @param string $name
     * @return ImageContentInterface
     */
    private function image(string $name): ImageContentInterface
    {
        return new ImageContent(['name' => $name, 'type' => 'image/png', 'base64_encoded_data' => 'cG5n']);
    }

    /**
     * Only an option posted as "file" with a file_info carries an image.
     */
    #[Test]
    public function onlyAnOptionPostedAsFileWithAFileInfoCarriesAnImage(): void
    {
        $image = $this->createMock(ImageContentInterface::class);
        $row = $this->row([['9', 'file', $image], ['10', 'art.png', $image], ['11', 'file', null]]);
        $posted = new PostedCustomOptions();

        self::assertSame($image, $posted->fileInfo($row, 9));
        self::assertNull($posted->fileInfo($row, 10));
        self::assertNull($posted->fileInfo($row, 11));
        self::assertNull($posted->fileInfo($row, 12));
    }

    /**
     * Core's file type makes the entry, with a link naming the stored file and its key.
     */
    #[Test]
    public function coresFileTypeMakesTheEntryWithALinkNamingTheFile(): void
    {
        $facts = ['type' => 'image/png', 'title' => 'art.png', 'order_path' => 'custom_options/order/a/r/art.png',
            'secret_key' => 'd83f5bc5ef5207a50ed3'];
        $file = $this->getMockBuilder(File::class)->disableOriginalConstructor()
            ->onlyMethods(['getFormattedOptionValue', 'getPrintableOptionValue'])->getMock();
        $file->method('getFormattedOptionValue')->willReturnCallback(function (string $stored) use ($file): string {
            $value = json_decode($stored, true) + ['url' => ['params' => $file->getCustomOptionUrlParams()]];
            $file->getConfigurationItemOption()->setData('value', json_encode($value));
            return '<a href="link">art.png</a> 40 x 30 px.';
        });
        $file->method('getPrintableOptionValue')->willReturn('art.png 40 x 30 px.');
        $option = $this->getMockBuilder(Option::class)->disableOriginalConstructor()
            ->onlyMethods(['groupFactory'])->getMock();
        $option->setData('type', 'file');
        $option->method('groupFactory')->with('file')->willReturn($file);
        $core = ['label' => 'Artwork', 'value' => 'core', 'print_value' => 'core', 'option_id' => '9',
            'option_type' => 'file', 'option_value' => 'core', 'custom_view' => true];

        $entry = (new PhotoEntry(new Json(), new Encoder()))->entry($option, $this->product(), $facts, $core);

        self::assertSame(array_keys($core), array_keys($entry));
        self::assertSame('<a href="link">art.png</a> 40 x 30 px.', $entry['value']);
        self::assertSame('art.png 40 x 30 px.', $entry['print_value']);
        $params = json_decode($entry['option_value'], true)['url']['params'];
        self::assertSame('d83f5bc5ef5207a50ed3', $params['key']);
        self::assertSame('custom_options/order/a/r/art.png', $this->decoder()->decode($params['order_file']));
        self::assertDoesNotMatchRegularExpression('#[/+=]#', $params['order_file'], 'a link parameter can carry it');
    }

    /**
     * Core's own copy runs on the stored facts.
     */
    #[Test]
    public function coresCopyRunsOnTheStoredFacts(): void
    {
        $facts = [
            'quote_path' => 'custom_options/quote/a/r/art.png',
            'order_path' => 'custom_options/order/a/r/art.png',
        ];
        $file = $this->getMockBuilder(File::class)->disableOriginalConstructor()
            ->onlyMethods(['copyQuoteToOrder'])->getMock();
        $file->expects(self::once())->method('copyQuoteToOrder')->willReturnCallback(function () use ($file, $facts) {
            self::assertSame($facts, json_decode($file->getConfigurationItemOption()->getData('value'), true));
            return $file;
        });
        $factory = $this->createMock(OptionTypeFactory::class);
        $factory->method('create')->with(File::class)->willReturn($file);

        self::assertTrue($this->photoCopy($factory, [$facts['order_path']])->toOrderFolder($facts));
    }

    /**
     * A copy core gave up on, which core does without a word, is reported.
     */
    #[Test]
    public function aCopyCoreGaveUpOnIsReported(): void
    {
        $file = $this->getMockBuilder(File::class)->disableOriginalConstructor()
            ->onlyMethods(['copyQuoteToOrder'])->getMock();
        $file->method('copyQuoteToOrder')->willReturnSelf();
        $factory = $this->createMock(OptionTypeFactory::class);
        $factory->method('create')->willReturn($file);

        self::assertFalse($this->photoCopy($factory, [])->toOrderFolder([
            'quote_path' => 'custom_options/quote/a/r/art.png',
            'order_path' => 'custom_options/order/a/r/art.png',
        ]));
    }

    /**
     * Core's copy over a media folder holding the given files once it ran.
     *
     * @param OptionTypeFactory $factory
     * @param string[] $files
     * @return PhotoCopy
     */
    private function photoCopy(OptionTypeFactory $factory, array $files): PhotoCopy
    {
        $media = $this->createMock(ReadInterface::class);
        $media->method('isFile')->willReturnCallback(static fn (string $path): bool => in_array($path, $files, true));
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($media);
        return new PhotoCopy($factory, new Json(), $filesystem);
    }

    /**
     * The download serves a file of the order folder whose content gives the key.
     */
    #[Test]
    public function theDownloadServesAFileOfTheOrderFolderWhoseContentGivesTheKey(): void
    {
        $path = 'custom_options/order/a/r/art.png';
        $response = $this->createMock(ResponseInterface::class);
        $download = $this->createMock(Download::class);
        $download->expects(self::once())->method('createResponse')->with([
            'order_path' => $path, 'quote_path' => $path, 'title' => 'art.png', 'type' => 'image/png',
        ])->willReturn($response);

        $served = $this->download($download, [$path])->response($this->encoded($path), $this->key());

        self::assertSame($response, $served);
    }

    /**
     * The download refuses a wrong key, another folder and a way out of the folder.
     */
    #[Test]
    public function theDownloadRefusesAWrongKeyAnotherFolderAndAWayOut(): void
    {
        $download = $this->createMock(Download::class);
        $download->expects(self::never())->method('createResponse');
        $files = ['custom_options/order/a/r/art.png', 'custom_options/quote/a/r/art.png', 'app/etc/env.php'];
        $photos = $this->download($download, $files);

        self::assertNull($photos->response($this->encoded($files[0]), 'aaaaaaaaaaaaaaaaaaaa'));
        self::assertNull($photos->response($this->encoded($files[1]), $this->key()));
        self::assertNull($photos->response($this->encoded('custom_options/order/../../app/etc/env.php'), $this->key()));
        self::assertNull($photos->response($this->encoded('custom_options/order/a/r/none.png'), $this->key()));
        self::assertNull($photos->response('%%%', $this->key()));
    }

    /**
     * A name with two dots inside it is a name like any other.
     */
    #[Test]
    public function aNameWithTwoDotsInsideItIsServed(): void
    {
        $path = 'custom_options/order/a/r/artwork..final.png';
        $response = $this->createMock(ResponseInterface::class);
        $download = $this->createMock(Download::class);
        $download->method('createResponse')->willReturn($response);

        self::assertSame($response, $this->download($download, [$path])->response($this->encoded($path), $this->key()));
    }

    /**
     * Paths with a step out of the order folder, or a step that names no folder.
     *
     * @return array
     */
    public static function waysOut(): array
    {
        return [
            'parent' => ['custom_options/order/../../app/etc/env.php'],
            'parent at the end' => ['custom_options/order/a/..'],
            'parent alone' => ['custom_options/order/..'],
            'current' => ['custom_options/order/./a/r/art.png'],
            'empty step' => ['custom_options/order//a/r/art.png'],
            'the folder itself' => ['custom_options/order/'],
            'backslash' => ['custom_options/order/a\\..\\..\\env.php'],
            'nul' => ["custom_options/order/a/r/art.png\0.php"],
        ];
    }

    /**
     * A path with a step out of the order folder is refused, even when a file is there.
     *
     * @param string $path
     */
    #[Test]
    #[DataProvider('waysOut')]
    public function aPathWithAStepOutOfTheOrderFolderIsRefused(string $path): void
    {
        $download = $this->createMock(Download::class);
        $download->expects(self::never())->method('createResponse');

        self::assertNull($this->download($download, [$path])->response($this->encoded($path), $this->key()));
    }

    /**
     * The plugin answers a photo link and leaves every other link to core.
     */
    #[Test]
    public function thePluginAnswersAPhotoLinkAndLeavesEveryOtherLinkToCore(): void
    {
        $response = $this->createMock(ResponseInterface::class);
        $photos = $this->createMock(PhotoDownload::class);
        $photos->method('response')->willReturnCallback(
            static fn (string $file, string $key): ?ResponseInterface => $key === 'good' ? $response : null,
        );
        $forward = $this->createMock(Forward::class);
        $forward->method('forward')->with('noroute')->willReturnSelf();
        $forwards = $this->createMock(ForwardFactory::class);
        $forwards->method('create')->willReturn($forward);
        $plugin = new DownloadPhotoOfOrderPlugin($photos, $forwards);
        $core = static fn (): string => 'core';

        self::assertSame('core', $plugin->aroundExecute($this->controller(['id' => '5134', 'key' => 'good']), $core));
        self::assertSame('core', $plugin->aroundExecute($this->controller(['key' => 'good']), $core));
        self::assertSame(
            $response,
            $plugin->aroundExecute($this->controller(['order_file' => 'x', 'key' => 'good']), $core),
        );
        self::assertSame(
            $forward,
            $plugin->aroundExecute($this->controller(['order_file' => 'x', 'key' => 'bad']), $core),
        );
    }

    /**
     * A path as the photo's link carries it.
     *
     * @param string $path
     * @return string
     */
    private function encoded(string $path): string
    {
        return (new Encoder())->encode($path);
    }

    /**
     * Core's URL decoder, over a URL builder that adds no session id.
     *
     * @return Decoder
     */
    private function decoder(): Decoder
    {
        $urls = $this->createMock(UrlInterface::class);
        $urls->method('sessionUrlVar')->willReturnArgument(0);
        return new Decoder($urls);
    }

    /**
     * The key core gives the test's content.
     *
     * @return string
     */
    private function key(): string
    {
        return substr(hash('sha256', self::CONTENT), 0, 20);
    }

    /**
     * A download over a media folder holding the given files, each with the test's content.
     *
     * @param Download $download
     * @param string[] $files
     * @return PhotoDownload
     */
    private function download(Download $download, array $files): PhotoDownload
    {
        $media = $this->createMock(ReadInterface::class);
        $media->method('isFile')->willReturnCallback(static fn (string $path): bool => in_array($path, $files, true));
        $media->method('isReadable')->willReturn(true);
        $media->method('readFile')->willReturn(self::CONTENT);
        $media->method('getAbsolutePath')->willReturnCallback(static fn (string $path): string => '/media/' . $path);
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($media);
        $mime = $this->createMock(Mime::class);
        $mime->method('getMimeType')->willReturn('image/png');
        return new PhotoDownload($filesystem, $download, $mime, $this->decoder(), new IoFile());
    }

    /**
     * Core's download controller with the given link parameters.
     *
     * @param array $params
     * @return DownloadCustomOption
     */
    private function controller(array $params): DownloadCustomOption
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $name, $default = null) => $params[$name] ?? $default,
        );
        $controller = $this->createMock(DownloadCustomOption::class);
        $controller->method('getRequest')->willReturn($request);
        return $controller;
    }

    /**
     * A row with posted options: id, value, image.
     *
     * @param array $posted
     * @return Item
     */
    private function row(array $posted): Item
    {
        $list = [];
        foreach ($posted as [$optionId, $value, $image]) {
            $extension = $this->createMock(CustomOptionExtensionInterface::class);
            $extension->method('getFileInfo')->willReturn($image);
            $option = $this->createMock(CustomOptionInterface::class);
            $option->method('getOptionId')->willReturn($optionId);
            $option->method('getOptionValue')->willReturn($value);
            $option->method('getExtensionAttributes')->willReturn($extension);
            $list[] = $option;
        }
        $productExtension = $this->createMock(ProductOptionExtensionInterface::class);
        $productExtension->method('getCustomOptions')->willReturn($list);
        $productOption = $this->createMock(ProductOptionInterface::class);
        $productOption->method('getExtensionAttributes')->willReturn($productExtension);
        $item = new class ([]) extends Item {
            public function __construct(array $data)
            {
                $this->setData($data);
            }
        };
        $item->setData('product_option', $productOption);
        return $item;
    }

    /**
     * A product.
     *
     * @return Product
     */
    private function product(): Product
    {
        return $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
    }
}
