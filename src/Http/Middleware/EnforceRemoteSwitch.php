<?php

namespace AnilcanCakir\MagicStarter\Http\Middleware;

use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a route while the switch it names is off for the caller: `remote-switch:<key>`.
 *
 * The reason is written in the locale the application has when this runs, so a locale middleware
 * has to run first. No `Retry-After` is sent, because nobody knows when staff turn a switch on.
 *
 * The alias exists only with the remote-switches feature. A route that names this class instead
 * keeps working with the feature off, where every switch is on.
 */
final class EnforceRemoteSwitch
{
    public function __construct(
        private readonly RemoteSwitches $switches,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws InvalidArgumentException When no switch is defined under the key.
     */
    public function handle(Request $request, Closure $next, string $key): Response
    {
        $off = $this->switches->off($key, ClientContext::fromRequest($request));

        if ($off === null) {
            return $next($request);
        }

        return response()->json([
            'code' => 'feature_switched_off',
            'switch' => $off->key,
            'message' => $off->message,
        ], Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
