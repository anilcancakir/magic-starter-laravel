<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Concerns;

use AnilcanCakir\MagicStarter\Contracts\CancelsUserDeletion;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\StepUpConfirmations;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\ConfiguredMinutes;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\TwoFactorChallengeToken;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Provides shared authentication helpers for controllers.
 *
 * Extracted from AuthController so that GuestAuthController
 * and any future auth controllers can reuse the same
 * token generation and response logic.
 *
 * Every path that issues a token (password login, the 2FA challenge, the
 * social exchange, guest and OTP sign-in, registration) goes through
 * {@see self::createAuthToken()} and then {@see self::authenticatedResponse()},
 * which is why a sign-in cancelling a scheduled account deletion lives on that
 * pair: the first clears the schedule, the second reports it.
 */
trait AuthenticatesUsers
{
    /**
     * The request attribute that carries "this sign-in cancelled a deletion"
     * from the token to the response.
     */
    private const DELETION_CANCELLED_ATTRIBUTE = 'magic-starter.deletion_cancelled';

    /**
     * Build an authenticated JSON response with user and token.
     *
     * Sets the user resolver on the request so that downstream resources
     * (e.g. TeamResource) can access the authenticated user via
     * `$request->user()` — even before Sanctum middleware runs.
     *
     * @param  mixed  $user  The authenticated user model.
     * @param  Request  $request  The current HTTP request.
     * @param  string  $token  The plain-text Sanctum token.
     * @param  string|null  $message  Response message, or null for the sign-in default.
     * @param  int  $status  HTTP status code.
     * @return JsonResponse The JSON response containing user data and token.
     */
    protected function authenticatedResponse(
        mixed $user,
        Request $request,
        string $token,
        ?string $message = null,
        int $status = 200,
    ): JsonResponse {
        // The default is resolved here rather than in the signature because a
        // parameter default must be a constant expression, and the sentence is
        // a translation line now. Null means "whatever a plain sign-in says",
        // which is what social login, the OTP verify and the 2FA challenge all
        // want; every other caller names its own.
        $message ??= (string) __('magic-starter::auth.login_successful');

        // Make $request->user() available for nested resources.
        // Resource serialization resolves request from the container,
        // which may differ from the controller-injected $request instance.
        $resolver = fn () => $user;
        $request->setUserResolver($resolver);
        app('request')->setUserResolver($resolver);

        $data = [
            'user' => new UserResource($user),
            'token' => $token,
        ];

        // The cancelled deletion outranks the caller's sentence: it is the one
        // thing this sign-in did that the user did not ask for.
        if ($request->attributes->get(self::DELETION_CANCELLED_ATTRIBUTE) === true) {
            $data['deletion_cancelled'] = true;
            $message = (string) __('magic-starter::social.deletion_cancelled');
        }

        return response()->json([
            'data' => $data,
            'message' => $message,
        ], $status);
    }

