<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Catalog\Model\Webapi\Product\Option\Type\File\Processor;
use Magento\Framework\Api\Data\ImageContentInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\File\Uploader;
use Magento\Framework\Filesystem;
use Magento\Framework\Math\Random;

/**
 * Stores a photo a client posted for a file option, with core's own Web API file processor.
 *
 * A client posts the image in core's field, custom_options[].extension_attributes.file_info, with option_value
 * "file". Core's order item repository would store it itself while it saves the row
 * (CustomOption::getOptionValue): under media/custom_options/quote, giving its facts for the buy request. This
 * class has core do that once, before the save, so the row can be completed as the checkout completes it. The
 * facts are put in the order the storefront's upload gives them (File\ValidatorFile), and the order path in the
 * order folder, as Magento 2.4.9's processor gives it; 2.4.8's names the quote folder twice.
 *
 * The file is stored under a random name with the posted name's extension, as the storefront's upload stores a
 * file under a random name: the order path mirrors the quote path (core's copy refuses any other), and the quote
 * folder alone decides which names are free there, so a name taken from the posted one could be handed out again
 * once an earlier quote copy is gone and overwrite that order's file. The posted name stays the title.
 */
class PostedPhoto
{
    /**
     * Where core keeps an uploaded file while it belongs to a cart.
     */
    public const QUOTE_FOLDER = 'custom_options/quote';

    /**
     * Where core keeps an uploaded file once it belongs to an order.
     */
    public const ORDER_FOLDER = 'custom_options/order';

    /**
     * The length of the random name, as the storefront's upload gives a file.
     */
    private const NAME_LENGTH = 32;

    /**
     * How many random names are tried for one whose order path is free.
     */
    private const NAME_ATTEMPTS = 5;

    private const FACT_KEYS = [
        'type', 'title', 'quote_path', 'order_path', 'fullpath', 'size', 'width', 'height', 'secret_key',
    ];

    /**
     * Takes core's processor and the posted options.
     *
     * @param Processor $processor
     * @param PostedCustomOptions $postedOptions
     * @param Filesystem $filesystem the media folder, to see which order paths are taken
     * @param Random $random
     */
    public function __construct(
        private readonly Processor $processor,
        private readonly PostedCustomOptions $postedOptions,
        private readonly Filesystem $filesystem,
        private readonly Random $random,
    ) {
    }

    /**
     * Gives the posted image of a file option, when the option was posted as core's "file" with a file_info.
     *
     * @param \Magento\Sales\Api\Data\OrderItemInterface $item
     * @param int $optionId
     * @return ImageContentInterface|null
     */
    public function postedImage(\Magento\Sales\Api\Data\OrderItemInterface $item, int $optionId): ?ImageContentInterface
    {
        return $this->postedOptions->fileInfo($item, $optionId);
    }

    /**
     * Stores the image under media/custom_options/quote, under a random name, and gives its facts.
     *
     * @param ImageContentInterface $image
     * @return array type, title, quote_path, order_path, fullpath, size, width, height, secret_key
     * @throws LocalizedException when the order path core gives is taken by another file; nothing is copied then
     */
    public function store(ImageContentInterface $image): array
    {
        $postedName = (string) $image->getName();
        $image->setName($this->storageName($postedName));
        try {
            $facts = $this->processor->processFileContent($image);
        } finally {
            $image->setName($postedName);
        }
        $facts['title'] = $postedName;
        if (($facts['order_path'] ?? null) === ($facts['quote_path'] ?? null)
            && str_starts_with((string) $facts['quote_path'], self::QUOTE_FOLDER . '/')
        ) {
            $relativePath = substr((string) $facts['quote_path'], strlen(self::QUOTE_FOLDER));
            $facts['order_path'] = self::ORDER_FOLDER . $relativePath;
        }
        if ($this->isTaken((string) ($facts['order_path'] ?? ''))) {
            throw new LocalizedException(__('The order path %1 already holds a file.', $facts['order_path']));
        }
        $ordered = [];
        foreach (self::FACT_KEYS as $key) {
            $ordered[$key] = $facts[$key] ?? null;
        }
        return $ordered;
    }

    /**
     * Gives a random name, with the posted name's extension, whose order path no file holds.
     *
     * @param string $postedName
     * @return string
     */
    private function storageName(string $postedName): string
    {
        $suffix = preg_match('/\.[A-Za-z0-9]{1,10}$/', $postedName, $extension) === 1 ? $extension[0] : '';
        for ($attempt = 1;; $attempt++) {
            $name = $this->random->getRandomString(self::NAME_LENGTH, Random::CHARS_LOWERS . Random::CHARS_DIGITS)
                . $suffix;
            $orderPath = self::ORDER_FOLDER . Uploader::getDispersionPath($name) . '/' . $name;
            if ($attempt >= self::NAME_ATTEMPTS || !$this->isTaken($orderPath)) {
                return $name;
            }
        }
    }

    /**
     * Says whether a path of the media folder holds a file.
     *
     * @param string $path
     * @return bool
     */
    private function isTaken(string $path): bool
    {
        return $path !== '' && $this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->isExist($path);
    }
}
