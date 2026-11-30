<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver;

use Carbon\CarbonImmutable;
use FirstlightUI\ShareReceiver\Events\ShareReceived;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * PHP side of the share-receiver native plugin.
 *
 * The native side writes each share into an inbox directory on the device, complete or not at all,
 * with its files copied in. Nothing here or there deletes a share except delete(), so a share
 * outlives the screen that shows it, an upload that reads its files, and a restart of the app.
 *
 * - pending() lists the shares no screen has claimed yet, oldest first.
 * - claim() takes a share out of pending() while the app works on it; release() puts it back.
 * - delete() removes a share and its files, once the app is done with them.
 */
final class ShareReceiver
{
    /** Matches the native side: receipt time in milliseconds, then 8 random hex digits. */
    public const string ID_PATTERN = '/^\d{13}-[0-9a-f]{8}$/';

    /** The share's description, which the native side writes last. */
    public const string MANIFEST = 'share.json';

    /** Present while a share is claimed. */
    public const string CLAIM_MARKER = '.claimed';

    private ?string $inboxPath;

    /** @var array<string, true> Shares already announced by this PHP process. */
    private array $announced = [];

    public function __construct(private readonly Filesystem $files, ?string $inboxPath = null)
    {
        $this->inboxPath = $inboxPath;
    }

    /**
     * The directory that holds received shares, or null when there is no native side to ask, such
     * as in tests or under `php artisan serve`.
     */
    public function inboxPath(): ?string
    {
        if ($this->inboxPath !== null) {
            return $this->inboxPath;
        }

        if (! function_exists('nativephp_call')) {
            return null;
        }

        $response = nativephp_call('ShareReceiver.Inbox', '{}');
        $decoded = is_string($response) ? json_decode($response, true) : null;
        $path = is_array($decoded) ? ($decoded['path'] ?? $decoded['data']['path'] ?? null) : null;

        return $this->inboxPath = is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * Use another inbox directory, such as a temporary one in tests.
     */
    public function useInboxPath(?string $path): void
    {
        $this->inboxPath = $path;
        $this->announced = [];
    }

    /**
     * Shares no screen has claimed yet, oldest first.
     *
     * @return list<Share>
     */
    public function pending(): array
    {
        return array_values(array_filter($this->all(), fn (Share $share) => ! $share->claimed));
    }

    /**
     * Every share in the inbox, claimed or not, oldest first. Use it to find shares an
     * interrupted upload left claimed.
     *
     * @return list<Share>
     */
    public function all(): array
    {
        $inbox = $this->inboxPath();

        if ($inbox === null || ! $this->files->isDirectory($inbox)) {
            return [];
        }

        $ids = array_filter(
            array_map('basename', $this->files->directories($inbox)),
            fn (string $id) => preg_match(self::ID_PATTERN, $id) === 1,
        );

        // Ids start with the receipt time in fixed-width milliseconds, so they sort by time.
        sort($ids, SORT_STRING);

        $shares = [];

        foreach ($ids as $id) {
            $share = $this->read($inbox, $id);

            if ($share !== null) {
                $shares[] = $share;
            }
        }

        return $shares;
    }

    public function find(string $id): ?Share
    {
        $inbox = $this->inboxPath();

        if ($inbox === null || preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }

        return $this->read($inbox, $id);
    }

    /**
     * Take a share out of pending() while the app works on it, and return it. Its files stay
     * until delete(). Null when there is no such share.
     */
    public function claim(string $id): ?Share
    {
        $directory = $this->directory($id);

        if ($directory === null) {
            return null;
        }

        $this->files->put($directory.'/'.self::CLAIM_MARKER, (string) time());

        return $this->find($id);
    }

    /**
     * Put a claimed share back into pending(), such as after an upload failed for good.
     */
    public function release(string $id): bool
    {
        $directory = $this->directory($id);

        if ($directory === null) {
            return false;
        }

        $this->files->delete($directory.'/'.self::CLAIM_MARKER);

        return true;
    }

    /**
     * Remove a share and its files. Call it once the app is done with them: uploaded, copied
     * elsewhere, or dismissed by the person. Deleting a share that is gone succeeds.
     */
    public function delete(string $id): bool
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException("[{$id}] is not a share id.");
        }

