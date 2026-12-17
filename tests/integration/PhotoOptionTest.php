<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Hyva\OrderApiCustomOptions\Model\PhotoDownload;
use Hyva\OrderApiCustomOptions\Model\PhotoEntry;
use Hyva\OrderApiCustomOptions\Plugin\DownloadPhotoOfOrderPlugin;
use Magento\Catalog\Model\Product\Option\Type\File;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\Result\Forward;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Controller\Download\DownloadCustomOption;
use PHPUnit\Framework\Attributes\Depends;

/**
 * A photo for a file option, posted in core's own field: the row equals the row of Magento's checkout with the
 * same photo, the file is copied to the order folder, and the admin's link serves it. A photo the option does
 * not take leaves the row as posted, the photo stored once.
 *
 * The checkout order adds the photo through Magento's Web API cart (POST /V1/carts/mine/items with file_info),
 * the way a headless storefront uploads a file, then places the order through checkout's own calls. The
 * storefront's own upload is a multipart form post, which a process of the command line cannot make.
 *
 * An invoice and a shipment through core's service contracts (POST /V1/order/{id}/invoice and /ship) load the
 * order and save its rows again. What they leave of the photo in the row's buy request is recorded for the
 * checkout's row first, and the posted row is held to that record.
 */
class PhotoOptionTest extends CustomOptionsStoreCase
{
    /**
     * Each stored copy of a photo gets a name of its own, and the link names how each order finds its copy.
     */
    private const PHOTO_DIFFERENCES = [
        'quote_path' => 'each stored copy of a photo gets a name of its own in the quote folder',
        'order_path' => 'each stored copy of a photo gets a name of its own in the order folder',
        'fullpath' => 'each stored copy of a photo gets a name of its own in the quote folder',
        'url' => 'the checkout\'s link names its cart item option; the posted row\'s names its stored file',
        'value' => 'the link in the shown value, as above',
        'key order' => 'Magento 2.4.8\'s Web API cart keeps its file processor\'s order of the facts; the storefront\'s'
            . ' upload, and the module, keep the upload\'s order',
    ];

    /**
     * The files under media/custom_options when the case started.
     *
     * @var array<string, true>
     */
    private array $filesBefore = [];

    /**
     * Starts a case: notes the files already stored, so the photos the case stores can be told from them.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->filesBefore = array_fill_keys($this->customOptionFiles(), true);
    }

    /**
     * Ends a case: removes the photos it stored.
     */
    protected function tearDown(): void
    {
        foreach ($this->storedPhotos() as $path) {
            $this->media()->delete($path);
        }
        parent::tearDown();
    }

    /**
     * A posted photo equals the checkout's row with the same photo, apart from its stored copy's names and link.
     */
    public function testAPostedPhotoEqualsTheCheckoutsRow(): void
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo print', 'png, jpg, jpeg', 2000);
        $posted = [
            ['option_id' => (string) $o['Title']['id'], 'option_value' => 'Dawn'],
            $this->photoOption($o['Artwork']['id'], 'art'),
        ];
        $checkoutId = (new StorefrontCheckout(self::$objectManager))->placeThroughCartApi(
            $this->storeId(),
            $this->customerId(),
            [['sku' => $product['sku'], 'qty' => 1,
                'product_option' => ['extension_attributes' => ['custom_options' => $posted]]]],
        );
        $this->forgetLoadedOrders();
        $checkoutRow = $this->topRows($checkoutId)[0];
        $item = $this->itemLike($checkoutRow);
        $item['product_option'] = ['extension_attributes' => ['custom_options' => $posted]];

        $postedRow = $this->topRows($this->post([$item]))[0];

