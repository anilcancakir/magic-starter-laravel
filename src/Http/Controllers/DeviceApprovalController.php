<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ApprovesDeviceCodes;
use AnilcanCakir\MagicStarter\Http\Requests\ApproveDeviceCodeRequest;
use AnilcanCakir\MagicStarter\Http\Resources\DeviceCodeResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The approver's half of a device-code sign-in (RFC 8628): a signed-in person looks up the code the device shows,
 * then approves or denies it.
 *
 * Every code that cannot be decided, unknown, expired, decided or spent, answers one byte-identical 404
 * `invalid_code`, and the lookup never changes the row.
 */
class DeviceApprovalController
{
    /**
     * Describe the device behind a pending code, so the person can tell it is theirs.
     */
    public function show(Request $request, string $userCode): JsonResponse
    {
        $this->authorizeDecision($request);

        $row = app(ApprovesDeviceCodes::class)->find($userCode);

        if ($row === null) {
            return $this->refuse(ApprovesDeviceCodes::INVALID_CODE);
        }

        return response()->json(DeviceCodeResource::make($row));
    }

    /**
     * Approve the code for the caller's account; the device's next poll signs in as them.
     */
    public function approve(ApproveDeviceCodeRequest $request, string $userCode): Response|JsonResponse
    {
        $this->authorizeDecision($request);

        /** @var Model $user */
        $user = $request->user();

        $refusal = app(ApprovesDeviceCodes::class)->approve($user, $userCode, $request->typed(), $request->ip());

        return $refusal === null ? response()->noContent() : $this->refuse($refusal);
    }

    /**
     * Refuse the code; the device's next poll answers `access_denied`.
     */
    public function deny(Request $request, string $userCode): Response|JsonResponse
    {
        $this->authorizeDecision($request);

        /** @var Model $user */
        $user = $request->user();

        return app(ApprovesDeviceCodes::class)->deny($user, $userCode)
            ? response()->noContent()
            : $this->refuse(ApprovesDeviceCodes::INVALID_CODE);
    }

    /**
     * The one gate for lookup, approval and denial. The approval's form request judges nothing for a caller that
     * fails it, so this 403 is what such a caller sees, never the step-up's 423 or a 422.
     */
    private function authorizeDecision(Request $request): void
    {
        if (! ApproveDeviceCodeRequest::mayDecide($request->user())) {
            throw ApproveDeviceCodeRequest::forbidden();
        }
    }

    private function refuse(string $error): JsonResponse
    {
        return response()->json([
            'error' => $error,
        ], $error === ApprovesDeviceCodes::INVALID_CODE ? 404 : 422);
    }
}
