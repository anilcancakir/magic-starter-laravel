<?php

namespace AnilcanCakir\MagicStarter\Tests\Http\Controllers;

use AnilcanCakir\MagicStarter\Actions\AcceptTeamInvitation;
use AnilcanCakir\MagicStarter\Contracts\AcceptsTeamInvitations;
use AnilcanCakir\MagicStarter\Contracts\InvitesTeamMembers;
use AnilcanCakir\MagicStarter\Events\TeamMemberJoined;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\TeamInvitationController;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\MagicStarterServiceProvider;
use AnilcanCakir\MagicStarter\Models\SocialAccount;
use AnilcanCakir\MagicStarter\Tests\TestCase;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

final class TeamInvitationControllerTest extends TestCase
{
    /**
     * An address Sign in with Apple hands out when the person hides their own.
     */
    private const RELAY_EMAIL = 'x7k2m9@privaterelay.appleid.com';

    protected function setUp(): void
    {
        parent::setUp();

        MagicStarter::reset();

        \call_user_func('config', [
            'database.default' => 'testing',
            'database.connections.testing' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'magic-starter.models.user' => TeamInvitationControllerTestUser::class,
            'magic-starter.models.team' => TeamInvitationControllerTestTeam::class,
            'magic-starter.models.team_invitation' => TeamInvitationControllerTestInvitation::class,
            'magic-starter.models.membership' => TeamInvitationControllerTestMembership::class,
        ]);

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('password')->nullable();
            $table->string('current_team_id')->nullable();
            $table->timestamps();
        });

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('name');
            $table->boolean('personal_team')->default(false);
            $table->string('profile_photo_path', 2048)->nullable();
            $table->timestamps();
        });

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'team_user', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->uuid('user_id');
            $table->string('role')->nullable();
            $table->timestamps();
        });

        \call_user_func([\call_user_func('app', 'db.schema'), 'create'], 'team_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('team_id');
            $table->string('email');
            $table->string('role')->nullable()->default('member');
            $table->string('token')->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        \call_user_func('app')->singleton('gate', function ($app) {
            return new \Illuminate\Auth\Access\Gate($app, function (): mixed {
                return \call_user_func('auth')->user();
            });
        });

        \call_user_func('app')->alias('gate', \Illuminate\Contracts\Auth\Access\Gate::class);

        \call_user_func('app', 'gate')->policy(
            TeamInvitationControllerTestTeam::class,
            \AnilcanCakir\MagicStarter\Policies\TeamPolicy::class,
        );

        $this->app->instance(InvitesTeamMembers::class, new class implements InvitesTeamMembers
        {
            public function invite(\Illuminate\Contracts\Auth\Authenticatable $user, \Illuminate\Database\Eloquent\Model $team, string $email, string $role): \Illuminate\Database\Eloquent\Model
            {
                return $team->invitations()->create([
                    'email' => $email,
                    'role' => $role,
                    'token' => \call_user_func('str')->random(32),
                ]);
            }
        });

        \call_user_func('app', 'router')->get('/teams/{team}/invitations', [TeamInvitationController::class, 'index']);
        \call_user_func('app', 'router')->post('/teams/{team}/invitations', [TeamInvitationController::class, 'store']);
        \call_user_func('app', 'router')->delete('/teams/{team}/invitations/{invitation}', [TeamInvitationController::class, 'destroy']);
        \call_user_func('app', 'router')->post('/invitations/{token}/accept', [TeamInvitationController::class, 'accept']);
        \call_user_func('app', 'router')->get('/invitations/{token}', [TeamInvitationController::class, 'show']);
    }

    public function test_index_lists_team_invitations(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create(['email' => 'invitee@test.dev', 'role' => 'member', 'token' => 'tok-1']);

        $this->actingAs($owner)
            ->getJson('/teams/' . $team->id . '/invitations')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $invitation->id)
            ->assertJsonMissingPath('data.0.token');
    }

    public function test_index_bounds_the_page_size(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);

        foreach (['101' => 100, '0' => 1, '-1' => 1, 'abc' => 15] as $asked => $expected) {
            $this->actingAs($owner)
                ->getJson("/teams/{$team->id}/invitations?per_page={$asked}")
                ->assertOk()
                ->assertJsonPath('meta.per_page', $expected);
        }
    }

    public function test_index_past_the_last_page_is_empty_however_far(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => 'invitee@test.dev', 'role' => 'member', 'token' => 'tok-1']);

        $this->actingAs($owner)
            ->getJson("/teams/{$team->id}/invitations?per_page=100&page=9223372036854775807")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * The acceptance token proves the invited mailbox: a sign-up through it
     * gets a verified address. An inviter who could read it could therefore
     * make a verified account on any address they invite.
     */
    public function test_store_never_hands_the_inviter_the_acceptance_token(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);

        $this->actingAs($owner)
            ->postJson('/teams/' . $team->id . '/invitations', [
                'email' => 'new@test.dev',
                'role' => 'editor',
            ])
            ->assertStatus(201)
            ->assertJsonMissingPath('data.token');
    }

    public function test_an_invitation_used_by_another_account_answers_404(): void
    {
        config()->set('magic-starter.invitation_confirm_email_mismatch', true);
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => 'invitee@test.dev', 'role' => 'member', 'token' => 'spent-token']);
        $accepter = new class implements AcceptsTeamInvitations
        {
            public function accept(AuthenticatableContract $user, Model $invitation): void
            {
                // Another account consumed the row after this request read it.
                $invitation->newQuery()->whereKey($invitation->getKey())->delete();

                (new AcceptTeamInvitation)->accept($user, $invitation);
            }
        };
        $this->app->instance(AcceptsTeamInvitations::class, $accepter);
        $stranger = TeamInvitationControllerTestUser::query()->create(['name' => 'Stranger', 'email' => 'stranger@test.dev']);

        $this->actingAs($stranger)
            ->postJson('/invitations/spent-token/accept', ['confirm_email_mismatch' => true])
            ->assertNotFound()
            ->assertJsonPath('code', 'not_found');

        $this->assertFalse($team->users()->whereKey($stranger->id)->exists());
    }

    public function test_store_creates_invitation_via_contract_action(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);

        $this->actingAs($owner)
            ->postJson('/teams/' . $team->id . '/invitations', [
                'email' => 'new@test.dev',
                'role' => 'editor',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.email', 'new@test.dev')
            ->assertJsonPath('data.role', 'editor');

        $this->assertTrue($team->fresh()->invitations()->where('email', 'new@test.dev')->exists());
    }

    public function test_destroy_cancels_invitation_for_same_team(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create(['email' => 'invitee@test.dev', 'role' => 'member', 'token' => 'tok-2']);

        $this->actingAs($owner)
            ->deleteJson('/teams/' . $team->id . '/invitations/' . $invitation->id)
            ->assertOk()
            ->assertJsonPath('message', 'Invitation canceled successfully.');

        $invitationModelClass = MagicStarter::teamInvitationModel();
        $this->assertNull($invitationModelClass::query()->find($invitation->id));
    }

    public function test_accept_adds_user_to_team_and_deletes_invitation(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create([
            'email' => $invitee->email,
            'role' => 'admin',
            'token' => 'accept-token',
        ]);

        $this->actingAs($invitee)
            ->postJson('/invitations/accept-token/accept')
            ->assertOk()
            ->assertJsonPath('message', 'Invitation accepted. You have joined the team.');

        $this->assertTrue($team->fresh()->users()->where('user_id', $invitee->id)->exists());
        $this->assertSame('admin', $team->fresh()->users()->find($invitee->id)?->pivot?->role);
        $invitationModelClass = MagicStarter::teamInvitationModel();
        $this->assertNull($invitationModelClass::query()->find($invitation->id));
    }

    public function test_accept_dispatches_joined_once_even_when_the_link_is_followed_twice(): void
    {
        Event::fake([TeamMemberJoined::class]);
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create([
            'email' => $invitee->email,
            'role' => 'member',
            'token' => 'accept-token',
        ]);

        $this->actingAs($invitee)->postJson('/invitations/accept-token/accept')->assertOk();
        $this->actingAs($invitee)->postJson('/invitations/accept-token/accept')->assertNotFound();

        Event::assertDispatchedTimes(TeamMemberJoined::class, 1);
        Event::assertDispatched(
            TeamMemberJoined::class,
            fn (TeamMemberJoined $event): bool => $event->teamId === (string) $team->id
                && $event->userId === (string) $invitee->id
                && $event->actorId === (string) $invitee->id,
        );
    }

    public function test_accept_rejects_when_email_does_not_match(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create([
            'email' => 'invitee@test.dev',
            'role' => 'admin',
            'token' => 'accept-token',
        ]);

        $otherUser = TeamInvitationControllerTestUser::query()->create(['name' => 'Other', 'email' => 'other@test.dev']);

        $this->actingAs($otherUser)
            ->postJson('/invitations/accept-token/accept')
            ->assertStatus(403)
            ->assertJsonPath('message', 'This invitation was sent to a different email address.');
    }

    public function test_accept_rejects_expired_invitation(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create([
            'email' => 'invitee@test.dev',
            'role' => 'admin',
            'token' => 'accept-token',
            'expires_at' => now()->subDay(),
        ]);

        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);

        $this->actingAs($invitee)
            ->postJson('/invitations/accept-token/accept')
            ->assertStatus(410)
            ->assertJsonPath('message', 'This invitation has expired.');

        $invitationModelClass = MagicStarter::teamInvitationModel();
        $this->assertNull($invitationModelClass::query()->find($invitation->id));
    }

    /**
     * Accepting an invitation you no longer need is a 200, not an error, and it
     * clears the invitation.
     *
     * The row can outlive the reason for it: an admin adds the person directly
     * while the mail is in their inbox, or the same link is opened twice. The
     * person did nothing wrong and is already where the link was taking them,
     * so the endpoint tidies up rather than refusing. Without the delete the
     * invitation would sit in the team's pending list for good, since accepting
     * it again lands here again.
     */
    public function test_accept_clears_the_invitation_when_the_user_already_joined(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create([
            'email' => $invitee->email,
            'role' => 'admin',
            'token' => 'already-joined-token',
        ]);

        // The admin added them directly while the invitation was in flight.
        $team->users()->attach($invitee->id, ['role' => 'member']);

        $this->actingAs($invitee)
            ->postJson('/invitations/already-joined-token/accept')
            ->assertOk()
            ->assertJsonPath('message', 'You are already a member of this team.');

        $invitationModelClass = MagicStarter::teamInvitationModel();
        $this->assertNull($invitationModelClass::query()->find($invitation->id));

        $this->assertSame(1, $team->fresh()->users()->count(), 'The membership must not be duplicated.');
        $this->assertSame('member', $team->fresh()->users()->find($invitee->id)?->pivot?->role, 'The existing role must survive.');
    }

    /**
     * The owner reaches the same answer, and by the other half of the same
     * check: ownership lives on `teams.user_id` and writes no pivot row, so a
     * membership query alone would let the owner attach themselves as a member
     * of their own team.
     */
    public function test_accept_clears_the_invitation_when_the_user_owns_the_team(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create([
            'email' => $owner->email,
            'role' => 'admin',
            'token' => 'owner-token',
        ]);

        $this->actingAs($owner)
            ->postJson('/invitations/owner-token/accept')
            ->assertOk()
            ->assertJsonPath('message', 'You are already a member of this team.');

        $invitationModelClass = MagicStarter::teamInvitationModel();
        $this->assertNull($invitationModelClass::query()->find($invitation->id));

        $this->assertSame(0, $team->fresh()->users()->count(), 'The owner must not gain a pivot row.');
    }

    /**
     * The same answer reaches the caller in the caller's language.
     *
     * Under `en` a key that resolved to nothing is indistinguishable from one
     * that resolved: `__()` returns its argument on a miss and the English line
     * happens to be the sentence the tests above expect.
     */
    public function test_accept_answers_the_already_joined_case_in_the_callers_locale(): void
    {
        \call_user_func('app')->setLocale('tr');

        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create([
            'email' => $owner->email,
            'role' => 'admin',
            'token' => 'owner-token-tr',
        ]);

        $this->actingAs($owner)
            ->postJson('/invitations/owner-token-tr/accept')
            ->assertOk()
            ->assertJsonPath('message', 'Bu takımın zaten üyesisiniz.');
    }

    public function test_index_returns_403_for_non_owner(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $member = TeamInvitationControllerTestUser::query()->create(['name' => 'Member', 'email' => 'member@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($member)
            ->getJson('/teams/' . $team->id . '/invitations')
            ->assertStatus(403);
    }

    public function test_store_returns_422_for_duplicate_invitation(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => 'dup@test.dev', 'role' => 'member', 'token' => 'tok-dup']);
        $this->actingAs($owner)
            ->postJson('/teams/' . $team->id . '/invitations', [
                'email' => 'dup@test.dev',
                'role' => 'editor',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);
    }

    public function test_store_returns_422_for_existing_member(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $member = TeamInvitationControllerTestUser::query()->create(['name' => 'Member', 'email' => 'member@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($owner)
            ->postJson('/teams/' . $team->id . '/invitations', [
                'email' => $member->email,
                'role' => 'editor',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors']);
    }

    public function test_accept_returns_404_for_invalid_token(): void
    {
        $user = TeamInvitationControllerTestUser::query()->create(['name' => 'User', 'email' => 'user@test.dev']);
        // A spent invitation answers the same coded 404 as one another account used mid-request, so a
        // client can tell it from a missing route.
        $this->actingAs($user)
            ->postJson('/invitations/nonexistent-token/accept')
            ->assertStatus(404)
            ->assertExactJson([
                'message' => 'This invitation is invalid or has already been used.',
                'code' => 'not_found',
            ]);
    }

    /**
     * The three answers a client parses, pinned to their exact bodies: the
     * accept moved behind a contract, and a body that grew a key or lost
     * `data` would pass every `assertJsonPath` above. Both 200s name the team
     * the person now works in, so the client can follow without a refetch.
     */
    public function test_accept_keeps_the_wire_shape_of_each_answer(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => $invitee->email, 'role' => 'admin', 'token' => 'shape-accepted']);
        $team->invitations()->create(['email' => $owner->email, 'role' => 'admin', 'token' => 'shape-joined']);
        $team->invitations()->create([
            'email' => $invitee->email,
            'role' => 'admin',
            'token' => 'shape-expired',
            'expires_at' => now()->subDay(),
        ]);

        $this->actingAs($invitee)
            ->postJson('/invitations/shape-expired/accept')
            ->assertStatus(410)
            ->assertExactJson(['message' => 'This invitation has expired.', 'code' => 'expired']);

        $this->actingAs($owner)
            ->postJson('/invitations/shape-joined/accept')
            ->assertOk()
            ->assertExactJson([
                'data' => ['team_id' => (string) $team->id],
                'message' => 'You are already a member of this team.',
            ]);

        $this->actingAs($invitee)
            ->postJson('/invitations/shape-accepted/accept')
            ->assertOk()
            ->assertExactJson([
                'data' => ['team_id' => (string) $team->id],
                'message' => 'Invitation accepted. You have joined the team.',
            ]);
    }

    /**
     * Joining moves the person into the team they joined, persisted the way
     * `PUT user/current-team` persists it, so the next screen is that team.
     */
    public function test_accept_switches_the_current_team_to_the_joined_team(): void
    {
        [$team] = $this->teamWithInvitation('ayse@example.com', 'switch-join');
        $invitee = $this->makeUser('ayse@example.com');
        $elsewhere = TeamInvitationControllerTestTeam::query()->create([
            'user_id' => $invitee->id,
            'name' => 'Personal',
            'personal_team' => true,
        ]);
        $invitee->forceFill(['current_team_id' => $elsewhere->id])->save();

        $this->actingAs($invitee)
            ->postJson('/invitations/switch-join/accept')
            ->assertOk()
            ->assertJsonPath('data.team_id', (string) $team->id);

        $this->assertSame((string) $team->id, (string) $invitee->fresh()->current_team_id);
    }

    /**
     * A person who already belongs lands on the team as well: they followed
     * the link to get there.
     */
    public function test_accept_switches_the_current_team_when_the_user_already_belongs(): void
    {
        [$team] = $this->teamWithInvitation('ayse@example.com', 'switch-member');
        $invitee = $this->makeUser('ayse@example.com');
        $team->users()->attach($invitee->id, ['role' => 'member']);

        $this->actingAs($invitee)
            ->postJson('/invitations/switch-member/accept')
            ->assertOk()
            ->assertJsonPath('data.team_id', (string) $team->id)
            ->assertJsonPath('message', 'You are already a member of this team.');

        $this->assertSame((string) $team->id, (string) $invitee->fresh()->current_team_id);
    }

    /**
     * A refused join switches nothing: the person is not in the team.
     */
    public function test_accept_does_not_switch_the_current_team_on_a_refusal(): void
    {
        [, $invitation] = $this->teamWithInvitation('ayse@example.com', 'switch-expired', [
            'expires_at' => now()->subDay(),
        ]);
        $invitee = $this->makeUser('ayse@example.com');

        $this->actingAs($invitee)->postJson('/invitations/switch-expired/accept')->assertStatus(410);

        $this->assertNull($invitee->fresh()->current_team_id);
        $this->assertNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * The preview a person sees before signing in: the team, the role and the
     * address the invitation went to, and nothing a guess at a token could
     * use to learn more (no token, no team id, no member, no inviter address).
     */
    public function test_preview_answers_the_invitation_summary_to_a_guest(): void
    {
        [$team] = $this->teamWithInvitation('ayse@example.com', 'preview-token', [
            'expires_at' => Carbon::parse('2030-01-02 03:04:05', 'UTC'),
        ]);
        $team->users()->attach($this->makeUser('member@test.dev')->id, ['role' => 'member']);

        $this->getJson('/invitations/preview-token')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'team' => [
                        'name' => 'A Team',
                    ],
                    'inviter' => null,
                    'email' => 'ayse@example.com',
                    'role' => 'admin',
                    'expires_at' => '2030-01-02T03:04:05+00:00',
                ],
            ])
            ->assertDontSee('preview-token')
            ->assertDontSee((string) $team->id)
            ->assertDontSee('member@test.dev')
            ->assertDontSee('owner-preview-token@test.dev');
    }

    public function test_preview_answers_a_null_expiry_for_an_invitation_that_never_expires(): void
    {
        $this->teamWithInvitation('ayse@example.com', 'preview-forever');

        $this->getJson('/invitations/preview-forever')
            ->assertOk()
            ->assertJsonPath('data.expires_at', null);
    }

    /**
     * An expired invitation answers 410 with the accept's own sentence and
     * code, and a GET leaves the row alone: only the accept consumes it.
     */
    public function test_preview_answers_410_for_an_expired_invitation_without_deleting_it(): void
    {
        [, $invitation] = $this->teamWithInvitation('ayse@example.com', 'preview-expired', [
            'expires_at' => now()->subDay(),
        ]);

        $this->getJson('/invitations/preview-expired')
            ->assertStatus(410)
            ->assertExactJson(['message' => 'This invitation has expired.', 'code' => 'expired']);

        $this->assertNotNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    public function test_preview_answers_404_for_an_unknown_token(): void
    {
        $this->getJson('/invitations/no-such-token')
            ->assertNotFound()
            ->assertExactJson([
                'message' => 'This invitation is invalid or has already been used.',
                'code' => 'not_found',
            ]);
    }

    /**
     * Through the package's own routes the preview needs no session: the
     * person opening the link may not have an account yet.
     */
    public function test_preview_route_is_public_when_teams_are_on(): void
    {
        $this->bootPackageRoutes([Features::teams()]);
        $this->teamWithInvitation('ayse@example.com', 'public-preview');

        $this->getJson('/invitations/public-preview')
            ->assertOk()
            ->assertJsonPath('data.team.name', 'A Team');
    }

    public function test_preview_route_is_absent_when_teams_are_off(): void
    {
        $this->bootPackageRoutes([]);
        $this->teamWithInvitation('ayse@example.com', 'no-teams-preview');

        $this->getJson('/invitations/no-teams-preview')->assertNotFound();
    }

    /**
     * A link opened twice joins once: the first accept consumes the token, so
     * the second finds no invitation at all.
     */
    public function test_accept_twice_with_the_same_token_attaches_once(): void
    {
        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => $invitee->email, 'role' => 'admin', 'token' => 'twice-token']);

        $this->actingAs($invitee)->postJson('/invitations/twice-token/accept')->assertOk();
        $this->actingAs($invitee)->postJson('/invitations/twice-token/accept')->assertStatus(404);

        $this->assertSame(1, $team->fresh()->users()->count());
    }

    /**
     * The endpoint resolves whatever is bound over the contract, so an app can
     * refuse a join (a plan's member cap) and the endpoint answers the refusal
     * as the contract's validation error, with nothing attached and the
     * invitation left for a retry after the cap is lifted.
     */
    public function test_accept_answers_a_refusal_from_the_bound_contract(): void
    {
        $this->app->instance(AcceptsTeamInvitations::class, new class extends AcceptTeamInvitation
        {
            protected function ensureCanJoin(Model $team, AuthenticatableContract $user): void
            {
                $message = 'This household is full.';
                $exception = ValidationException::withMessages(['invitation' => $message]);
                $exception->response = new JsonResponse([
                    'message' => $message,
                    'code' => 'member_limit_reached',
                    'errors' => $exception->errors(),
                ], 422);

                throw $exception;
            }
        });

        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $invitee = TeamInvitationControllerTestUser::query()->create(['name' => 'Invitee', 'email' => 'invitee@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $invitation = $team->invitations()->create(['email' => $invitee->email, 'role' => 'admin', 'token' => 'full-token']);

        $this->actingAs($invitee)
            ->postJson('/invitations/full-token/accept')
            ->assertStatus(422)
            ->assertJsonPath('code', 'member_limit_reached')
            ->assertJsonPath('message', 'This household is full.');

        $this->assertSame(0, $team->fresh()->users()->count());
        $this->assertNotNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * The email check stays with the endpoint, ahead of the contract: a
     * binding never sees an invitation addressed to somebody else.
     */
    public function test_accept_does_not_call_the_contract_for_a_different_email(): void
    {
        $this->app->instance(AcceptsTeamInvitations::class, new class implements AcceptsTeamInvitations
        {
            public function accept(AuthenticatableContract $user, Model $invitation): void
            {
                throw new LogicException('The contract must not run for a mismatched email.');
            }
        });

        $owner = TeamInvitationControllerTestUser::query()->create(['name' => 'Owner', 'email' => 'owner@test.dev']);
        $other = TeamInvitationControllerTestUser::query()->create(['name' => 'Other', 'email' => 'other@test.dev']);
        $team = TeamInvitationControllerTestTeam::query()->create(['user_id' => $owner->id, 'name' => 'A Team', 'personal_team' => false]);
        $team->invitations()->create(['email' => 'invitee@test.dev', 'role' => 'admin', 'token' => 'mismatch-token']);

        $this->actingAs($other)
            ->postJson('/invitations/mismatch-token/accept')
            ->assertStatus(403);
    }

    public function test_the_email_mismatch_confirmation_is_off_by_default(): void
    {
        $this->assertFalse(config('magic-starter.invitation_confirm_email_mismatch'));
    }

    /**
     * With the flag off a different email is refused with `code: wrong_email`,
     * relay address or not, and a confirmation flag in the request changes
     * nothing.
     */
    public function test_accept_keeps_the_403_for_a_different_email_while_confirmation_is_off(): void
    {
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'mismatch-off');

        foreach ([$this->makeUser('other@test.dev'), $this->makeUser(self::RELAY_EMAIL)] as $user) {
            foreach ([[], ['confirm_email_mismatch' => true]] as $payload) {
                $this->actingAs($user)
                    ->postJson('/invitations/mismatch-off/accept', $payload)
                    ->assertStatus(403)
                    ->assertExactJson([
                        'message' => 'This invitation was sent to a different email address.',
                        'code' => 'wrong_email',
                    ]);
            }
        }

        $this->assertSame(0, $team->fresh()->users()->count());
        $this->assertNotNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * The first call only asks: nothing is attached and the invitation is not
     * consumed. The repeat call carrying the confirmation joins through the
     * same contract as any other accept, with the invitation's role.
     */
    public function test_accept_asks_a_user_with_another_email_to_confirm_and_then_joins(): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'mismatch-on');
        $user = $this->makeUser('ayse.work@example.org');

        $this->actingAs($user)
            ->postJson('/invitations/mismatch-on/accept')
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'This invitation was sent to a different email address. Confirm to join with this account.',
                'code' => 'email_mismatch',
                'requires_confirmation' => true,
                'masked_email' => 'a***@example.com',
            ]);

        $this->assertSame(0, $team->fresh()->users()->count(), 'The question must not attach anybody.');
        $this->assertNotNull(
            TeamInvitationControllerTestInvitation::query()->find($invitation->id),
            'The question must not consume the invitation.',
        );

        $this->actingAs($user)
            ->postJson('/invitations/mismatch-on/accept', ['confirm_email_mismatch' => true])
            ->assertOk()
            ->assertExactJson([
                'data' => ['team_id' => (string) $team->id],
                'message' => 'Invitation accepted. You have joined the team.',
            ]);

        $this->assertSame('admin', $team->fresh()->users()->find($user->id)?->pivot?->role);
        $this->assertSame((string) $team->id, (string) $user->fresh()->current_team_id);
        $this->assertNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * With the flag on, how the account signed in does not matter: a relay
     * address, an Apple or Google link, or a plain password account with
     * another address is asked the same question. An application without
     * social login has no `social_accounts` table, and the check must not
     * reach for it.
     */
    public function test_accept_asks_any_user_with_an_email_whatever_their_sign_in_method(): void
    {
        $this->enableEmailMismatchConfirmation();
        $this->teamWithInvitation('ayse@example.com', 'any-method');

        $this->actingAs($this->makeUser('other@test.dev'))
            ->postJson('/invitations/any-method/accept')
            ->assertStatus(409)
            ->assertJsonPath('code', 'email_mismatch');

        $this->enableSocialLogin();
        $relay = $this->makeUser(self::RELAY_EMAIL);
        $apple = $this->makeUser('apple@example.org');
        $this->linkProvider($apple, 'apple');
        $google = $this->makeUser('google@example.org');
        $this->linkProvider($google, 'google');

        foreach ([$relay, $apple, $google] as $user) {
            $this->actingAs($user)
                ->postJson('/invitations/any-method/accept')
                ->assertStatus(409)
                ->assertJsonPath('code', 'email_mismatch')
                ->assertJsonPath('requires_confirmation', true);
        }
    }

    /**
     * A guest-auth session may set an unclaimed address through its profile,
     * but a device-bound guest is not a person to seat on a team: it keeps the
     * 403 even with an address and the confirmation on.
     */
    public function test_accept_keeps_the_403_for_a_guest_account_with_an_address(): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team] = $this->teamWithInvitation('ayse@example.com', 'guest-with-email');
        $guest = $this->makeUser('set-by-guest@example.com');
        $guest->setAttribute('is_guest', true);

        $this->actingAs($guest)
            ->postJson('/invitations/guest-with-email/accept', ['confirm_email_mismatch' => true])
            ->assertStatus(403)
            ->assertJsonPath('code', 'wrong_email');

        $this->assertSame(0, $team->fresh()->users()->count());
    }

    /**
     * A user without an address (a guest) can never match, and nothing about
     * the account opens the question for them, not even an Apple link: there
     * is no address to have been invited at.
     */
    #[DataProvider('missingEmails')]
    public function test_accept_keeps_the_403_for_a_user_without_an_email(?string $email): void
    {
        $this->enableEmailMismatchConfirmation();
        $this->enableSocialLogin();
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'no-email');
        $guest = $this->makeUser($email);
        $this->linkProvider($guest, 'apple');

        foreach ([[], ['confirm_email_mismatch' => true]] as $payload) {
            $this->actingAs($guest)
                ->postJson('/invitations/no-email/accept', $payload)
                ->assertStatus(403)
                ->assertExactJson([
                    'message' => 'This invitation was sent to a different email address.',
                    'code' => 'wrong_email',
                ]);
        }

        $this->assertSame(0, $team->fresh()->users()->count());
        $this->assertNotNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function missingEmails(): array
    {
        return [
            'null' => [null],
            'an empty string' => [''],
        ];
    }

    /**
     * Only a real yes confirms. Anything else is the question again, so a
     * client that sends the field blank cannot join by accident.
     */
    #[DataProvider('refusedConfirmations')]
    public function test_accept_asks_again_unless_the_confirmation_is_true(mixed $value): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team] = $this->teamWithInvitation('ayse@example.com', 'not-confirmed');

        $this->actingAs($this->makeUser(self::RELAY_EMAIL))
            ->postJson('/invitations/not-confirmed/accept', ['confirm_email_mismatch' => $value])
            ->assertStatus(409);

        $this->assertSame(0, $team->fresh()->users()->count());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function refusedConfirmations(): array
    {
        return [
            'false' => [false],
            'null' => [null],
            'zero' => [0],
            'the word no' => ['no'],
            'the word false' => ['false'],
            'an empty string' => [''],
        ];
    }

    /**
     * Turning the flag on changes nothing for the person the invitation was
     * sent to: there is no question to ask.
     */
    public function test_accept_does_not_ask_the_invited_person_to_confirm(): void
    {
        $this->enableEmailMismatchConfirmation();
        $invitee = $this->makeUser('Ayse@Example.com');
        [$team] = $this->teamWithInvitation('ayse@example.com', 'matched-on');

        $this->actingAs($invitee)
            ->postJson('/invitations/matched-on/accept')
            ->assertOk()
            ->assertExactJson([
                'data' => ['team_id' => (string) $team->id],
                'message' => 'Invitation accepted. You have joined the team.',
            ]);

        $this->assertTrue($team->fresh()->users()->where('user_id', $invitee->id)->exists());
    }

    /**
     * The confirmation is not a way round the expiry: the invitation is
     * deleted and answers 410 once the person has confirmed.
     */
    public function test_accept_still_refuses_an_expired_invitation_after_confirmation(): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'expired-on', [
            'expires_at' => now()->subDay(),
        ]);

        $this->actingAs($this->makeUser(self::RELAY_EMAIL))
            ->postJson('/invitations/expired-on/accept', ['confirm_email_mismatch' => true])
            ->assertStatus(410)
            ->assertExactJson(['message' => 'This invitation has expired.', 'code' => 'expired']);

        $this->assertSame(0, $team->fresh()->users()->count());
        $this->assertNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * A confirmed accept runs the same contract as any other, so the hook an
     * application binds still refuses a join (a member cap) and the invitation
     * stays for a retry. The unconfirmed call never reaches the contract.
     */
    public function test_accept_runs_the_bound_contract_only_after_confirmation(): void
    {
        $this->enableEmailMismatchConfirmation();
        $this->app->instance(AcceptsTeamInvitations::class, new class extends AcceptTeamInvitation
        {
            public int $calls = 0;

            protected function ensureCanJoin(Model $team, AuthenticatableContract $user): void
            {
                $this->calls++;

                $message = 'This household is full.';
                $exception = ValidationException::withMessages(['invitation' => $message]);
                $exception->response = new JsonResponse([
                    'message' => $message,
                    'code' => 'member_limit_reached',
                    'errors' => $exception->errors(),
                ], 422);

                throw $exception;
            }
        });
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'capped-on');
        $relay = $this->makeUser(self::RELAY_EMAIL);

        $this->actingAs($relay)->postJson('/invitations/capped-on/accept')->assertStatus(409);

        $this->assertSame(0, $this->app->make(AcceptsTeamInvitations::class)->calls);

        $this->actingAs($relay)
            ->postJson('/invitations/capped-on/accept', ['confirm_email_mismatch' => true])
            ->assertStatus(422)
            ->assertJsonPath('code', 'member_limit_reached');

        $this->assertSame(1, $this->app->make(AcceptsTeamInvitations::class)->calls);
        $this->assertSame(0, $team->fresh()->users()->count());
        $this->assertNotNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    public function test_accept_does_not_attach_a_confirmed_user_who_already_belongs(): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team, $invitation] = $this->teamWithInvitation('ayse@example.com', 'member-on');
        $relay = $this->makeUser(self::RELAY_EMAIL);
        $team->users()->attach($relay->id, ['role' => 'member']);

        $this->actingAs($relay)
            ->postJson('/invitations/member-on/accept', ['confirm_email_mismatch' => true])
            ->assertOk()
            ->assertJsonPath('message', 'You are already a member of this team.');

        $this->assertSame(1, $team->fresh()->users()->count());
        $this->assertSame('member', $team->fresh()->users()->find($relay->id)?->pivot?->role);
        $this->assertNull(TeamInvitationControllerTestInvitation::query()->find($invitation->id));
    }

    /**
     * The token stays single use: the confirmed accept consumes it, so a second
     * call (from the same person or anybody else) finds no invitation.
     */
    public function test_accept_after_a_confirmed_join_does_not_attach_twice(): void
    {
        $this->enableEmailMismatchConfirmation();
        [$team] = $this->teamWithInvitation('ayse@example.com', 'twice-on');
        $relay = $this->makeUser(self::RELAY_EMAIL);

        $this->actingAs($relay)
            ->postJson('/invitations/twice-on/accept', ['confirm_email_mismatch' => true])
            ->assertOk();
        $this->actingAs($relay)
            ->postJson('/invitations/twice-on/accept', ['confirm_email_mismatch' => true])
            ->assertStatus(404);
        $this->actingAs($this->makeUser('second-relay@privaterelay.appleid.com'))
            ->postJson('/invitations/twice-on/accept', ['confirm_email_mismatch' => true])
            ->assertStatus(404);

        $this->assertSame(1, $team->fresh()->users()->count());
    }

    public function test_accept_asks_for_confirmation_in_the_callers_locale(): void
    {
        $this->enableEmailMismatchConfirmation();
        \call_user_func('app')->setLocale('tr');
        $this->teamWithInvitation('ayse@example.com', 'relay-tr');

        $this->actingAs($this->makeUser(self::RELAY_EMAIL))
            ->postJson('/invitations/relay-tr/accept')
            ->assertStatus(409)
            ->assertJsonPath('message', 'Bu davet farklı bir e-posta adresine gönderilmiş. Bu hesapla katılmak için onaylayın.');
    }

    /**
     * The invited address is shown to a person who is not yet known to own
     * it, so it is masked: the first character and the domain, which is what
     * they need to recognise their own address, and a fixed run of stars so
     * the length of the rest is not given away.
     */
    #[DataProvider('invitedAddresses')]
    public function test_the_confirmation_masks_the_invited_email(string $invited, string $masked): void
    {
        $this->enableEmailMismatchConfirmation();
        $this->teamWithInvitation($invited, 'mask-token');

        $this->actingAs($this->makeUser(self::RELAY_EMAIL))
            ->postJson('/invitations/mask-token/accept')
            ->assertStatus(409)
            ->assertJsonPath('masked_email', $masked);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invitedAddresses(): array
    {
        return [
            'a plain address' => ['ayse@example.com', 'a***@example.com'],
            'a one character local part' => ['a@example.com', 'a***@example.com'],
            'a long local part' => ['ayse.cakir.household@example.com', 'a***@example.com'],
            'a multibyte first character' => ['Çağlar@example.com', 'Ç***@example.com'],
            'a tagged address keeps its domain only' => ['ayse+home@mail.example.co.uk', 'a***@mail.example.co.uk'],
        ];
    }

    private function enableEmailMismatchConfirmation(): void
    {
        config(['magic-starter.invitation_confirm_email_mismatch' => true]);
    }

    /**
     * Replace the routes with the package's own, registered for `$features`.
     *
     * @param  list<string>  $features
     */
    private function bootPackageRoutes(array $features): void
    {
        config(['magic-starter.features' => $features]);

        $this->app['router']->setRoutes(new RouteCollection);

        (new MagicStarterServiceProvider($this->app))->boot();
    }

    /**
     * Turn social login on and create its table with the shipped migration.
     */
    private function enableSocialLogin(): void
    {
        config(['magic-starter.features' => [Features::socialLogin()]]);

        (require __DIR__ . '/../../../database/migrations/create_social_accounts_table.php')->up();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function linkProvider(TeamInvitationControllerTestUser $user, string $provider, array $attributes = []): void
    {
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => $provider,
            'provider_user_id' => $provider . '-' . $user->getKey(),
            ...$attributes,
        ]);
    }

    private function makeUser(?string $email): TeamInvitationControllerTestUser
    {
        return TeamInvitationControllerTestUser::query()->create(['name' => 'Person', 'email' => $email]);
    }

    /**
     * A team with an invitation to `$email`, owned by somebody else.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: TeamInvitationControllerTestTeam, 1: Model}
     */
    private function teamWithInvitation(string $email, string $token, array $attributes = []): array
    {
        $owner = $this->makeUser('owner-' . $token . '@test.dev');
        $team = TeamInvitationControllerTestTeam::query()->create([
            'user_id' => $owner->id,
            'name' => 'A Team',
            'personal_team' => false,
        ]);

        $invitation = $team->invitations()->create([
            'email' => $email,
            'role' => 'admin',
            'token' => $token,
            ...$attributes,
        ]);

        return [$team, $invitation];
    }
}

final class TeamInvitationControllerTestUser extends Model implements AuthenticatableContract
{
    use \AnilcanCakir\MagicStarter\Traits\HasGuestSupport;
    use \AnilcanCakir\MagicStarter\Traits\HasProfilePhoto;
    use \AnilcanCakir\MagicStarter\Traits\HasTeams;
    use AuthenticatableTrait;
    use Authorizable;
    use HasUuids;

    protected $table = 'users';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}

final class TeamInvitationControllerTestTeam extends \AnilcanCakir\MagicStarter\Models\Team
{
    protected $table = 'teams';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(TeamInvitationControllerTestUser::class, 'team_user', 'team_id', 'user_id')
            ->using(\AnilcanCakir\MagicStarter\MagicStarter::membershipModel())
            ->withPivot('role')
            ->withTimestamps();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(\AnilcanCakir\MagicStarter\MagicStarter::teamInvitationModel(), 'team_id');
    }
}

final class TeamInvitationControllerTestInvitation extends \AnilcanCakir\MagicStarter\Models\TeamInvitation
{
    protected $table = 'team_invitations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}

final class TeamInvitationControllerTestMembership extends \AnilcanCakir\MagicStarter\Models\TeamUser
{
    protected $table = 'team_user';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}
