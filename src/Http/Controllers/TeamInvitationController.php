<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\AcceptsTeamInvitations;
use AnilcanCakir\MagicStarter\Contracts\InvitesTeamMembers;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\FindsRecords;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\ReadsPagination;
use AnilcanCakir\MagicStarter\Http\Requests\StoreTeamInvitationRequest;
use AnilcanCakir\MagicStarter\Http\Resources\TeamInvitationPreviewResource;
use AnilcanCakir\MagicStarter\Http\Resources\TeamInvitationResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\TeamInvitationRefused;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Handles team invitation CRUD and token-based acceptance.
 */
class TeamInvitationController
{
    use FindsRecords;
    use ReadsPagination;

    /**
     * List all pending invitations for the specified team with pagination.
     */
    public function index(Request $request, string $team): AnonymousResourceCollection
    {
        $teamModel = $this->findTeam($team);
        $user = $request->user();
        Gate::forUser($user)->authorize('manageInvitations', $teamModel);

        return TeamInvitationResource::collection(
            $teamModel->invitations()
                ->latest()
                ->paginate($this->pageSize($request, max: 100), page: $this->pageNumber($request)),
        );
    }

    public function store(StoreTeamInvitationRequest $request, string $team, InvitesTeamMembers $inviter): TeamInvitationResource|JsonResponse
    {
        $teamModel = $this->findTeam($team);
        $user = $request->user();
        Gate::forUser($user)->authorize('manageInvitations', $teamModel);

        $validated = $request->validated();

        if ($teamModel->invitations()->where('email', $validated['email'])->exists()) {
            $message = __('magic-starter::teams.invitations.already_sent');

            return response()->json([
                'message' => $message,
                'errors' => [
                    'email' => [
                        $message,
                    ],
                ],
            ], 422);
        }

        $userModelClass = MagicStarter::userModel();
        $existingUser = $userModelClass::query()->where('email', $validated['email'])->first();

        if ($existingUser && ($teamModel->users()->where('user_id', $existingUser->getKey())->exists() || (string) $teamModel->user_id === (string) $existingUser->getKey())) {
            $message = __('magic-starter::teams.members.already_a_member');

            return response()->json([
                'message' => $message,
                'errors' => ['email' => [$message]],
            ], 422);
        }

        $invitation = $inviter->invite(
            $user,
            $teamModel,
            $validated['email'],
            $validated['role'],
        );

        return new TeamInvitationResource($invitation);
    }

    /**
     * Cancel a team invitation.
     */
    public function destroy(Request $request, string $team, string $invitation): JsonResponse
    {
        $teamModel = $this->findTeam($team);
        $user = $request->user();
        Gate::forUser($user)->authorize('manageInvitations', $teamModel);

        $invitationModelClass = MagicStarter::teamInvitationModel();
        $invitationModel = $this->findOrNotFound($invitationModelClass::query(), $invitation);
        if ((string) $invitationModel->team_id !== (string) $teamModel->getKey()) {
            abort(404);
        }

        $invitationModel->delete();

        return response()->json([
            'data' => null,
            'message' => __('magic-starter::teams.invitations.canceled'),
        ]);
    }

    /**
     * Preview an invitation for whoever holds its link, signed in or not.
     *
     * The token is the only credential, so the answer is what
     * {@see TeamInvitationPreviewResource} lets out and nothing more. An
     * unknown token, or one whose team is gone, answers 404 as the accept
     * does. An expired invitation answers 410 with `code: expired` and is
     * left in place: only the accept consumes an invitation.
     */
    public function show(string $token): TeamInvitationPreviewResource|JsonResponse
    {
        $invitationModelClass = MagicStarter::teamInvitationModel();
        $invitation = $invitationModelClass::query()
            ->where('token', $token)
            ->whereHas('team')
            ->first();

        if ($invitation === null) {
            return $this->missingInvitation();
        }

        if ($invitation->isExpired()) {
            return $this->expiredInvitation((string) __('magic-starter::teams.invitations.expired'));
        }

        return new TeamInvitationPreviewResource($invitation);
    }

