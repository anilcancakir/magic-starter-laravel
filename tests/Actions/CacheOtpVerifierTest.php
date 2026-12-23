<?php

namespace AnilcanCakir\MagicStarter\Tests\Actions;

use AnilcanCakir\MagicStarter\Actions\CacheOtpVerifier;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

class CacheOtpVerifierTest extends TestCase
{
    private const PHONE = '+905554443322';

    private const CODE = '123456';

    /**
     * Test that OTP can be verified and is consumed after use.
     */
    public function test_otp_verification_consumes_value(): void
    {
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;

        $this->assertTrue($verifier->verify(self::PHONE, self::CODE));
        $this->assertFalse($verifier->verify(self::PHONE, self::CODE));
        $this->assertFalse(Cache::has(CacheOtpVerifier::key(self::PHONE)));
    }

    /**
     * A mistyped digit costs one guess, not the code.
     */
    public function test_a_wrong_guess_leaves_the_code_usable(): void
    {
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;

        $this->assertFalse($verifier->verify(self::PHONE, '654321'));
        $this->assertTrue($verifier->verify(self::PHONE, self::CODE));
    }

    /**
     * The routes give one address the configured guesses; from all addresses
     * together a code stands twice as many.
     */
    public function test_the_code_is_dead_after_twice_the_configured_wrong_guesses(): void
    {
        config(['magic-starter.otp.max_guesses' => 3]);
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;

        foreach (range(1, 6) as $ignored) {
            $this->assertFalse($verifier->verify(self::PHONE, '654321'));
        }

        $this->assertFalse($verifier->verify(self::PHONE, self::CODE));
    }

    public function test_the_last_allowed_guess_may_still_be_right(): void
    {
        config(['magic-starter.otp.max_guesses' => 3]);
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;

        foreach (range(1, 5) as $ignored) {
            $this->assertFalse($verifier->verify(self::PHONE, '654321'));
        }

        $this->assertTrue($verifier->verify(self::PHONE, self::CODE));
    }

    /**
     * The second submission starts right after the first one read the stored
     * code, which is the moment two requests can both hold a right guess.
     */
    public function test_two_concurrent_right_guesses_pass_once(): void
    {
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;
        $second = null;

        Event::listen(CacheHit::class, function (CacheHit $event) use ($verifier, &$second): void {
            if ($event->key === CacheOtpVerifier::key(self::PHONE) && $second === null) {
                $second = false;
                $second = $verifier->verify(self::PHONE, self::CODE);
            }
        });

        $first = $verifier->verify(self::PHONE, self::CODE);

        $this->assertTrue($second);
        $this->assertFalse($first);
    }

    /**
     * The new code arrives right after the verifier read the old one, so the
     * delete that spends the old one must not take it along.
     */
    public function test_a_code_sent_during_a_verify_survives_it(): void
    {
        Cache::put(CacheOtpVerifier::key(self::PHONE), self::CODE, 300);

        $verifier = new CacheOtpVerifier;
        $resent = false;

        Event::listen(CacheHit::class, function (CacheHit $event) use (&$resent): void {
            if ($event->key === CacheOtpVerifier::key(self::PHONE) && ! $resent) {
                $resent = true;
                Cache::put(CacheOtpVerifier::key(self::PHONE), '654321', 300);
            }
        });

        $this->assertTrue($verifier->verify(self::PHONE, self::CODE));
        $this->assertTrue($verifier->verify(self::PHONE, '654321'));
    }

    /**
     * A cache key turns up in logs and traces, so it names nobody.
     */
    public function test_no_cache_key_holds_the_recipient(): void
    {
        $keys = [];
        Event::listen([CacheHit::class, CacheMissed::class, KeyWritten::class], function (CacheEvent $event) use (&$keys): void {
            $keys[] = $event->key;
        });

        foreach ([self::PHONE, 'ada@example.com'] as $recipient) {
            Cache::put(CacheOtpVerifier::key($recipient), self::CODE, 300);
            Cache::put(CacheOtpVerifier::sendKey($recipient), 'send', 300);
            $this->assertTrue((new CacheOtpVerifier)->verify($recipient, self::CODE));
        }

        $keys = implode("\n", $keys);
        $this->assertStringContainsString('otp_', $keys);

        foreach ([self::PHONE, ltrim(self::PHONE, '+'), 'ada@example.com'] as $recipient) {
            $this->assertStringNotContainsString($recipient, $keys);
            $this->assertStringNotContainsString(hash('sha256', $recipient), $keys, 'A plain hash can be guessed back.');
        }
    }

    public function test_an_unknown_recipient_never_passes(): void
    {
        $this->assertFalse((new CacheOtpVerifier)->verify('ada@example.com', self::CODE));
    }
}
