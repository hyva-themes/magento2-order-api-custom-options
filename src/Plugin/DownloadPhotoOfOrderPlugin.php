<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Plugin;

use Hyva\OrderApiCustomOptions\Model\PhotoDownload;
use Hyva\OrderApiCustomOptions\Model\PhotoEntry;
use Magento\Framework\Controller\Result\ForwardFactory;
use Magento\Sales\Controller\Download\DownloadCustomOption;

/**
 * Lets core's custom option download serve the photo of an order placed through the API.
 *
 * Core's link names the cart item option the file was uploaded to; an order placed through the API has none.
 * Its photo's link names the stored file instead (order_file, see PhotoEntry) with the same secret key. A link
 * with an id goes to core as before.
 */
class DownloadPhotoOfOrderPlugin
{
    /**
     * Takes the photo download and core's forward.
     *
     * @param PhotoDownload $photoDownload
     * @param ForwardFactory $forwardFactory
     */
    public function __construct(
        private readonly PhotoDownload $photoDownload,
        private readonly ForwardFactory $forwardFactory,
    ) {
    }

    /**
     * Serves a photo link of an order without a cart; core answers every other link.
     *
     * @param DownloadCustomOption $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundExecute(DownloadCustomOption $subject, callable $proceed): mixed
    {
        $request = $subject->getRequest();
        $file = (string) $request->getParam(PhotoEntry::FILE_PARAM, '');
        if ($file === '' || $request->getParam('id')) {
            return $proceed();
        }
        $response = $this->photoDownload->response($file, (string) $request->getParam('key', ''));
        return $response ?? $this->forwardFactory->create()->forward('noroute');
    }
}
