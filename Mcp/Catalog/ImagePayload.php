<?php

namespace Okay\Modules\Sviat\McpServer\Mcp\Catalog;

/**
 * Image bytes that passed the content check, ready for McpImageStore::store(). The constructor
 * re-checks what ends up in the file name, so a hand-built payload cannot carry a path or a script
 * extension to the disk.
 */
final readonly class ImagePayload
{
    public const array EXTENSIONS = ['jpg', 'png', 'gif', 'webp'];

    /**
     * @param string $extension from the detected content type: jpg, png, gif or webp
     * @param string $baseName file name stem matching [a-z0-9_-]*; empty means the store picks one
     * @param string $source where the bytes came from, for the audit log: URL host and path, or "file, N bytes"
     * @throws \InvalidArgumentException
     */
    public function __construct(
        public string $bytes,
        public string $extension,
        public string $baseName,
        public string $source = '',
    ) {
        if (!in_array($extension, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('image extension must be one of ' . implode(', ', self::EXTENSIONS));
        }
        if (preg_match('/^[a-z0-9_-]{0,100}\z/', $baseName) !== 1) {
            throw new \InvalidArgumentException('image base name must match [a-z0-9_-]{0,100}');
        }
    }

    /**
     * Audit entry of the write of this image; $file is the saved name, null in a dry run.
     *
     * @return array{image: array{source: string, file?: string}}
     */
    public function auditChanges(?string $file): array
    {
        return ['image' => ['source' => $this->source] + ($file === null ? [] : ['file' => $file])];
    }
}