        $this->expect('the checkout wrote the photo', 2, count($this->options($checkoutRow)['options'] ?? []));
        $this->expectSameRow('photo', $this->withoutCopyNames($checkoutRow), $this->withoutCopyNames($postedRow));
        $facts = json_decode((string) ($this->photoEntry($postedRow)['option_value'] ?? ''), true) ?: [];
        $this->expect(
            'the order folder holds the copy',
            true,
            $this->media()->isFile((string) ($facts['order_path'] ?? '')),
        );
        $this->expect(
            'the quote folder holds the photo',
            true,
            $this->media()->isFile((string) ($facts['quote_path'] ?? '')),
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * The admin's link of the photo is answered by core's download with the stored file.
     */
    public function testTheAdminsLinkServesThePhoto(): void
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo download', 'png, jpg, jpeg', 2000);
        $row = $this->topRows($this->post([$this->plainItem($product, [], 10.0) + ['product_option' => [
            'extension_attributes' => ['custom_options' => [$this->photoOption($o['Artwork']['id'], 'download')]],
        ]]]))[0];
        $entry = $this->photoEntry($row);

        $link = self::$objectManager->create(File::class)->getCustomizedView($entry);
        preg_match('#href="([^"]+)"#', $link, $href);
        $params = $this->linkParams((string) ($href[1] ?? ''));
        $response = $this->downloadThrough($params);

        $this->expect('the link is core\'s download', true, str_contains($link, 'sales/download/downloadCustomOption'));
        $this->expect('the link names the stored file', true, isset($params[PhotoEntry::FILE_PARAM], $params['key']));
        $this->expect('the download answers with the file', true, $response instanceof ResponseInterface);
        $tampered = $this->downloadThrough(['key' => str_repeat('a', 20)] + $params);
        $this->expect('a wrong key is answered as no page', true, $tampered instanceof Forward);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A photo over the option's size leaves the row as posted, stored once.
     */
    public function testAPhotoOverTheOptionsSizeLeavesTheRowAsPosted(): void
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo small', 'png, jpg, jpeg', 20);

        $this->expectPhotoLeftAsPosted($product, (int) $o['Artwork']['id'], 'small');
    }

    /**
     * A photo of an extension the option does not allow leaves the row as posted, stored once.
     */
    public function testAPhotoOfAnExtensionTheOptionDoesNotAllowLeavesTheRowAsPosted(): void
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo pdf only', 'pdf, jpg', 2000);