    /**
     * Finish a sign-in: a 2FA challenge when the user confirmed 2FA, else a token.
     *
     * The one decision every sign-in path shares (password login, the social
     * exchange), so a confirmed second factor cannot be skipped by choosing
     * another way in. The challenge token is encrypted and expires after
     * `magic-starter.two_factor.challenge_token_ttl` minutes; it is redeemed at
     * `POST auth/two-factor-challenge`.
     *
     * The challenge carries `$remember`, so the token the challenge finally
     * issues keeps the lifetime the sign-in asked for.
     *
     * @param  Model  $user  The user who proved the first factor.
     * @param  string|null  $message  Response message, or null for the sign-in default.
     * @param  bool  $remember  Whether the sign-in asked for the `remember_me` lifetime.
     * @param  bool  $handoff  Whether a signed-in session vouches for the person, and no first factor.
     *
     * @throws AuthenticationException When the account was claimed or reset since the user was loaded; a caller
     *                                 answers it as it answers a wrong or expired credential.
     */
    protected function signInResponse(
        Model $user,
        Request $request,
        ?string $message = null,
        bool $remember = false,
        bool $handoff = false,
    ): JsonResponse {
        if (
            Features::hasTwoFactorAuthenticationFeatures() &&
            method_exists($user, 'hasEnabledTwoFactorAuthentication') &&
            $user->hasEnabledTwoFactorAuthentication()
        ) {
            $challengeToken = TwoFactorChallengeToken::issue([
                'user_id' => $user->getKey(),
                'expires_at' => now()->addMinutes(
                    (int) config('magic-starter.two_factor.challenge_token_ttl', 5),
                )->timestamp,
                'remember' => $remember,
                'handoff' => $handoff,
                'stamp' => SignInStamp::of($user),
            ]);

            return response()->json([
                'two_factor' => true,
                'two_factor_token' => $challengeToken,
            ]);
        }

        // Guarded here and not in createAuthToken(): the device-code exchange mints
        // through that one while it holds the code's row, and takes the user's first itself.
        $token = $this->guardSignIn(
            $user,
            fn (): string => $this->createAuthToken(
                $user,
                $request,
                remember: $remember,
                abilities: $this->signInAbilities($handoff),
            ),
        );

        return $this->authenticatedResponse($user, $request, $token, $message);
    }

    /**
     * Issue a sign-in's token under {@see SignInStamp::guard()}, with the deletion schedule of the locked row.
     *
     * The user was loaded before the lock, and a deletion scheduled since then
     * has to be cancelled by the sign-in like any other, or the account is
     * purged while its token still works.
     *
     * @param  Closure(Model&Authenticatable): string  $issue  receives the locked row
     *
     * @throws AuthenticationException When the account was claimed, reset or deleted since the user was loaded.
     */
    protected function guardSignIn(Model|Authenticatable $user, Closure $issue): string
    {
        return SignInStamp::guard($user, function (Model&Authenticatable $locked) use ($user, $issue): string {
            if ($user instanceof Model) {
                $schedule = Arr::only($locked->getAttributes(), ['deletion_scheduled_at', 'orphaned_at']);

                $user->setRawAttributes([...$user->getAttributes(), ...$schedule]);
                $user->syncOriginalAttributes(array_keys($schedule));
            }

            return $issue($locked);
        });
    }

    /**
     * Refuse a social flow step with its translated sentence and stable code.
     *
     * @param  string  $code  a key of `lang/<locale>/social.php`, such as `flow_expired`
     */
    protected function socialRefusal(string $code, int $status): JsonResponse
    {
        return response()->json([
            'message' => __('magic-starter::social.' . $code),
            'code' => $code,
        ], $status);
    }

    /**
     * Mint a step-up confirmation when the identity is linked to the caller.
     *
     * Shared by the browser exchange and the native token endpoint, so both
     * ways of proving an identity hold the caller to the same link.
     */
    protected function confirmSocialIdentity(Authenticatable $bearer, VerifiedIdentity $identity): JsonResponse
    {
        $linked = MagicStarter::socialAccountModel()::query()
            ->where('provider', $identity->provider)
            ->where('provider_user_id', $identity->providerUserId)
            ->where('user_id', $bearer->getAuthIdentifier())
            // A link the provider revoked no longer proves the caller is its owner.
            ->whereNull('revoked_at')
            ->exists();

        if (! $linked) {
            return $this->socialRefusal('invalid_identity', 403);
        }

        return response()->json([
            'data' => [
                'confirmation_token' => app(StepUpConfirmations::class)->mint($bearer),
            ],
        ]);
    }

    /**
     * Refuse a social step that needs the caller's bearer and has none, or another's.
     */
    protected function unauthenticated(): JsonResponse
    {
        return response()->json([
            'message' => __('Unauthenticated.'),
        ], 401);
    }

