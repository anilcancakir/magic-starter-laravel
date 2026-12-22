<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Auth\Passwords\CacheTokenRepository;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;

/**
 * Whether a password reset token would be accepted, without consuming it.
 *
 * The default broker hashes only when the address has a live token, and fails
 * on one of another algorithm, so its answer alone would tell which addresses
 * have an account. Every path pays for one hash check here, and every refusal
 * takes at least the time the broker's own refusals take.
 */
class ResetTokenCheck
{
    public function __construct(
        private readonly HashCheck $hashCheck,
    ) {}

    /**
     * @param  array{token: string, email: string}  $credentials  The email in lower case.
     */
    public function passes(#[\SensitiveParameter] array $credentials): bool
    {
        return (new Timebox)->call(function (Timebox $timebox) use ($credentials): bool {
            $passes = $this->accepts($credentials);

            if ($passes) {
                $timebox->returnEarly();
            }

            return $passes;
        }, (int) config('auth.timebox_duration', 200_000));
    }

    /**
     * @param  array{token: string, email: string}  $credentials
     */
    private function accepts(#[\SensitiveParameter] array $credentials): bool
    {
        $user = Password::getUser($credentials);
        $hash = $user === null ? '' : $this->liveHash($user);

        return $hash === null
            ? Password::tokenExists($user, $credentials['token'])
            : $this->hashCheck->passes($credentials['token'], $hash);
    }

    /**
     * The stored hash of the user's token, or an empty string when there is none or it has expired.
     *
     * Null for a token repository of the host's own, which is left to do its own
     * work: only the framework's two are known to store a hash the way read here.
     */
    private function liveHash(CanResetPassword $user): ?string
    {
        $repository = Password::getRepository();
        $config = (array) config('auth.passwords.' . Password::getDefaultDriver());

        // A cached token leaves the store when it expires.
        if ($repository::class === CacheTokenRepository::class) {
            return (string) Arr::first((array) Cache::store($config['store'] ?? null)->get($repository->cacheKey($user)));
        }

        if ($repository::class !== DatabaseTokenRepository::class) {
            return null;
        }

        $record = $repository->getConnection()
            ->table($config['table'])
            ->where('email', $user->getEmailForPasswordReset())
            ->first();

        return $record === null || Carbon::parse($record->created_at)->addMinutes((int) ($config['expire'] ?? 60))->isPast()
            ? ''
            : (string) $record->token;
    }
}
