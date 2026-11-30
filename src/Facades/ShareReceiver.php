<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Facades;

use FirstlightUI\ShareReceiver\Share;
use Illuminate\Support\Facades\Facade;

/**
 * @method static list<Share> pending()
 * @method static list<Share> all()
 * @method static Share|null find(string $id)
 * @method static Share|null claim(string $id)
 * @method static bool release(string $id)
 * @method static bool delete(string $id)
 * @method static int announce()
 * @method static string|null inboxPath()
 * @method static void useInboxPath(?string $path)
 *
 * @see \FirstlightUI\ShareReceiver\ShareReceiver
 */
final class ShareReceiver extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \FirstlightUI\ShareReceiver\ShareReceiver::class;
    }
}