    /**
     * Create an authentication token for the given user.
     *
     * Signing in during the grace period of a deletion the user asked for
     * cancels it first; see {@see self::cancelScheduledDeletion()}.
     *
     * The token expires after `$minutes` when given, else after
     * {@see self::tokenLifetimeMinutes()} minutes, or carries no expiry of its
     * own when that is null; `sanctum.expiration` still applies on top either
     * way. A sign-in passes none of the last three arguments; a token minted
     * for another purpose (the device-code mint) names itself, narrows its
     * abilities and sets its own lifetime.
     *
     * @param  mixed  $user  The user model instance.
     * @param  Request  $request  The current HTTP request (used for device info).
     * @param  bool  $storeDeviceInfo  Whether to persist ip/user_agent on the token.
     * @param  bool  $remember  Whether the sign-in asked for the `remember_me` lifetime; ignored when `$minutes` is set.
     * @param  string  $name  The token name the session list shows.
     * @param  list<string>  $abilities  The Sanctum abilities the token carries.
     * @param  int|null  $minutes  The token's own lifetime in minutes, overriding the configured one.
     * @return string The plain-text token string.
     */
    protected function createAuthToken(
        mixed $user,
        Request $request,
        bool $storeDeviceInfo = true,
        bool $remember = false,
        string $name = 'auth_token',
        array $abilities = ['*'],
        ?int $minutes = null,
    ): string {
        $this->cancelScheduledDeletion($user, $request);

        if (! method_exists($user, 'createToken')) {
            return Str::random(80);
        }

        $minutes ??= $this->tokenLifetimeMinutes($remember);

        $tokenResult = $minutes === null
            ? $user->createToken($name, $abilities)
            : $user->createToken($name, $abilities, now()->addMinutes($minutes));
        $plainTextToken = $tokenResult->plainTextToken ?? Str::random(80);

        $accessToken = $tokenResult->accessToken ?? null;

        if ($storeDeviceInfo && $accessToken && method_exists($accessToken, 'forceFill')) {
            $accessToken->forceFill([
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            if (method_exists($accessToken, 'save')) {
                $accessToken->save();
            }
        }

        return (string) $plainTextToken;
    }

    /**
     * The abilities of a sign-in's token: all of them, and for a handoff the mark that another session opened it.
     *
     * @return list<string>
     */
    protected function signInAbilities(bool $handoff): array
    {
        return $handoff ? ['*', MagicStarter::OPENED_SESSION_ABILITY] : ['*'];
    }

    /**
     * The lifetime of a new token in minutes, or null for no expiry of its own.
     *
     * `remember_me_expiration_minutes` replaces `token_expiration_minutes` for
     * a remembered sign-in and falls back to it while unset. A value that is
     * not a positive whole number of minutes reads as unset (an empty env var
     * arrives as `""`), so `0` on `token_expiration_minutes` keeps a token without
     * expiry the way `sanctum.expiration` reads it, while `0` on the remember
     * key falls back to `token_expiration_minutes` like null does.
     */
    protected function tokenLifetimeMinutes(bool $remember): ?int
    {
        $remembered = $remember
            ? ConfiguredMinutes::for('remember_me_expiration_minutes')
            : null;

        return $remembered ?? ConfiguredMinutes::for('token_expiration_minutes');
    }

    /**
     * Clear a deletion the user scheduled, and mark the request so the response
     * says so.
     *
     * The rules (what is cleared, the event that lets a host resume)
     * are {@see CancelsUserDeletion}'s. The flag rides on the REQUEST rather
     * than on the controller, because a route caches its controller instance
     * and a long-lived worker would carry one sign-in's flag into the next.
     */
    protected function cancelScheduledDeletion(mixed $user, Request $request): void
    {
        if (! $user instanceof Authenticatable) {
            return;
        }

        if (app(CancelsUserDeletion::class)->cancel($user)) {
            $request->attributes->set(self::DELETION_CANCELLED_ATTRIBUTE, true);
        }
    }
}
