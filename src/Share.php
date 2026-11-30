<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver;

use Carbon\CarbonImmutable;

/**
 * Everything someone shared to the app in one go, in the order the share sheet gave it.
 *
 * A share waits in the inbox until the app deletes it. Claiming it only takes it out of
 * pending(), so a screen can let go of it, or the app restart, while its files are still in use.
 */
final readonly class Share
{
    /**
     * @param  list<SharedItem>  $items
     */
    public function __construct(
        public string $id,
        public CarbonImmutable $receivedAt,
        public array $items,
        public bool $claimed = false,
        public int $skipped = 0,
        public string $platform = '',
    ) {}

    /**
     * @return list<SharedItem>
     */
    public function files(): array
    {
        return array_values(array_filter($this->items, fn (SharedItem $item) => $item->isFile()));
    }

    /**
     * @return list<SharedItem>
     */
    public function urls(): array
    {
        return array_values(array_filter($this->items, fn (SharedItem $item) => $item->isUrl()));
    }

    /**
     * @return list<SharedItem>
     */
    public function texts(): array
    {
        return array_values(array_filter($this->items, fn (SharedItem $item) => $item->isText()));
    }

    /**
     * @return array{id: string, receivedAt: string, claimed: bool, skipped: int, platform: string, items: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'receivedAt' => $this->receivedAt->toIso8601String(),
            'claimed' => $this->claimed,
            'skipped' => $this->skipped,
            'platform' => $this->platform,
            'items' => array_map(fn (SharedItem $item) => $item->toArray(), $this->items),
        ];
    }
}