        $this->expectPhotoLeftAsPosted($product, (int) $o['Artwork']['id'], 'extension');
    }

    /**
     * An order read over the API and posted back keeps its photo's entry and sku, and stores no photo again.
     */
    public function testAnOrderPostedBackKeepsItsPhotoAndStoresNoCopy(): void
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo repost', 'png, jpg, jpeg', 2000);
        $orderId = $this->post([$this->plainItem($product, [], 10.0) + ['product_option' => [
            'extension_attributes' => ['custom_options' => [$this->photoOption($o['Artwork']['id'], 'repost')]],
        ]]]);
        $before = $this->allRows($orderId)[0];
        $photos = $this->storedPhotos();

        $this->expect(
            'posted back: refused with',
            '',
            $this->refusal(fn () => $this->postBody($this->readOverTheApi($orderId))),
        );

        $after = $this->allRows($orderId)[0];
        $this->expect('posted back: the sku', (string) $before['sku'], (string) $after['sku']);
        $this->expect(
            'posted back: the options list',
            $this->options($before)['options'] ?? null,
            $this->options($after)['options'] ?? null,
        );
        $this->expect('posted back: no photo stored again', $photos, $this->storedPhotos());
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * Records what an invoice and a shipment leave of the photo in a checkout row's buy request.
     *
     * Nothing is expected of the record but its start: the checkout places the photo's facts as an array. Each
     * stage is printed, and handed to the posted row's case as the yardstick.
     *
     * @return array the record by stage, the checkout's row as placed, and the option ids
     */
    public function testTheCheckoutsPhotoThroughInvoiceAndShipment(): array
    {
        ['product' => $product, 'options' => $o] = $this->photoPrint('Photo shipped', 'png, jpg, jpeg', 2000);
        $titleId = (int) $o['Title']['id'];
        $photoId = (int) $o['Artwork']['id'];
        $checkoutId = (new StorefrontCheckout(self::$objectManager))->placeThroughCartApi(
            $this->storeId(),
            $this->customerId(),
            [['sku' => $product['sku'], 'qty' => 1, 'product_option' => ['extension_attributes' => [
                'custom_options' => $this->titleAndPhoto($titleId, $photoId, 'checkout-shipped'),
            ]]]],
        );
        $this->forgetLoadedOrders();
        $checkoutRow = $this->topRows($checkoutId)[0];

        $stages = $this->throughInvoiceAndShipment($checkoutId, $photoId);

        $record = $this->described($stages['values']);
        $this->print('checkout row', $record, $stages['values']);
        $this->expect('the checkout placed the photo\'s facts as an array', 'the facts as placed', $record['placed']);
        $this->expectListKept($stages['lists']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
        return ['record' => $record, 'checkoutRow' => $checkoutRow, 'titleId' => $titleId, 'photoId' => $photoId];
    }

    /**
     * A posted row's photo, through the same invoice and shipment, is left as the checkout's row's is.
     *
     * @param array $checkout what the checkout's case recorded
     */
    #[Depends('testTheCheckoutsPhotoThroughInvoiceAndShipment')]
    public function testAPostedPhotoThroughInvoiceAndShipmentEqualsTheCheckouts(array $checkout): void
    {
        $item = $this->itemLike($checkout['checkoutRow']);
        $item['product_option'] = ['extension_attributes' => ['custom_options' => $this->titleAndPhoto(
            $checkout['titleId'],
            $checkout['photoId'],
            'posted-shipped',
        )]];
        $orderId = $this->post([$item]);

        $stages = $this->throughInvoiceAndShipment($orderId, $checkout['photoId']);

        $record = $this->described($stages['values']);
        $this->print('posted row', $record, $stages['values']);
        $labels = ['placed' => 'as placed', 'invoiced' => 'after the invoice', 'shipped' => 'after the shipment'];
        foreach ($labels as $stage => $label) {
            $this->expect(
                'the photo in the buy request ' . $label . ', as on the checkout\'s row',
                $checkout['record'][$stage],
                $record[$stage],
            );
        }
        $this->expectListKept($stages['lists']);
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * Invoices the order and then ships it, through core's service contracts as the REST routes call them.
     *
     * Before each call the loaded orders are forgotten, as each call is a request of its own.
     *
     * @param int $orderId
     * @param int $photoId
     * @return array values: the photo's buy request value by stage; lists: the photo's options list entry by stage
     */
    private function throughInvoiceAndShipment(int $orderId, int $photoId): array
    {
        $stages = ['placed' => $this->photoNow($orderId, $photoId)];
        $this->forgetLoadedOrders();
        self::$objectManager->get(InvoiceOrderInterface::class)->execute($orderId, true);
        $stages['invoiced'] = $this->photoNow($orderId, $photoId);
        $this->forgetLoadedOrders();
        self::$objectManager->get(ShipOrderInterface::class)->execute($orderId);
        $stages['shipped'] = $this->photoNow($orderId, $photoId);
        return [
            'values' => array_map(static fn (array $stage): mixed => $stage['value'], $stages),
            'lists' => array_map(static fn (array $stage): mixed => $stage['entry'], $stages),
        ];
    }

    /**
     * The photo as the row stores it now: its value in the buy request and its entry in the options list.
     *
     * @param int $orderId
     * @param int $photoId
     * @return array value, entry
     */
    private function photoNow(int $orderId, int $photoId): array
    {
        $this->forgetLoadedOrders();
        $row = $this->topRows($orderId)[0];
        return [
            'value' => $this->options($row)['info_buyRequest']['options'][$photoId] ?? null,
            'entry' => $this->photoEntry($row)['option_value'] ?? null,
        ];
    }

    /**
     * Each stage's value said against the value placed, so two rows with copies of their own compare.
     *
     * @param array $values by stage, the first the value placed
     * @return array<string, string> by stage
     */
    private function described(array $values): array
    {
        $placed = $values['placed'];
        $said = [];
        foreach ($values as $stage => $value) {
            if (is_array($value) && isset($value['secret_key'])) {
                $said[$stage] = $value == $placed ? 'the facts as placed' : 'facts other than placed';
            } elseif (is_string($value) && is_array($placed) && $value === $this->joined($placed)) {
                $said[$stage] = 'the facts as placed, joined with commas';
            } else {
                $said[$stage] = 'something else: ' . get_debug_type($value);
            }
        }
        return $said;
    }

    /**
     * The facts joined with commas, as core's ProductOptionProcessor joins an array value it reads.
     *
     * @param array $facts
     * @return string
     */
    private function joined(array $facts): string
    {
        return implode(',', array_map(
            static fn (mixed $fact): string => is_scalar($fact) || $fact === null ? (string) $fact : '(array)',
            $facts,
        ));
    }

    /**
     * Expects the photo's entry in the options list to stay as placed.
     *
     * @param array $entries by stage
     */
    private function expectListKept(array $entries): void
    {
        $this->expect('the options list holds the photo', true, is_string($entries['placed']));
        $this->expect('the options list\'s photo after the invoice', $entries['placed'], $entries['invoiced']);
        $this->expect('the options list\'s photo after the shipment', $entries['placed'], $entries['shipped']);
    }

    /**
     * Prints the record of a row, always: it is what the run found, not what a case expects.
     *
     * @param string $row
     * @param array $record by stage
     * @param array $values by stage
     */
    private function print(string $row, array $record, array $values): void
    {
        foreach ($record as $stage => $said) {
            fwrite(STDERR, sprintf(
                "\n  [%s] %s: %s %s",
                $row,
                $stage,
                $said,
                json_encode($values[$stage], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ));
        }
    }

    /**
     * A title and a photo, as a client posts them.
     *
     * @param int $titleId
     * @param int $photoId
     * @param string $name part of the photo's file name
     * @return array
     */
    private function titleAndPhoto(int $titleId, int $photoId, string $name): array
    {
        return [
            ['option_id' => (string) $titleId, 'option_value' => 'Dawn'],
            $this->photoOption($photoId, $name),
        ];
    }

    /**
     * Posts a photo the option does not take and expects the row as core's order API stores it.
     *
     * @param array $product
     * @param int $optionId
     * @param string $name
     */
    private function expectPhotoLeftAsPosted(array $product, int $optionId, string $name): void
    {
        $row = $this->topRows($this->post([$this->plainItem($product, [], 10.0) + ['product_option' => [
            'extension_attributes' => ['custom_options' => [$this->photoOption($optionId, $name)]],
        ]]]))[0];

        $options = $this->options($row);
        $this->expect('no options list', false, array_key_exists('options', $options));
        $this->expect('the product\'s own sku', $product['sku'], (string) $row['sku']);
        $stored = $options['info_buyRequest']['options'][$optionId] ?? null;
        $this->expect(
            'the buy request keeps the stored photo',
            true,
            is_array($stored) && isset($stored['secret_key']),
        );
        $this->expect('the photo is stored once', 1, count($this->storedPhotos()));
        $this->expect(
            'the stored copy is the one the buy request names',
            [(string) ($stored['quote_path'] ?? '')],
            $this->storedPhotos(),
        );
        self::assertSame([], $this->differences, implode("\n", $this->differences));
    }

    /**
     * A print with a title and a photo option of the given extensions and largest side.
     *
     * @param string $name
     * @param string $extensions
     * @param int $largestSide pixels, for both width and height
     * @return array
     */
    private function photoPrint(string $name, string $extensions, int $largestSide): array
    {
        $product = $this->simpleWithOptions($name, [
            ['title' => 'Title', 'type' => 'field', 'price' => 0.00],
            ['title' => 'Artwork', 'type' => 'file', 'price' => 3.00, 'sku' => 'ART', 'file_extension' => $extensions],
        ], 'simple', 15.0);
        $options = $this->readOptions($product['sku']);
        $this->connection()->update(
            $this->table('catalog_product_option'),
            ['image_size_x' => $largestSide, 'image_size_y' => $largestSide],
            ['option_id = ?' => $options['Artwork']['id']],
        );
        $this->connection()->update(
            $this->table('catalog_product_option'),
            ['file_extension' => $extensions],
            ['option_id = ?' => $options['Artwork']['id']],
        );
        return ['product' => $product, 'options' => $options];
    }

    /**
     * The photo option as a client posts it: option_value "file" and the image in file_info.
     *
     * @param int $optionId
     * @param string $name part of the file's name, after the run's stamp
     * @return array
     */
    private function photoOption(int $optionId, string $name): array
    {
        return [
            'option_id' => (string) $optionId,
            'option_value' => 'file',
            'extension_attributes' => ['file_info' => [
                'base64_encoded_data' => base64_encode($this->png()),
                'type' => 'image/png',
                'name' => 'photo-' . self::$stamp . '-' . $name . '.png',
            ]],
        ];
    }

    /**
     * A PNG of 40 by 30 pixels.
     *
     * @return string
     */
    private function png(): string
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, 226, 61, 0));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /**
     * The photo's entry of a row.
     *
     * @param array $row
     * @return array
     */
    private function photoEntry(array $row): array
    {
        foreach ($this->options($row)['options'] ?? [] as $entry) {
            if (($entry['option_type'] ?? '') === 'file') {
                return $entry;
            }
        }
        return [];
    }

    /**
     * The row with each photo's copy names and link replaced by a mark; what was replaced is noted.
     *
     * @param array $row
     * @return array
     */
    private function withoutCopyNames(array $row): array
    {
        $options = $this->options($row);
        foreach ($options['options'] ?? [] as $index => $entry) {
            if (($entry['option_type'] ?? '') !== 'file') {
                continue;
            }
            $facts = json_decode((string) $entry['option_value'], true) ?: [];
            $options['options'][$index]['option_value'] = json_encode($this->marked($facts));
            $options['options'][$index]['value'] = preg_replace(
                '#href="[^"]*"#',
                'href="(link)"',
                (string) $entry['value'],
            );
            $optionId = $entry['option_id'];
            if (is_array($options['info_buyRequest']['options'][$optionId] ?? null)) {
                $options['info_buyRequest']['options'][$optionId] = $this->marked(
                    $options['info_buyRequest']['options'][$optionId],
                );
            }
        }
        foreach (self::PHOTO_DIFFERENCES as $what => $why) {
            $this->note('photo', sprintf('%s marked, expected to differ: %s', $what, $why));
        }
        $row['product_options'] = json_encode($options);
        return $row;
    }

    /**
     * The facts with the copy's names and the link marked, in the order of their keys.
     *
     * @param array $facts
     * @return array
     */
    private function marked(array $facts): array
    {
        foreach (['quote_path', 'order_path', 'fullpath', 'url'] as $key) {
            if (array_key_exists($key, $facts)) {
                $facts[$key] = '(' . $key . ')';
            }
        }
        ksort($facts);
        return $facts;
    }

    /**
     * The parameters of a link of core's download route.
     *
     * @param string $link
     * @return array
     */
    private function linkParams(string $link): array
    {
        $path = (string) parse_url($link, PHP_URL_PATH);
        $parts = array_values(array_filter(explode(
            '/',
            substr($path, (int) strpos($path, 'downloadCustomOption') + 20),
        )));
        $params = [];
        $count = count($parts);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $params[$parts[$i]] = urldecode($parts[$i + 1]);
        }
        return $params;
    }

    /**
     * Calls core's download as the storefront does, with the module's plugin in front of it.
     *
     * @param array $params
     * @return mixed
     */
    private function downloadThrough(array $params): mixed
    {
        // A real request and a hand-written controller: PHPUnit's mock generator cannot load its templates from the
        // phar under Magento's bootstrap.
        $request = self::$objectManager->create(HttpRequest::class);
        $request->setParams($params);
        $controller = new class ($request) extends DownloadCustomOption {
            /**
             * Holds the request; core's controller needs nothing else here.
             *
             * @param HttpRequest $request
             */
            public function __construct(private readonly HttpRequest $request)
            {
            }

            /**
             * The request of the link.
             *
             * @return HttpRequest
             */
            public function getRequest()
            {
                return $this->request;
            }
        };
        $plugin = new DownloadPhotoOfOrderPlugin(
            self::$objectManager->get(PhotoDownload::class),
            self::$objectManager->get(ForwardFactory::class),
        );
        return $plugin->aroundExecute($controller, static fn () => null);
    }

    /**
     * The photos this case stored under media/custom_options: every file that was not there when it started.
     *
     * The module stores a photo under a random name, so a stored copy is found by being new, not by its name.
     *
     * @return string[]
     */
    private function storedPhotos(): array
    {
        return array_values(array_filter(
            $this->customOptionFiles(),
            fn (string $path): bool => !isset($this->filesBefore[$path]),
        ));
    }

    /**
     * Every file under media/custom_options/quote and media/custom_options/order.
     *
     * @return string[]
     */
    private function customOptionFiles(): array
    {
        $media = $this->media();
        $found = [];
        foreach (['custom_options/quote', 'custom_options/order'] as $folder) {
            if (!$media->isDirectory($folder)) {
                continue;
            }
            foreach ($media->readRecursively($folder) as $path) {
                if ($media->isFile($path)) {
                    $found[] = $path;
                }
            }
        }
        sort($found);
        return $found;
    }

    /**
     * The media folder.
     *
     * @return WriteInterface
     */
    private function media(): WriteInterface
    {
        return self::$objectManager->get(Filesystem::class)->getDirectoryWrite(DirectoryList::MEDIA);
    }
}
