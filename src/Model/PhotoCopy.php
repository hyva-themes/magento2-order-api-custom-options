<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Product\Option\Type\Factory as OptionTypeFactory;
use Magento\Catalog\Model\Product\Option\Type\File;
use Magento\Catalog\Model\Product\Configuration\Item\Option as ItemOption;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Copies a photo from the quote folder to the order folder with core's own File::copyQuoteToOrder, as the
 * checkout does when its cart becomes an order (Catalog's QuoteItemProductOption plugin).
 *
 * Core's copy gives no answer: a quote file that is missing or unreadable, a path it refuses and an error of the
 * copy all end it without a word. Whether the file is in the order folder afterwards is read from the media folder.
 */
class PhotoCopy
{
    /**
     * Takes core's option type factory and serializer, and the media folder.
     *
     * @param OptionTypeFactory $optionTypeFactory
     * @param Json $json
     * @param Filesystem $filesystem
     */
    public function __construct(
        private readonly OptionTypeFactory $optionTypeFactory,
        private readonly Json $json,
        private readonly Filesystem $filesystem,
    ) {
    }

    /**
     * Copies the file and says whether the order folder holds it afterwards.
     *
     * @param array $facts what PostedPhoto::store gave
     * @return bool false: the photo's link leads nowhere until the file is copied by hand
     */
    public function toOrderFolder(array $facts): bool
    {
        $file = $this->optionTypeFactory->create(File::class);
        $file->setConfigurationItemOption(new ItemOption(['value' => $this->json->serialize($facts)]));
        $file->copyQuoteToOrder();
        $orderPath = (string) ($facts['order_path'] ?? '');
        return $orderPath !== '' && $this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->isFile($orderPath);
    }
}
