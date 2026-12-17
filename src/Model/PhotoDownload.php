<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\File\Mime;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Io\File as IoFile;
use Magento\Framework\Url\DecoderInterface;
use Magento\Sales\Model\Download;

/**
 * Answers the download link of a photo on an order placed through the API.
 *
 * The link names the stored file and its secret key, the first 20 characters of the sha256 of the file, as core
 * computes it for every uploaded option file. The file is served only when it lies in media/custom_options/order
 * and its content gives that key: the same proof core's own download asks for (the secret key), with the file in
 * place of the cart item option. Core's Download model sends the file.
 */
class PhotoDownload
{
    /**
     * Takes the media folder, core's download and its MIME reader.
     *
     * @param Filesystem $filesystem
     * @param Download $download
     * @param Mime $mime
     * @param DecoderInterface $urlDecoder core's decoder of what PhotoEntry's link encoded
     * @param IoFile $ioFile
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly Download $download,
        private readonly Mime $mime,
        private readonly DecoderInterface $urlDecoder,
        private readonly IoFile $ioFile,
    ) {
    }

    /**
     * Gives the file's download response, or null when the link names no such file.
     *
     * @param string $encodedPath the link's order_file parameter, encoded by core's URL encoder
     * @param string $key the link's key parameter
     * @return ResponseInterface|null
     */
    public function response(string $encodedPath, string $key): ?ResponseInterface
    {
        $path = (string) $this->urlDecoder->decode($encodedPath);
        if (!$this->isOrderFile($path) || strlen($key) !== 20) {
            return null;
        }
        $media = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        if (!$media->isFile($path) || !$media->isReadable($path)
            || !hash_equals(substr(hash('sha256', $media->readFile($path)), 0, 20), $key)
        ) {
            return null;
        }
        return $this->download->createResponse([
            'order_path' => $path,
            'quote_path' => $path,
            'title' => (string) ($this->ioFile->getPathInfo($path)['basename'] ?? ''),
            'type' => $this->mime->getMimeType($media->getAbsolutePath($path)),
        ]);
    }

    /**
     * Says whether a path is a file in the order folder, with no way out of it.
     *
     * Every step after the folder has to name a folder or a file: no "..", no "." and no empty step. Two dots
     * inside a name, as in artwork..final.png, lead nowhere else and are allowed.
     *
     * @param string $path
     * @return bool
     */
    private function isOrderFile(string $path): bool
    {
        $folder = PostedPhoto::ORDER_FOLDER . '/';
        if (!str_starts_with($path, $folder) || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', substr($path, strlen($folder))) as $step) {
            if ($step === '' || $step === '.' || $step === '..') {
                return false;
            }
        }
        return true;
    }
}
