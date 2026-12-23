<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\AcceptsTeamInvitations;
use AnilcanCakir\MagicStarter\Contracts\CreatesUsers;
use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Requests\LoginRequest;
use AnilcanCakir\MagicStarter\Http\Requests\RegisterRequest;
use AnilcanCakir\MagicStarter\Http\Requests\SwitchTeamRequest;
use AnilcanCakir\MagicStarter\Http\Resources\UserResource;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\HashCheck;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Handles password authentication, registration, and team switching.
 */
class AuthController
{
    use AuthenticatesUsers;

    /**
     * Handle a registration request.
     *
     * A registration may answer a team invitation (`invitation`, its token).
     * When the token names a live invitation sent to the registering address,
     * the link in that inbox has proved the mailbox: the account is created
     * verified, joins the team through {@see AcceptsTeamInvitations}, switches
     * to it, and the response carries `joined_team`. Any other token registers
     * exactly as a registration without one.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        // 1. Only a matching invitation proves the address; the request never sets the verified timestamp.
        $invitation = $this->invitationFor($request);
        $input = Arr::except($request->validated(), ['invitation']);

        if ($invitation !== null) {
            $input['email_verified_at'] = now();
        }

        // 2. Create the user; Registered gives them their personal team.
        $user = app(CreatesUsers::class)->create($input);

        event(new Registered($user));

        // An address born verified is announced as a provider-vouched one is, so whatever waits on a
        // verified address (the support desk's linking) runs now. A host creator that dropped the
        // timestamp leaves the address unverified, and nothing is announced.
        if ($user instanceof MustVerifyEmail && $user->hasVerifiedEmail()) {
            event(new Verified($user));
        }

        // 3. Join the invited team, which becomes the current one.
        $joinedTeam = $invitation !== null && $user instanceof Model
            ? $this->joinInvitedTeam($user, $invitation)
            : null;

        // The mailbox owner may claim the new account while its listeners run; the
        // registration then ends signed out, with a 401.
        $response = $this->authenticatedResponse(
            $user,
            $request,
            $this->guardSignIn($user, fn (): string => $this->createAuthToken($user, $request)),
            (string) __('magic-starter::auth.registration_successful'),
            201,
        );

        if ($joinedTeam === null) {
            return $response;
        }

        return $response->setData([
            ...$response->getData(true),
            'joined_team' => [
                'id' => (string) $joinedTeam->getKey(),
                'name' => $joinedTeam->getAttribute('name'),
            ],
        ]);
    }

    /**
     * Handle a login request.
     *
     * Resolves the user by whichever identifier (email or phone) is
     * provided in the request. When 2FA is enabled for the user,
     * returns a challenge token instead of the auth response.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $userModel = MagicStarter::userModel();

        // 1. Resolve user by the provided identifier (email or phone). Only a validated one counts: an email sent
        //    where the phone alone signs in has no rule, and its null would match any account without an email.
        $field = filled($request->validated('email')) ? 'email' : 'phone';
        $identifier = $request->validated($field);

        $user = $identifier === null
            ? null
            : $userModel::query()->where($field, $identifier)->first();

        // 2. Verify the password before looking at the user, so every refusal costs one hash check.
        $password = (string) $request->validated('password');
        $passes = app(HashCheck::class)->passes($password, (string) $user?->password);

        if ($user === null || ! $passes) {
            return $this->invalidCredentials();
        }

        // 3. Challenge a confirmed second factor, else issue a full auth token. A
        //    claim or a reset since step 1 replaced the password just checked.
        try {
            $this->renewPasswordHash($user, $password);

            return $this->signInResponse(
                $user,
                $request,
                (string) __('magic-starter::auth.login_successful'),
                remember: $request->boolean('remember_me'),
            );
        } catch (AuthenticationException) {
            return $this->invalidCredentials();
        }
    }

    /**
     * Renew a hash of an older cost while the password is here: it is checked faster than the stand-in of
     * {@see HashCheck}, which would tell the account apart. A password changed since the check stays, and one the
     * hasher no longer takes (`hashing.bcrypt.limit`) keeps its hash.
     */
    private function renewPasswordHash(Model&Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        $checked = (string) $user->getAttribute('password');

        if (! config('hashing.rehash_on_login', true) || ! Hash::needsRehash($checked)) {
            return;
        }

        try {
            $renewed = Hash::driver()->make($password);
        } catch (InvalidArgumentException) {
            // Not the caught exception: its trace holds the password.
            report(new RuntimeException('The configured hasher does not take a password that is in use.'));

            return;
        }

        SignInStamp::guard($user, function (Model $locked) use ($user, $checked, $renewed): void {
            if ($locked->getAttribute('password') === $checked) {
                $user->forceFill(['password' => $renewed])->save();
            }
        });
    }