    /**
     * Accept a team invitation via token.
     *
     * The token and the email match stay here; the join itself, and whatever an
     * application refuses it for, is {@see AcceptsTeamInvitations}. An expired
     * invitation answers 410 with `code: expired`, and one whose person already
     * belongs answers 200, since they are where the link was taking them. Any
     * other refusal is the binding's own validation error and propagates as
     * its 422. Both 200s make the invitation's team the user's current one and
     * name it as `data.team_id`.
     *
     * A different email answers 403 with `code: wrong_email`. With
     * `invitation_confirm_email_mismatch` on, a non-guest user who holds an
     * email address is asked first instead: 409 with `code: email_mismatch` and the
     * invited address masked, nothing attached and the invitation untouched.
     * A repeat request with `confirm_email_mismatch: true` goes on to the
     * contract like any other.
     */
    public function accept(Request $request, string $token, AcceptsTeamInvitations $accepter): JsonResponse
    {
        $invitationModelClass = MagicStarter::teamInvitationModel();
        $invitation = $invitationModelClass::query()->where('token', $token)->first();
        $user = $request->user();

        if ($invitation === null) {
            return $this->missingInvitation();
        }

        // 1. Anyone but the invited address either confirms or is refused, before the contract sees it.
        if (! $this->isInvitedAddress($invitation, $user->email)) {
            if (! $this->mayConfirmEmailMismatch($user)) {
                return response()->json([
                    'message' => __('magic-starter::teams.invitations.wrong_email'),
                    'code' => 'wrong_email',
                ], 403);
            }

            if (! $request->boolean('confirm_email_mismatch')) {
                return $this->askToConfirmEmailMismatch($invitation);
            }
        }

        // 2. Read the team before the join: the accepter deletes the invitation it came from.
        $teamId = (string) $invitation->team_id;

        // 3. Join. An expired invitation is refused for good; a member is already where the link leads.
        try {
            $accepter->accept($user, $invitation);
        } catch (TeamInvitationRefused $refusal) {
            return match ($refusal->refusal()) {
                TeamInvitationRefused::EXPIRED => $this->expiredInvitation($refusal->getMessage()),
                TeamInvitationRefused::ALREADY_JOINED => $this->enterTeam($user, $teamId, $refusal->getMessage()),
                TeamInvitationRefused::NOT_FOUND => $this->missingInvitation(),
                default => throw $refusal,
            };
        }

        return $this->enterTeam($user, $teamId, (string) __('magic-starter::teams.invitations.accepted'));
    }

    /**
     * Make `$teamId` the user's current team and answer the 200 that names it.
     *
     * Persisted as `PUT user/current-team` persists it: `current_team_id` is
     * kept out of `$fillable`, so it is force-filled.
     */
    private function enterTeam(Model $user, string $teamId, string $message): JsonResponse
    {
        $user->forceFill([
            'current_team_id' => $teamId,
        ])->save();

        return response()->json([
            'data' => [
                'team_id' => $teamId,
            ],
            'message' => $message,
        ]);
    }

    /**
     * The one answer for a token that names no usable invitation: never sent,
     * already accepted, or spent by another account while this request waited.
     * Coded, so a client tells it from a missing route.
     */
    private function missingInvitation(): JsonResponse
    {
        return response()->json([
            'message' => (string) __('magic-starter::teams.invitations.not_found'),
            'code' => TeamInvitationRefused::NOT_FOUND,
        ], 404);
    }

    private function expiredInvitation(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'code' => TeamInvitationRefused::EXPIRED,
        ], 410);
    }

    /**
     * Whether `$email` is the address the invitation was sent to, ignoring case.
     */
    private function isInvitedAddress(Model $invitation, ?string $email): bool
    {
        return $email !== null && mb_strtolower($invitation->email) === mb_strtolower($email);
    }

    /**
     * Whether a user whose address is not the invited one may confirm joining anyway.
     *
     * Off unless `invitation_confirm_email_mismatch` is set. Then any non-guest
     * user who holds an address may, whatever they signed in with. A user
     * without one never may (there is no address to have been invited at), and
     * neither may a guest-auth account that set one.
     */
    private function mayConfirmEmailMismatch(Authenticatable $user): bool
    {
        if (! config('magic-starter.invitation_confirm_email_mismatch')) {
            return false;
        }

        // A guest-auth session can set an unclaimed address through its profile, but a device-bound
        // guest is not a person to seat on a team.
        if (method_exists($user, 'isGuest') && $user->isGuest()) {
            return false;
        }

        return (string) $user->email !== '';
    }

    /**
     * Answer that joining needs the person's say-so, without touching the invitation.
     *
     * The address is masked to its first character and its domain: the person
     * is not yet known to own it, and the domain is what they need to
     * recognise it as theirs.
     */
    private function askToConfirmEmailMismatch(Model $invitation): JsonResponse
    {
        $email = (string) $invitation->email;

        return response()->json([
            'message' => __('magic-starter::teams.invitations.email_mismatch'),
            'code' => 'email_mismatch',
            'requires_confirmation' => true,
            'masked_email' => mb_substr($email, 0, 1) . '***@' . Str::afterLast($email, '@'),
        ], 409);
    }

    /**
     * Find a team by its ID.
     */
    private function findTeam(string $id): mixed
    {
        $modelClass = MagicStarter::teamModel();

        return $this->findOrNotFound($modelClass::query(), $id);
    }
}
