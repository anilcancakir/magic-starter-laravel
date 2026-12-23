<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The one-time codes a recipient is sent in the 24 hours from the first of them.
 *
 * One sender gets half of them, rounded up. Past them the recipient still gets
 * one code an hour, asked for by a sender that sent it none that day; the hour
 * is shared by all such senders, so a recipient is sent at most 24 codes more
 * however many addresses ask.
 *
 * The throttle middleware takes one limit or another, not one instead of
 * another, and hides its counts. So the `magic-starter-otp` limiter asks
 * {@see self::enforce()}, and the send counts itself with {@see self::spend()}
 * before the code goes out, so a slow delivery is counted while it runs.
 */
final readonly class OtpDayLimit
{
    private const DAY = 86400;

    private string $dayKey;

    private string $senderKey;

    private string $spareKey;

    /**
     * @param  string  $recipient  The recipient as a limiter key, hashed ({@see KeyedHash::of()}).
     * @param  string  $sender  Who asks: a network address, or the session of an account that sends to itself.
     * @param  int  $codes  The codes a recipient is sent a day.
     */
    public function __construct(
        string $recipient,
        string $sender,
        private int $codes,
    ) {
        $this->dayKey = 'magic-starter-otp-day|' . $recipient;
        $this->senderKey = $this->dayKey . '|' . $sender;
        $this->spareKey = 'magic-starter-otp-spare|' . $recipient;
    }

    /**
     * Refuse a send past the limit, else leave this on the request for the send to count.
     *
     * @throws ThrottleRequestsException With the headers and the message of the throttle middleware.
     */
    public function enforce(Request $request): void
    {
        [$key, $attempts] = $this->reached() ?? [null, 0];

        if ($key === null) {
            $request->attributes->set(self::class, $this);

            return;
        }

        $seconds = RateLimiter::availableIn($key);

        throw new ThrottleRequestsException('Too Many Attempts.', headers: [
            'X-RateLimit-Limit' => $attempts,
            'X-RateLimit-Remaining' => 0,
            'Retry-After' => $seconds,
            'X-RateLimit-Reset' => now()->addSeconds($seconds)->getTimestamp(),
        ]);
    }

    /**
     * Count one code, before it is sent.
     */
    public function spend(): void
    {
        if ($this->dayIsSpent()) {
            RateLimiter::hit($this->spareKey, 3600);
        }

        RateLimiter::hit($this->dayKey, self::DAY);
        RateLimiter::hit($this->senderKey, self::DAY);
    }

    /**
     * The count that refuses the send with the number it allows, or null.
     *
     * @return array{string, int}|null
     */
    private function reached(): ?array
    {
        $share = intdiv($this->codes + 1, 2);

        if (RateLimiter::tooManyAttempts($this->senderKey, $share)) {
            return [$this->senderKey, $share];
        }

        if (! $this->dayIsSpent()) {
            return null;
        }

        if (RateLimiter::tooManyAttempts($this->senderKey, 1)) {
            return [$this->dayKey, $this->codes];
        }

        return RateLimiter::tooManyAttempts($this->spareKey, 1) ? [$this->spareKey, 1] : null;
    }

    private function dayIsSpent(): bool
    {
        return RateLimiter::tooManyAttempts($this->dayKey, $this->codes);
    }
}
