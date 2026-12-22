<?php

namespace AnilcanCakir\MagicStarter\Support;

use Illuminate\Auth\Passwords\CacheTokenRepository;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;

/**
 * Whether a password reset token would be accepted, without consuming it.
 *
 * The default broker decides, but it hashes only when the address has a live
 * token, so its answer alone would tell by its timing which addresses have an
 * account. Every other path pays for one hash check here, and every refusal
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

        if ($user !== null && $this->brokerHashes($user)) {
            return Password::tokenExists($user, $credentials['token']);
        }

        return $this->hashCheck->passes($credentials['token'], '');
    }

    /**
     * Whether the broker will reach its own hash check for the user.
     *
     * It skips the check when no token is stored or the stored one has expired.
     * A token repository of the host's own is left to do its own work.
     */
    private function brokerHashes(CanResetPassword $user): bool
    {
        $repository = Password::getRepository();
        $config = (array) config('auth.passwords.' . Password::getDefaultDriver());

        // A cached token leaves the store when it expires.
        if ($repository instanceof CacheTokenRepository) {
            return Cache::store($config['store'] ?? null)->has($repository->cacheKey($user));
        }

        if (! $repository instanceof DatabaseTokenRepository) {
            return true;
        }

        $record = $repository->getConnection()
            ->table($config['table'])
            ->where('email', $user->getEmailForPasswordReset())
            ->first();

        return $record !== null
            && ! Carbon::parse($record->created_at)->addMinutes((int) ($config['expire'] ?? 60))->isPast();
    }
}
