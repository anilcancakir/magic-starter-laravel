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
    public function __construct(
        protected ApprovesDeviceCodes $deviceCodes,
    ) {}

    /**
     * Describe the device behind a pending code, so the person can tell it is theirs.
     */
    public function show(Request $request, string $userCode): JsonResponse
    {
        $this->authorizeDecision($request);

        $row = $this->deviceCodes->find($userCode);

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
        /** @var Model $user */
        $user = $request->user();

        $refusal = $this->deviceCodes->approve($user, $userCode, $request->typed(), $request->ip());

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

        return $this->deviceCodes->deny($user, $userCode)
            ? response()->noContent()
            : $this->refuse(ApprovesDeviceCodes::INVALID_CODE);
    }

    /**
     * The approval runs this gate through its form request; the lookup and the denial carry no body to validate.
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
