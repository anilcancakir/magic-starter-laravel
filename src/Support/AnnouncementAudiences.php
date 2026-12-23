<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Contracts\ResolvesAnnouncementAudience;
use AnilcanCakir\MagicStarter\Enums\AnnouncementAudience;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * The audiences an announcement can address: the built-in ones and the host's.
 *
 * A host audience counts only while its key is listed in config and a
 * {@see ResolvesAnnouncementAudience} is bound to decide it.
 */
final class AnnouncementAudiences
{
    /** Whether this process already logged a failing resolver. */
    private static bool $loggedFailure = false;

    /**
     * Every audience staff can pick, with its translated name, keyed by the stored value.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (AnnouncementAudience::cases() as $audience) {
            $options[$audience->value] = $audience->label();
        }

        if (! app()->bound(ResolvesAnnouncementAudience::class)) {
            return $options;
        }

        return $options + array_map(
            static fn (string $label): string => (string) __($label),
            self::hostAudiences(),
        );
    }

    /**
     * Whether the caller belongs to the audience. An audience nobody can decide includes nobody.
     */
    public static function includes(string $audience, ?Authenticatable $user): bool
    {
        $builtIn = AnnouncementAudience::tryFrom($audience);

        if ($builtIn !== null) {
            return $builtIn->includes(self::isSignedIn($user));
        }

        if (! array_key_exists($audience, self::hostAudiences()) || ! app()->bound(ResolvesAnnouncementAudience::class)) {
            return false;
        }

        try {
            return app(ResolvesAnnouncementAudience::class)->includes($user, $audience);
        } catch (Throwable $exception) {
            self::logFailure($audience, $exception);

            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function hostAudiences(): array
    {
        return (array) config('magic-starter.announcements.audiences');
    }

    /**
     * A guest account is no signed-in account, as everywhere else in the package.
     */
    private static function isSignedIn(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        return ! (method_exists($user, 'isGuest') ? $user->isGuest() : (bool) ($user->is_guest ?? false));
    }

    /**
     * Logs the class, and a message only from the database driver: a {@see QueryException}'s own
     * repeats the SQL with its bound values, and a host's may name the user.
     */
    private static function logFailure(string $audience, Throwable $exception): void
    {
        if (self::$loggedFailure) {
            return;
        }

        self::$loggedFailure = true;
        $root = $exception;

        while ($root->getPrevious() !== null) {
            $root = $root->getPrevious();
        }

        Log::error('The announcement audience resolver failed; the notices it decides are hidden.', [
            'reason' => 'announcement_audience_unresolved',
            'audience' => $audience,
            'exception' => $exception::class,
            ...($root instanceof PDOException && ! $root instanceof QueryException
                ? ['message' => $root->getMessage()]
                : []),
        ]);
    }
}
