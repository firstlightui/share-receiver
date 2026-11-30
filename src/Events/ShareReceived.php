<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Native\Mobile\Events\Concerns\BroadcastsGlobally;

/**
 * A share is waiting in the inbox. It reaches the live screen's #[On] handlers and Laravel's
 * listeners, once per share and PHP process: when the first screen of a launch mounts, when the
 * app comes back to the foreground, or straight away when the app is running.
 *
 *     #[On(ShareReceived::class)]
 *     public function shared(string $shareId): void
 *     {
 *         $this->share = ShareReceiver::claim($shareId);
 *     }
 *
 * A share can arrive while another screen is live, and an event can be missed, such as by a
 * covered screen. Read ShareReceiver::pending() as a screen opens too; the event is a nudge.
 */
final class ShareReceived implements BroadcastsGlobally
{
    use Dispatchable;

    public function __construct(
        public string $shareId,
        public int $itemCount,
    ) {}
}
