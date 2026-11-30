<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Native\Mobile\Events\Concerns\BroadcastsGlobally;

/**
 * The native side wrote a share while the app was running. The service provider answers it by
 * announcing new shares; apps listen for ShareReceived instead.
 *
 * @internal
 */
final class SharesArrived implements BroadcastsGlobally
{
    use Dispatchable;
}
