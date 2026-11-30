<?php

use FirstlightUI\ShareReceiver\Events\ShareReceived;
use FirstlightUI\ShareReceiver\Events\SharesArrived;
use FirstlightUI\ShareReceiver\Facades\ShareReceiver;
use FirstlightUI\ShareReceiver\SharedItemKind;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->inbox = sys_get_temp_dir().'/share-receiver-'.bin2hex(random_bytes(4));
    mkdir($this->inbox);
    ShareReceiver::useInboxPath($this->inbox);
});

afterEach(function () {
    File::deleteDirectory($this->inbox);
});

/**
 * Writes a share the way the native sides do: files beside a share.json.
 *
 * @param  list<array<string, mixed>>  $items  each file item may carry 'contents'
 */
function writeShare(string $inbox, string $id, array $items, ?string $directory = null): void
{
    $path = $inbox.'/'.($directory ?? $id);
    mkdir($path);

    foreach ($items as $i => $item) {
        if (($item['kind'] ?? null) === 'file' && isset($item['contents'])) {
            file_put_contents($path.'/'.$item['file'], $item['contents']);
            unset($items[$i]['contents']);
        }
    }

    file_put_contents($path.'/share.json', json_encode([
        'version' => 1,
        'id' => $id,
        'receivedAt' => (int) substr($id, 0, 13),
        'platform' => 'android',
        'skipped' => 1,
        'items' => $items,
    ]));
}

it('lists shares oldest first and keeps each share in the order it was shared', function () {
    // Written newest first, so directory order would be wrong.
    writeShare($this->inbox, '1764460800500-0000000b', [['kind' => 'text', 'text' => 'second share']]);
    writeShare($this->inbox, '1764460800100-ffffffff', [
        ['kind' => 'file', 'file' => '000-b.pdf', 'name' => 'b.pdf', 'mimeType' => 'application/pdf', 'contents' => 'pdf'],
        ['kind' => 'url', 'url' => 'https://example.com', 'title' => 'Example'],
        ['kind' => 'file', 'file' => '001-a.jpg', 'name' => 'a.jpg', 'mimeType' => 'image/jpeg', 'contents' => 'jpeg!'],
    ]);

    $shares = ShareReceiver::pending();

    expect(array_map(fn ($s) => $s->id, $shares))->toBe(['1764460800100-ffffffff', '1764460800500-0000000b']);

    $first = $shares[0];
    expect(array_map(fn ($i) => $i->kind, $first->items))->toBe([SharedItemKind::File, SharedItemKind::Url, SharedItemKind::File])
        ->and($first->items[0]->name)->toBe('b.pdf')
        ->and($first->items[2]->path)->toBe($this->inbox.'/1764460800100-ffffffff/001-a.jpg')
        ->and($first->items[2]->size)->toBe(5)
        ->and($first->items[2]->isImage())->toBeTrue()
        ->and($first->items[1]->title)->toBe('Example')
        ->and(array_map(fn ($i) => $i->name, $first->files()))->toBe(['b.pdf', 'a.jpg'])
        ->and($first->skipped)->toBe(1)
        ->and($first->receivedAt->getTimestampMs())->toBe(1764460800100);
});

it('keeps a claimed share and its files until the app deletes it', function () {
    $id = '1764460800100-0000000a';
    writeShare($this->inbox, $id, [['kind' => 'file', 'file' => '000-scan.pdf', 'name' => 'scan.pdf', 'mimeType' => 'application/pdf', 'contents' => 'x']]);

    $claimed = ShareReceiver::claim($id);

    expect($claimed?->claimed)->toBeTrue()
        ->and(ShareReceiver::pending())->toBe([])
        ->and(ShareReceiver::all())->toHaveCount(1)
        ->and(file_exists($claimed->items[0]->path))->toBeTrue();

    expect(ShareReceiver::release($id))->toBeTrue()
        ->and(ShareReceiver::pending())->toHaveCount(1);

    expect(ShareReceiver::delete($id))->toBeTrue()
        ->and(is_dir($this->inbox.'/'.$id))->toBeFalse()
        ->and(ShareReceiver::all())->toBe([])
        ->and(ShareReceiver::delete($id))->toBeTrue();
});

it('ignores shares still being written and files outside the share', function () {
    writeShare($this->inbox, '1764460800100-0000000a', [['kind' => 'text', 'text' => 'half']], '.1764460800100-0000000a.partial');
    writeShare($this->inbox, '1764460800200-0000000b', [
        ['kind' => 'file', 'file' => '../escape.txt', 'name' => 'escape.txt'],
        ['kind' => 'file', 'file' => 'share.json', 'name' => 'manifest'],
        ['kind' => 'file', 'file' => '000-missing.pdf', 'name' => 'missing.pdf'],
        ['kind' => 'url'],
        ['kind' => 'text', 'text' => 'kept'],
    ]);
    file_put_contents($this->inbox.'/escape.txt', 'secret');

    $shares = ShareReceiver::all();

    expect($shares)->toHaveCount(1)
        ->and($shares[0]->items)->toHaveCount(1)
        ->and($shares[0]->items[0]->text)->toBe('kept')
        ->and($shares[0]->items[0]->index)->toBe(4);
});

it('refuses to delete anything that is not a share id', function () {
    ShareReceiver::delete('../'.basename($this->inbox));
})->throws(InvalidArgumentException::class);

it('announces each pending share once, when the native side says shares arrived', function () {
    writeShare($this->inbox, '1764460800100-0000000a', [['kind' => 'text', 'text' => 'one'], ['kind' => 'text', 'text' => 'two']]);
    writeShare($this->inbox, '1764460800200-0000000b', [['kind' => 'text', 'text' => 'claimed']]);
    ShareReceiver::claim('1764460800200-0000000b');

    $received = [];
    Event::listen(ShareReceived::class, function (ShareReceived $e) use (&$received) {
        $received[] = [$e->shareId, $e->itemCount];
    });

    event(new SharesArrived);
    event(new SharesArrived);

    expect($received)->toBe([['1764460800100-0000000a', 2]]);

    writeShare($this->inbox, '1764460800300-0000000c', [['kind' => 'url', 'url' => 'https://example.com']]);
    event(new SharesArrived);

    expect($received)->toBe([['1764460800100-0000000a', 2], ['1764460800300-0000000c', 1]]);
});

it('has no inbox without a native side', function () {
    ShareReceiver::useInboxPath(null);

    expect(ShareReceiver::inboxPath())->toBeNull()
        ->and(ShareReceiver::pending())->toBe([]);
});
