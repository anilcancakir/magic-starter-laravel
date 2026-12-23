<?php

namespace AnilcanCakir\MagicStarter\Tests\Http;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Support\KeyedHash;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\SanctumServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An IPv6 client is routinely handed a whole /64, so a limiter keyed on the full
 * address gives one host 2^64 fresh buckets: guesses against one account, or
 * confirmation mail to one inbox, are then not bounded at all. Every named limiter
 * that keys on the source address collapses an IPv6 address to its /64; an IPv4
 * address is untouched.
 */
final class RateLimiterAddressKeyTest extends TestCase
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            // The code limiter reads the bearer, if one is sent.
            SanctumServiceProvider::class,
            ...parent::getPackageProviders($app),
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // The two-factor limiter decrypts the challenge it counts.
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function addressKeyedLimiters(): array
    {
        return [
            'login' => ['magic-starter-auth-login', 'POST', '/auth/login'],
            'register' => ['magic-starter-auth-register', 'POST', '/auth/register'],
            'social' => ['magic-starter-auth-social', 'POST', '/auth/social/google/token'],
            'password reset' => ['magic-starter-auth-password-reset', 'POST', '/auth/forgot-password'],
            'two factor challenge' => ['magic-starter-2fa-challenge', 'POST', '/auth/two-factor-challenge'],
            'guest auth' => ['magic-starter-guest-auth', 'POST', '/auth/guest'],
            'otp send' => ['magic-starter-otp', 'POST', '/auth/otp/send'],
            'otp verify' => ['magic-starter-otp', 'POST', '/auth/otp/verify'],
            'settings' => ['magic-starter-settings', 'GET', '/settings'],
            'releases' => ['magic-starter-releases', 'GET', '/releases'],
            'email verification, signed out' => ['magic-starter-email-verification', 'POST', '/auth/email/verification-notification'],
            'push test, signed out' => ['magic-starter-push-test', 'POST', '/push/test'],
            'support, signed out' => ['magic-starter-support', 'GET', '/support/conversations'],
            'support public, submission' => ['magic-starter-support-public', 'POST', '/support/public'],
            'newsletter unsubscribe' => ['magic-starter-newsletter-unsubscribe', 'POST', '/newsletter/unsubscribe/abc'],
            'newsletter unsubscribe page' => ['magic-starter-newsletter-unsubscribe-page', 'GET', '/newsletter/unsubscribe/abc'],
        ];
    }

    #[DataProvider('addressKeyedLimiters')]
    public function test_two_ipv6_addresses_in_one_64_share_every_bucket(string $name, string $method, string $path): void
    {
        $this->assertSame(
            $this->keysFor($name, $method, $path, '2001:db8:1:2:aaaa::1'),
            $this->keysFor($name, $method, $path, '2001:db8:1:2:bbbb::9'),
            "{$name} must not hand a fresh bucket to each address of one /64.",
        );
    }

    #[DataProvider('addressKeyedLimiters')]
    public function test_a_different_64_has_its_own_bucket(string $name, string $method, string $path): void
    {
        $this->assertNotSame(
            $this->keysFor($name, $method, $path, '2001:db8:1:2:aaaa::1'),
            $this->keysFor($name, $method, $path, '2001:db8:1:3::1'),
            "{$name} must still tell two networks apart.",
        );
    }

    #[DataProvider('addressKeyedLimiters')]
    public function test_ipv4_is_still_keyed_per_address(string $name, string $method, string $path): void
    {
        $this->assertNotSame(
            $this->keysFor($name, $method, $path, '203.0.113.7'),
            $this->keysFor($name, $method, $path, '203.0.113.8'),
            "{$name} must keep one bucket per IPv4 address.",
        );
    }

    public function test_the_public_thread_read_collapses_ipv6_too(): void
    {
        $a = $this->keysFor('magic-starter-support-public', 'GET', '/support/public/threads/tok', '2001:db8:1:2:aaaa::1', thread: 'tok');
        $b = $this->keysFor('magic-starter-support-public', 'GET', '/support/public/threads/tok', '2001:db8:1:2:bbbb::9', thread: 'tok');
        $c = $this->keysFor('magic-starter-support-public', 'GET', '/support/public/threads/tok', '2001:db8:1:3::1', thread: 'tok');

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
        $this->assertStringStartsWith('read|', $a[0]);
    }

    public function test_the_ipv4_key_is_the_address_itself(): void
    {
        $this->assertSame(
            ['ip|203.0.113.7', '203.0.113.7|' . KeyedHash::of('a@example.test')],
            $this->keysFor('magic-starter-auth-login', 'POST', '/auth/login', '203.0.113.7'),
        );
    }

    /**
     * A limiter runs before validation, so a field can still be of any JSON type.
     */
    #[DataProvider('addressKeyedLimiters')]
    public function test_a_field_sent_as_an_array_is_counted_as_a_missing_one(string $name, string $method, string $path): void
    {
        $fields = ['email', 'phone', 'device_id', 'two_factor_token'];

        $this->assertSame(
            $this->keysFor($name, $method, $path, '203.0.113.7', input: array_fill_keys($fields, '')),
            $this->keysFor($name, $method, $path, '203.0.113.7', input: array_fill_keys($fields, ['a'])),
        );
    }

    /**
     * The endpoints fold the address, so a key on the typed letters gives every spelling of one account its own bucket.
     */
    public function test_every_spelling_of_one_email_shares_a_bucket(): void
    {
        $limiters = [
            'magic-starter-auth-login' => '/auth/login',
            'magic-starter-auth-password-reset' => '/auth/forgot-password',
            'magic-starter-support-public' => '/support/public',
        ];

        foreach ($limiters as $name => $path) {
            $this->assertSame(
                $this->keysFor($name, 'POST', $path, '203.0.113.7'),
                $this->keysFor($name, 'POST', $path, '203.0.113.7', input: ['email' => ' A@Example.TEST ']),
                "{$name} must not hand a fresh bucket to each spelling of one address.",
            );
        }
    }

    /**
     * A database that compares by letters finds one account under each of these.
     */
    #[DataProvider('spellings')]
    public function test_a_spelling_opens_no_bucket_of_its_own(string $email): void
    {
        foreach (['magic-starter-auth-login' => '/auth/login', 'magic-starter-auth-password-reset' => '/auth/forgot-password'] as $name => $path) {
            $this->assertSame(
                $this->keysFor($name, 'POST', $path, '203.0.113.7'),
                $this->keysFor($name, 'POST', $path, '203.0.113.7', input: ['email' => $email]),
                $name,
            );
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function spellings(): array
    {
        return [
            'an accent' => ['á@example.test'],
            'a mark of its own' => ["a\u{0301}@example.test"],
            'a character that is not drawn' => ["a\u{034F}\u{200D}@example.test"],
        ];
    }

    public function test_an_address_has_a_limit_over_every_email(): void
    {
        foreach (['magic-starter-auth-login' => '/auth/login', 'magic-starter-auth-password-reset' => '/auth/forgot-password'] as $name => $path) {
            $first = $this->keysFor($name, 'POST', $path, '203.0.113.7', input: ['email' => 'one@example.test']);
            $second = $this->keysFor($name, 'POST', $path, '203.0.113.7', input: ['email' => 'two@example.test']);

            $this->assertSame(['ip|203.0.113.7'], array_values(array_intersect($first, $second)), $name);
        }
    }

    public function test_two_addresses_that_differ_by_an_accent_write_to_support_on_their_own(): void
    {
        $first = $this->keysFor('magic-starter-support-public', 'POST', '/support/public', '203.0.113.7', input: ['email' => 'jose@example.test']);
        $second = $this->keysFor('magic-starter-support-public', 'POST', '/support/public', '203.0.113.7', input: ['email' => 'josé@example.test']);

        $this->assertSame(['ip|203.0.113.7'], array_values(array_intersect($first, $second)));
    }

    public function test_a_guest_device_id_has_a_limit_of_the_address_beside_it(): void
    {
        $first = $this->keysFor('magic-starter-guest-auth', 'POST', '/auth/guest', '203.0.113.7', input: ['device_id' => 'one']);
        $second = $this->keysFor('magic-starter-guest-auth', 'POST', '/auth/guest', '203.0.113.7', input: ['device_id' => 'two']);

        $this->assertSame(['guest-ip|203.0.113.7'], array_values(array_intersect($first, $second)));
    }

    /**
     * A limiter key can end up in a log or a cache listing, so the code has no
     * part in it, not even as a hash of six digits.
     */
    public function test_the_otp_guess_key_follows_the_send_and_not_the_code(): void
    {
        $guessKey = fn (): string => $this->keysFor('magic-starter-otp', 'POST', '/auth/otp/verify', '203.0.113.7')[1];

        Cache::put(CacheOtpVerifier::key('+905550000000'), '482913', 300);
        $without = $guessKey();
        Cache::put(CacheOtpVerifier::sendKey('+905550000000'), 'first-send', 300);
        $first = $guessKey();
        Cache::forget(CacheOtpVerifier::key('+905550000000'));
        $used = $guessKey();
        Cache::put(CacheOtpVerifier::sendKey('+905550000000'), 'second-send', 300);

        $this->assertStringStartsWith('203.0.113.7|verify|', $without);
        $this->assertSame($without . '|first-send', $first);
        $this->assertSame($first, $used);
        $this->assertSame($without . '|second-send', $guessKey());
    }

    /**
     * A phone is a cache key as typed, and a store may refuse one with a NUL
     * byte or of any length, which would answer 500 instead of the 422.
     */
    public function test_a_malformed_phone_never_reaches_the_cache(): void
    {
        Cache::shouldReceive('get')->never();

        foreach (["+90555\0000", '+' . str_repeat('9', 5000), 'phone'] as $phone) {
            $keys = $this->keysFor('magic-starter-otp', 'POST', '/auth/otp/verify', '203.0.113.7', input: [
                'phone' => $phone,
            ]);

            $this->assertStringStartsWith('203.0.113.7|verify|', $keys[1]);
        }
    }

    /**
     * A limiter key reaches the cache as it is once an application turns the framework's hashing of it off.
     */
    public function test_no_limiter_key_holds_what_the_client_typed_about_a_person(): void
    {
        $keys = implode("\n", [
            ...$this->keysFor('magic-starter-auth-login', 'POST', '/auth/login', '203.0.113.7'),
            ...$this->keysFor('magic-starter-auth-password-reset', 'POST', '/auth/forgot-password', '203.0.113.7'),
            ...$this->keysFor('magic-starter-guest-auth', 'POST', '/auth/guest', '203.0.113.7'),
            ...$this->keysFor('magic-starter-otp', 'POST', '/auth/otp/send', '203.0.113.7'),
            ...$this->keysFor('magic-starter-otp', 'POST', '/auth/otp/send', '203.0.113.7', input: ['phone' => null]),
            ...$this->keysFor('magic-starter-otp', 'POST', '/auth/otp/verify', '203.0.113.7'),
            ...$this->keysFor('magic-starter-support-public', 'POST', '/support/public', '203.0.113.7'),
        ]);

        foreach (['a@example.test', '905550000000', 'device-1'] as $typed) {
            $this->assertStringNotContainsString($typed, $keys);
        }
    }

    /**
     * @param  array<string, mixed>  $input  replaces the default fields it names
     * @return list<string>
     */
    private function keysFor(
        string $name,
        string $method,
        string $path,
        string $address,
        ?string $thread = null,
        array $input = [],
    ): array {
        $limiter = RateLimiter::limiter($name);

        $this->assertNotNull($limiter, "The `{$name}` limiter is not registered.");

        $request = Request::create($path, $method, [
            'email' => 'a@example.test',
            'phone' => '+905550000000',
            'device_id' => 'device-1',
            'two_factor_token' => 'token-1',
            ...$input,
        ], [], [], ['REMOTE_ADDR' => $address]);

        if ($thread !== null) {
            $route = new Route($method, '/support/public/threads/{token}', fn () => null);
            $route->bind($request);
            $request->setRouteResolver(fn () => $route);
        }

        return array_map(
            static fn (Limit $limit): string => (string) $limit->key,
            Arr::wrap($limiter($request)),
        );
    }
}
