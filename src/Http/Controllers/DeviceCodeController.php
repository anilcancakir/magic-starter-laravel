<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ExchangesDeviceCodes;
use AnilcanCakir\MagicStarter\Contracts\IssuesDeviceCodes;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Requests\IssueDeviceCodeRequest;
use AnilcanCakir\MagicStarter\Http\Requests\PollDeviceCodeRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;

/**
 * The device's half of a device-code sign-in (RFC 8628): it asks for a code, shows it, and polls until a signed-in
 * session has decided it.
 *
 * The mint never goes through {@see AuthenticatesUsers::signInResponse()}: the approving session already proved the
 * account, and a 2FA challenge on the device would ask a television for a code it cannot type. Every answer, the
 * token above all, carries `Cache-Control: no-store` (RFC 6749 section 5.1).
 */
class DeviceCodeController
{
    use AuthenticatesUsers;

    public function __construct(
        protected IssuesDeviceCodes $issuer,
        protected ExchangesDeviceCodes $exchanger,
    ) {}

    /**
     * Open a device code for an unauthenticated device.
     */
    public function issue(IssueDeviceCodeRequest $request): JsonResponse
    {
        $issued = $this->issuer->issue(
            reportedName: $request->reportedName(),
            ip: $request->ip(),
            userAgent: $request->userAgent(),
            country: $request->issueCountry(),
        );

        return $this->noStore(response()->json($issued));
    }

    /**
     * Answer a poll: the sign-in once the code is approved, else HTTP 400 with the RFC error.
     */
    public function token(PollDeviceCodeRequest $request): JsonResponse
    {
        $deviceCode = $request->deviceCode();

        $outcome = $deviceCode === null
            ? ExchangesDeviceCodes::EXPIRED_TOKEN
            : $this->exchanger->exchange(
                $deviceCode,
                fn (Model $user, string $name, array $abilities, int $minutes): string => $this->createAuthToken(
                    $user,
                    $request,
                    name: $name,
                    abilities: $abilities,
                    minutes: $minutes,
                ),
            );

        if (is_string($outcome)) {
            return $this->noStore(response()->json([
                'error' => $outcome,
            ], 400));
        }

        return $this->noStore($this->authenticatedResponse($outcome['user'], $request, $outcome['token']));
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
