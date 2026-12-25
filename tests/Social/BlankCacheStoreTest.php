<?php

namespace AnilcanCakir\MagicStarter\Tests\Social;

use AnilcanCakir\MagicStarter\Social\AppleNotificationVerifier;
use AnilcanCakir\MagicStarter\Social\SocialFlowStore;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A `MAGIC_STARTER_SOCIAL_CACHE_STORE` that is present but empty reads as `''`, which is no store name: it means
 * the default store, as an absent key does. The token verifier and the key set share the resolution tested here.
 */
class BlankCacheStoreTest extends TestCase
{
    /**
     * @return array<string, array{string|null}>
     */
    public static function unsetValues(): array
    {
        return [
            'absent' => [null],
            'empty' => [''],
            'spaces' => ['  '],
        ];
    }

    #[DataProvider('unsetValues')]
    public function test_the_flow_store_uses_the_default_store(?string $value): void
    {
        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        config()->set('magic-starter.social.cache_store', $value);
        $store = $this->app->make(SocialFlowStore::class);

        $token = $store->put('probe', ['provider' => 'google'], 60);

        $this->assertSame('google', $store->pull('probe', $token, 60)['provider'] ?? null);
    }

    #[DataProvider('unsetValues')]
    public function test_a_provider_notification_is_claimed_in_the_default_store(?string $value): void
    {
        config()->set('magic-starter.social.cache_store', $value);
        $verifier = $this->app->make(AppleNotificationVerifier::class);

        $this->assertTrue($verifier->claim('jti-1'));
        $this->assertFalse($verifier->claim('jti-1'));
    }
}
