<?php

namespace AnilcanCakir\MagicStarter\Http\Middleware;

use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a route while a switch it names is off for the caller: `remote-switch:<key>`, or
 * `remote-switch:<key>,<key>` for a route that needs several. The answer names the first one, in
 * the order written, that is off.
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
     * @throws InvalidArgumentException When no key is given or no switch is defined under one.
     */
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        if ($keys === []) {
            throw new InvalidArgumentException('The remote-switch middleware needs at least one switch key.');
        }

        $client = ClientContext::fromRequest($request);

        foreach ($keys as $key) {
            $off = $this->switches->off($key, $client);

            if ($off !== null) {
                return response()->json([
                    'code' => 'feature_switched_off',
                    'switch' => $off->key,
                    'message' => $off->message,
                ], Response::HTTP_SERVICE_UNAVAILABLE);
            }
        }

        return $next($request);
    }
}