        $inbox = $this->inboxPath();

        if ($inbox === null) {
            return false;
        }

        $directory = $inbox.'/'.$id;

        if ($this->files->isDirectory($directory)) {
            $this->files->deleteDirectory($directory);
        }

        unset($this->announced[$id]);

        return ! $this->files->exists($directory);
    }

    /**
     * Fire ShareReceived once for each pending share this PHP process has not announced, oldest
     * first, and return how many fired. The service provider calls this when the first screen of
     * a launch mounts, when the app comes back to the foreground, and when the native side
     * writes a share while the app runs, so apps rarely need to.
     */
    public function announce(): int
    {
        $fired = 0;

        foreach ($this->pending() as $share) {
            if (isset($this->announced[$share->id])) {
                continue;
            }

            $this->announced[$share->id] = true;
            event(new ShareReceived($share->id, count($share->items)));
            $fired++;
        }

        return $fired;
    }

    private function directory(string $id): ?string
    {
        $inbox = $this->inboxPath();

        if ($inbox === null || preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }

        $directory = $inbox.'/'.$id;

        return $this->files->isFile($directory.'/'.self::MANIFEST) ? $directory : null;
    }

    private function read(string $inbox, string $id): ?Share
    {
        $directory = $inbox.'/'.$id;
        $manifest = $directory.'/'.self::MANIFEST;

        if (! $this->files->isFile($manifest)) {
            return null;
        }

        $data = json_decode($this->files->get($manifest), true);

        if (! is_array($data) || ! is_array($data['items'] ?? null)) {
            Log::warning("share-receiver skipped share [{$id}], whose share.json it could not read.");

            return null;
        }

        $items = [];

        foreach (array_values($data['items']) as $index => $item) {
            $parsed = is_array($item) ? $this->item($directory, $index, $item) : null;

            if ($parsed !== null) {
                $items[] = $parsed;
            }
        }

        $receivedAt = is_int($data['receivedAt'] ?? null)
            ? CarbonImmutable::createFromTimestampMs($data['receivedAt'])
            : CarbonImmutable::createFromTimestampMs((int) substr($id, 0, 13));

        return new Share(
            id: $id,
            receivedAt: $receivedAt,
            items: $items,
            claimed: $this->files->exists($directory.'/'.self::CLAIM_MARKER),
            skipped: is_int($data['skipped'] ?? null) ? $data['skipped'] : 0,
            platform: is_string($data['platform'] ?? null) ? $data['platform'] : '',
        );
    }

    /**
     * @param  array<mixed>  $item
     */
    private function item(string $directory, int $index, array $item): ?SharedItem
    {
        $kind = SharedItemKind::tryFrom(is_string($item['kind'] ?? null) ? $item['kind'] : '');
        $string = fn (string $key): ?string => is_string($item[$key] ?? null) ? $item[$key] : null;

        return match ($kind) {
            SharedItemKind::File => $this->file($directory, $index, $item, $string),
            SharedItemKind::Url => $string('url') === null ? null : new SharedItem(
                kind: $kind,
                index: $index,
                url: $string('url'),
                title: $string('title'),
            ),
            SharedItemKind::Text => $string('text') === null ? null : new SharedItem(
                kind: $kind,
                index: $index,
                text: $string('text'),
            ),
            null => null,
        };
    }

    /**
     * @param  array<mixed>  $item
     * @param  callable(string): ?string  $string
     */
    private function file(string $directory, int $index, array $item, callable $string): ?SharedItem
    {
        $file = $string('file');

        // Only a plain file name in the share's own directory.
        if ($file === null || $file !== basename($file) || $file === self::MANIFEST || str_starts_with($file, '.')) {
            return null;
        }

        $path = $directory.'/'.$file;

        if (! $this->files->isFile($path)) {
            return null;
        }

        return new SharedItem(
            kind: SharedItemKind::File,
            index: $index,
            path: $path,
            name: $string('name') ?? $file,
            mimeType: $string('mimeType') ?? 'application/octet-stream',
            size: $this->files->size($path),
        );
    }
}
