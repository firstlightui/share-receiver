<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver;

use FirstlightUI\ShareReceiver\Console\CompileShareReceiverCommand;
use FirstlightUI\ShareReceiver\Events\SharesArrived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Mobile\Events\App\AppForegrounded;
use Native\Mobile\Events\Screen\ScreenMounted;

final class ShareReceiverServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/share-receiver.php', 'share-receiver');

        $this->app->singleton(ShareReceiver::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/share-receiver.php' => config_path('share-receiver.php'),
        ], 'share-receiver-config');

        // Shares written while PHP was not running, or by the iOS extension, which runs in a process
        // of its own, are announced once a screen is up and whenever the app comes forward.
        // Listening on the native router's own event keeps queue workers and other lanes, which
        // boot the app too, from announcing.
        $launched = false;

        Event::listen(ScreenMounted::class, function () use (&$launched): void {
            if (! $launched) {
                $launched = true;
                $this->app->make(ShareReceiver::class)->announce();
            }
        });

        Event::listen(AppForegrounded::class, function (): void {
            $this->app->make(ShareReceiver::class)->announce();
        });

        Event::listen(SharesArrived::class, function (): void {
            $this->app->make(ShareReceiver::class)->announce();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([CompileShareReceiverCommand::class]);
        }
    }
}
