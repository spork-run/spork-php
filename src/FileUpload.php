<?php

declare(strict_types=1);

namespace SporkRun;

/**
 * An extra file part for the multipart `*File` methods, passed inside `$params`
 * (e.g. `['bg_image_file' => new FileUpload($bytes, 'bg.jpg', 'image/jpeg')]` for
 * removeBackgroundFile, or `['watermark_file' => ...]` for imageTransformFile).
 */
final class FileUpload
{
    public function __construct(
        public readonly string $data,
        public readonly string $filename = 'upload',
        public readonly string $contentType = 'application/octet-stream',
    ) {
    }
}
