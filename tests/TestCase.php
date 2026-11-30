<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Tests;

use FirstlightUI\ShareReceiver\ShareReceiverServiceProvider;
use Native\Mobile\NativeServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            NativeServiceProvider::class,
            ShareReceiverServiceProvider::class,
        ];
    }
}
