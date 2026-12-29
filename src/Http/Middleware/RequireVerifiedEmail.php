<?php

namespace AnilcanCakir\MagicStarter\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a signed-in account that has to prove its email address first.
 *
 * The package puts it on the set-up of a second factor alone; the host names it on its routes, never in
 * `magic-starter.route_middleware`, which would close the routes that prove the address too. The service provider
 * ranks it behind the authentication, so a group that lists it first still checks the caller.
 *
 * It asks `requiresEmailVerification()` of the user model, the answer the user resource publishes, so the client
 * and the server never disagree. Laravel's own `verified` middleware does not ask it, and sends no code to tell its
 * 403 from another one.
 */
final class RequireVerifiedEmail
{
    /**
     * A request with no caller passes: `auth:sanctum` answers that one.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // The method comes with the package's `MustVerifyEmail` trait, which a host may leave off its model.
        if ($user === null
            || ! method_exists($user, 'requiresEmailVerification')
            || ! $user->requiresEmailVerification()
        ) {
            return $next($request);
        }

        return response()->json([
            'message' => __('magic-starter::auth.verification.required'),
            'code' => 'email_unverified',
        ], Response::HTTP_FORBIDDEN);
    }
}
