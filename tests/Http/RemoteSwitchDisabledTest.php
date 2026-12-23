<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Http\Middleware\EnforceRemoteSwitch;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitchRegistry;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

/**
 * Without the feature a host sees none of it, and its registrations at boot stay harmless.
 */
class RemoteSwitchDisabledTest extends TestCase
{
    public function test_the_middleware_alias_is_not_registered(): void
    {
        $this->assertArrayNotHasKey('remote-switch', $this->app->make(Router::class)->getMiddleware());
    }

    public function test_settings_keeps_its_shape_and_its_cache_headers(): void
    {
        $this->app->make(RemoteSwitchRegistry::class)->define('photo_upload', 'Photo upload', true);

        $response = $this->getJson('/settings')->assertOk()->assertJsonMissingPath('switches');

        $this->assertFalse($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame([], $response->baseResponse->getVary());
    }

    public function test_a_route_that_names_the_middleware_class_passes_without_a_table(): void
    {
        $this->app->make(RemoteSwitchRegistry::class)->define('photo_upload', 'Photo upload', true);
        Route::post('/photos', static fn () => response()->json(['stored' => true]))
            ->middleware(EnforceRemoteSwitch::class . ':photo_upload');

        $this->postJson('/photos')->assertOk();
    }
}
