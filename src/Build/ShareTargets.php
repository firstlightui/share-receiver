<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Build;

use InvalidArgumentException;

/**
 * What the app accepts from the share sheet, read and checked from config/share-receiver.php.
 */
final readonly class ShareTargets
{
    /**
     * @param  list<string>  $fileTypes  MIME types, possibly with wildcards.
     */
    public function __construct(
        public array $fileTypes,
        public bool $urls,
        public bool $text,
        public int $maxItems,
        public ?string $open,
    ) {}

    /**
     * @param  array<mixed>  $config  The share-receiver config array.
     */
    public static function fromConfig(array $config): self
    {
        $accept = is_array($config['accept'] ?? null) ? $config['accept'] : [];
        $files = $accept['files'] ?? [];

        if (! is_array($files) || ! array_is_list($files)) {
            throw new InvalidArgumentException('share-receiver.accept.files must be a list of MIME types, such as [\'image/*\', \'application/pdf\'].');
        }

        foreach ($files as $type) {
            if (! is_string($type) || preg_match('#^(\*/\*|[a-z0-9][a-z0-9.+-]*/(\*|[a-z0-9][a-z0-9.+-]*))$#i', $type) !== 1) {
                throw new InvalidArgumentException('['.(is_string($type) ? $type : gettype($type)).'] in share-receiver.accept.files is not a MIME type.');
            }
        }

        $urls = (bool) ($accept['urls'] ?? false);
        $text = (bool) ($accept['text'] ?? false);

        if ($files === [] && ! $urls && ! $text) {
            throw new InvalidArgumentException('share-receiver.accept accepts nothing: list some files, or turn on urls or text.');
        }

        $maxItems = $config['max_items'] ?? 20;

        if (! is_int($maxItems) || $maxItems < 1 || $maxItems > 100) {
            throw new InvalidArgumentException('share-receiver.max_items must be a whole number from 1 to 100.');
        }

        $open = $config['open'] ?? null;

        if ($open !== null && (! is_string($open) || ! str_starts_with($open, '/') || str_starts_with($open, '//'))) {
            throw new InvalidArgumentException('share-receiver.open must be null or an app path starting with /, such as \'/inbox\'.');
        }

        return new self(array_values(array_unique(array_map('strtolower', $files))), $urls, $text, $maxItems, $open);
    }

    public function acceptsAnyFile(): bool
    {
        return in_array('*/*', $this->fileTypes, true);
    }

    /** Whether files of every image type are accepted. */
    public function acceptsImages(): bool
    {
        return $this->acceptsAnyFile() || in_array('image/*', $this->fileTypes, true);
    }

    public function acceptsVideos(): bool
    {
        return $this->acceptsAnyFile() || in_array('video/*', $this->fileTypes, true);
    }
}