    private function invalidCredentials(): JsonResponse
    {
        return response()->json([
            'message' => __('magic-starter::auth.invalid_credentials'),
        ], 401);
    }

    /**
     * Handle a logout request.
     *
     * An account revokes only the token it presented, so its other devices stay
     * signed in. A guest ends its session for good: every token it holds is
     * revoked and its `device_id` is released, the way a claim consumes one.
     * A guest has no credential besides those two, so leaving either behind let
     * the next person on the device resume the row, by a guest login with the
     * device id or by a claim made with a token the guest still held.
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ((bool) ($user->is_guest ?? false)) {
            // One transaction, so a guest is never left half ended: tokens gone
            // but still findable by its device id, or the reverse.
            DB::transaction(function () use ($user): void {
                app(RevokesApiTokens::class)->revoke($user);

                // `forceFill` because `device_id` is system-managed and kept out
                // of the published User stub's $fillable.
                $user->forceFill(['device_id' => null])->save();
            });
        } else {
            $user?->currentAccessToken()?->delete();
        }

        return response()->json([
            'data' => null, 'message' => __('magic-starter::auth.logged_out'),
        ]);
    }

    /**
     * Get the authenticated user.
     */
    public function user(Request $request): JsonResponse
    {
        return response()->json([
            'data' => new UserResource($request->user()),
        ]);
    }

    /**
     * Switch the user's current team.
     */
    public function switchTeam(SwitchTeamRequest $request): JsonResponse
    {
        $teamId = $request->validated('team_id');
        $user = $request->user();

        if (! $user->allTeams()->contains('id', $teamId)) {
            return response()->json([
                'message' => __('magic-starter::teams.not_a_member'),
            ], 403);
        }

        $this->switchCurrentTeam($user, $teamId);

        return response()->json([
            'data' => new UserResource($request->user()->fresh()),
            'message' => __('magic-starter::teams.switched'),
        ]);
    }

    /**
     * The invitation a registration answers, when it is one the registering address may use.
     *
     * Null without the teams feature, for an unknown or expired token, and
     * for an invitation sent to another address (compared ignoring case).
     */
    private function invitationFor(RegisterRequest $request): ?Model
    {
        $token = $request->validated('invitation');
        $email = $request->validated('email');

        if (! Features::hasTeamFeatures() || ! is_string($token) || ! is_string($email)) {
            return null;
        }

        $invitation = MagicStarter::teamInvitationModel()::query()->where('token', $token)->first();

        if ($invitation === null
            || $invitation->isExpired()
            || mb_strtolower($invitation->email) !== mb_strtolower($email)
        ) {
            return null;
        }

        return $invitation;
    }

    /**
     * Join the invitation's team as the new user and make it their current team.
     *
     * Returns the team joined, or null when the accepter refused.
     */
    private function joinInvitedTeam(Model&Authenticatable $user, Model $invitation): ?Model
    {
        $teamId = $invitation->getAttribute('team_id');

        // A refusal (a member cap from the binding's hook, or a race that expired
        // the invitation) must not undo a registration that already happened.
        // The invitation stays for the accept screen to explain, and the address
        // stays verified because the token still proved the mailbox.
        try {
            app(AcceptsTeamInvitations::class)->accept($user, $invitation);
        } catch (ValidationException) {
            return null;
        }

        $this->switchCurrentTeam($user, $teamId);

        return MagicStarter::teamModel()::query()->findOrFail($teamId);
    }

    /**
     * Persist `$teamId` as the user's current team.
     */
    private function switchCurrentTeam(Model $user, mixed $teamId): void
    {
        // current_team_id is a system-managed field deliberately kept out of
        // the User model's $fillable; forceFill persists it regardless of the
        // consumer model's mass-assignment guard (mirrors Jetstream switchTeam).
        $user->forceFill([
            'current_team_id' => $teamId,
        ])->save();

        // The response reads the current team and the team list, which the
        // personal team's creation may have cached.
        $user->unsetRelation('currentTeam')->unsetRelation('teams');
    }
}
