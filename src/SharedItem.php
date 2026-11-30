<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver;

/**
 * One item of a share: a file, a link or some text, in the position it had in the share sheet.
 *
 * A file's `path` points into the inbox and stays there until the app deletes the share.
 */
final readonly class SharedItem
{
    public function __construct(
        public SharedItemKind $kind,
        public int $index,
        public ?string $path = null,
        public ?string $name = null,
        public ?string $mimeType = null,
        public ?int $size = null,
        public ?string $url = null,
        public ?string $text = null,
        public ?string $title = null,
    ) {}

    public function isFile(): bool
    {
        return $this->kind === SharedItemKind::File;
    }

    public function isUrl(): bool
    {
        return $this->kind === SharedItemKind::Url;
    }

    public function isText(): bool
    {
        return $this->kind === SharedItemKind::Text;
    }

    public function isImage(): bool
    {
        return $this->isFile() && str_starts_with((string) $this->mimeType, 'image/');
    }

    /**
     * @return array{kind: string, index: int, path: ?string, name: ?string, mimeType: ?string, size: ?int, url: ?string, text: ?string, title: ?string}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'index' => $this->index,
            'path' => $this->path,
            'name' => $this->name,
            'mimeType' => $this->mimeType,
            'size' => $this->size,
            'url' => $this->url,
            'text' => $this->text,
            'title' => $this->title,
        ];
    }
}
