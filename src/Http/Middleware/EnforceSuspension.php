<?php

namespace AnilcanCakir\MagicStarter\Http\Middleware;

use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a suspended account with 403 `account_suspended`, except on the routes
 * `magic-starter.suspensions.open_routes` names.
 *
 * It sits on every `auth:sanctum` group of this package and reads the account, not the token, so a new
 * sign-in changes nothing. The caller has proven who it is by then: no public route, a sign-in form
 * least of all, tells anyone that an account is suspended. The app's own signed-in routes and its
 * broadcasting auth route take the `not-suspended` alias, which exists only with the suspensions feature.
 *
 * The connect intent of the social flow runs on public routes that read a bearer, so it asks
 * {@see self::refusalFor()} itself. The confirm intent does not: it proves the caller for the account
 * deletion that stays open.
 */
final class EnforceSuspension
{
    /**
     * The routes a suspended account reaches unless the host names its own: who it is, signing out,
     * deleting itself, and ending the subscription that would refuse the deletion.
     *
     * `user.current-team` is one of them because the billing routes act on the current team, so an owner
     * reaches the subscription of another team only by switching to it.
     */
    public const DEFAULT_OPEN_ROUTES = [
        'magic-starter.auth.user',
        'magic-starter.auth.logout',
        'magic-starter.user.destroy',
        'magic-starter.user.confirm-identity',
        'magic-starter.user.current-team',
        'magic-starter.billing.show',
        'magic-starter.billing.portal',
        'magic-starter.billing.cancel',
    ];

    /**
     * A request with no caller passes untouched: the authentication answers it with 401.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // The default is load-bearing: `mergeConfigFrom` is a shallow merge, so a published
        // `suspensions` block without this key replaces the package's whole.
        $open = (array) config('magic-starter.suspensions.open_routes', self::DEFAULT_OPEN_ROUTES);

        if ($request->routeIs(...$open)) {
            return $next($request);
        }

        return self::refusalFor($request->user()) ?? $next($request);
    }

    /**
     * The answer a suspended user gets, or null when the user is not suspended.
     */
    public static function refusalFor(mixed $user): ?JsonResponse
    {
        $suspension = Suspension::of($user);

        if ($suspension === null) {
            return null;
        }

        return response()->json([
            'code' => 'account_suspended',
            ...$suspension->toArray(),
        ], Response::HTTP_FORBIDDEN);
    }
}
