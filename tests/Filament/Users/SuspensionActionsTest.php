<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament\Users;

use AnilcanCakir\MagicStarter\Events\AdminActionPerformed;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\Resources\Users\Pages\EditUser;
use AnilcanCakir\MagicStarter\Filament\Resources\Users\Pages\ListUsers;
use AnilcanCakir\MagicStarter\Filament\Resources\Users\UserResource;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use AnilcanCakir\MagicStarter\Tests\Filament\FilamentTestCase;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * Staff suspend an account and lift its suspension from the user's page and from the list.
 */
class SuspensionActionsTest extends FilamentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('magic-starter.features', [Features::suspensions()]);
        Carbon::setTestNow('2030-01-10 12:00:00');
    }

    public function test_staff_suspend_from_the_users_page_and_the_change_is_audited(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $member = $this->member();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->assertActionHidden('lift_suspension')
            ->callAction('suspend', [
                'reason' => 'abuse',
                'until' => '2030-02-01 00:00:00',
                'note' => 'Second report.',
            ])
            ->assertHasNoActionErrors()
            ->assertActionVisible('lift_suspension');

        $suspension = Suspension::of($member->refresh());
        $this->assertSame('abuse', $suspension?->reason);
        $this->assertSame('2030-02-01T00:00:00Z', $suspension->toArray()['until']);
        $this->assertSame('Second report.', $member->getAttribute('suspension_note'));
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'user.suspended'
                && $event->subject?->is($member) === true
                && $event->context === [
                    'reason' => 'abuse',
                    'until' => '2030-02-01T00:00:00Z',
                    'note' => 'Second report.',
                ],
        );
    }

    public function test_the_form_opens_on_the_running_suspension(): void
    {
        $member = $this->suspended();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->mountAction('suspend')
            ->assertActionDataSet([
                'reason' => 'spam',
                'note' => 'Why staff did it.',
            ]);
    }

    public function test_an_end_in_the_past_is_refused_in_the_form(): void
    {
        $member = $this->member();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->callAction('suspend', ['reason' => 'spam', 'until' => '2030-01-09 00:00:00'])
            ->assertHasActionErrors(['until']);

        $this->assertNull(Suspension::of($member->refresh()));
    }

    /**
     * It is 07:00 in New York: the server's own clock, 12:00, says nothing about the time staff pick.
     */
    public function test_the_end_is_read_in_the_timezone_of_the_staff_user(): void
    {
        $staff = $this->staff();
        $staff->forceFill(['timezone' => 'America/New_York'])->save();
        // A request boots the panel, which sets the timezone; a Livewire test skips it.
        Filament::bootCurrentPanel();
        $member = $this->member();

        Livewire::actingAs($staff)->test(EditUser::class, ['record' => $member->getKey()])
            ->callAction('suspend', ['reason' => 'spam', 'until' => '2030-01-10 06:30:00'])
            ->assertHasActionErrors(['until']);
        $this->assertNull(Suspension::of($member->refresh()));

        Livewire::actingAs($staff)->test(EditUser::class, ['record' => $member->getKey()])
            ->callAction('suspend', ['reason' => 'spam', 'until' => '2030-01-10 08:00:00'])
            ->assertHasNoActionErrors();
        $this->assertSame('2030-01-10T13:00:00Z', Suspension::of($member->refresh())?->toArray()['until']);
    }

    public function test_without_a_list_of_lengths_the_form_keeps_the_date_picker(): void
    {
        $member = $this->member();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->mountAction('suspend')
            ->assertFormFieldExists('until', 'mountedActionSchema0')
            ->assertFormFieldDoesNotExist('length', 'mountedActionSchema0');
    }

    public function test_a_list_of_lengths_shows_a_choice_and_sets_the_end(): void
    {
        config()->set('magic-starter.suspensions.lengths', [7, 30, null]);
        Event::fake([AdminActionPerformed::class]);
        $member = $this->member();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->mountAction('suspend')
            ->assertFormFieldExists('length', 'mountedActionSchema0')
            ->assertFormFieldDoesNotExist('until', 'mountedActionSchema0')
            ->setActionData(['reason' => 'spam', 'length' => '30'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('2030-02-09T12:00:00Z', Suspension::of($member->refresh())?->toArray()['until']);
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->context['until'] === '2030-02-09T12:00:00Z',
        );
    }

    public function test_the_choice_without_an_end_suspends_for_good(): void
    {
        config()->set('magic-starter.suspensions.lengths', [7, null]);
        $member = $this->member();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->callAction('suspend', ['reason' => 'spam', 'length' => 'forever'])
            ->assertHasNoActionErrors();

        $suspension = Suspension::of($member->refresh());
        $this->assertNotNull($suspension);
        $this->assertNull($suspension->until);
    }

    public function test_a_length_outside_the_list_is_refused(): void
    {
        config()->set('magic-starter.suspensions.lengths', [7, 30]);
        $member = $this->member();
        $page = Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()]);

        foreach (['8', 'forever', 'keep'] as $length) {
            $page->callAction('suspend', ['reason' => 'spam', 'length' => $length])
                ->assertHasActionErrors(['length']);
            $page->unmountAction();
        }

        $this->assertNull(Suspension::of($member->refresh()));
    }

    public function test_a_running_suspension_with_another_end_is_saved_without_losing_it(): void
    {
        config()->set('magic-starter.suspensions.lengths', [7, 30]);
        $member = $this->suspended();
        $member->forceFill(['suspended_until' => '2030-03-15 08:30:00'])->save();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->mountAction('suspend')
            ->assertActionDataSet(['length' => 'keep', 'reason' => 'spam'])
            ->setActionData(['note' => 'Read again.'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('2030-03-15T08:30:00Z', Suspension::of($member->refresh())?->toArray()['until']);
        $this->assertSame('Read again.', $member->getAttribute('suspension_note'));
    }

    public function test_a_running_suspension_without_an_end_stays_without_one(): void
    {
        config()->set('magic-starter.suspensions.lengths', [7, 30]);
        $member = $this->suspended();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->mountAction('suspend')
            ->assertActionDataSet(['length' => 'keep'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertNull(Suspension::of($member->refresh())?->until);
    }

    public function test_staff_lift_from_the_users_page(): void
    {
        Event::fake([AdminActionPerformed::class]);
        $member = $this->suspended();

        Livewire::actingAs($this->staff())->test(EditUser::class, ['record' => $member->getKey()])
            ->callAction('lift_suspension');

        $this->assertNull($member->refresh()->getAttribute('suspended_at'));
        Event::assertDispatched(
            AdminActionPerformed::class,
            static fn (AdminActionPerformed $event): bool => $event->action === 'user.suspension_lifted'
                && $event->subject?->is($member) === true,
        );
    }

    public function test_staff_suspend_and_lift_from_the_list(): void
    {
        $member = $this->member();
        $list = Livewire::actingAs($this->staff())->test(ListUsers::class);

        $list->assertTableActionHidden('lift_suspension', $member)
            ->callTableAction('suspend', $member, ['reason' => 'spam'])
            ->assertHasNoTableActionErrors();
        $this->assertNotNull(Suspension::of($member->refresh()));

        $list->callTableAction('lift_suspension', $member);
        $this->assertNull(Suspension::of($member->refresh()));
    }

    public function test_nobody_suspends_themselves(): void
    {
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(EditUser::class, ['record' => $staff->getKey()])
            ->assertActionHidden('suspend');
        Livewire::actingAs($staff)->test(ListUsers::class)
            ->assertTableActionHidden('suspend', $staff);
    }

    public function test_someone_without_panel_access_reaches_neither_action(): void
    {
        $this->staff();
        $member = $this->member();

        $this->actingAs($this->member('outsider@example.com'))
            ->get(UserResource::getUrl('edit', ['record' => $member]))
            ->assertForbidden();
        $this->get(UserResource::getUrl('index'))->assertForbidden();
    }

    public function test_the_list_badges_and_filters_suspended_accounts(): void
    {
        $suspended = $this->suspended();
        $member = $this->member();
        $ended = $this->member('ended@example.com');
        $ended->forceFill(['suspended_at' => '2030-01-01', 'suspended_until' => '2030-01-02'])->save();
        $page = Livewire::actingAs($this->staff())->test(ListUsers::class);

        $page->assertTableColumnStateSet('suspension', 'Spam', $suspended)
            ->assertTableColumnStateSet('suspension', null, $member)
            ->assertTableColumnStateSet('suspension', null, $ended);

        $page->filterTable('suspended', true)
            ->assertCanSeeTableRecords([$suspended])
            ->assertCanNotSeeTableRecords([$member, $ended]);

        $page->filterTable('suspended', false)
            ->assertCanSeeTableRecords([$member, $ended])
            ->assertCanNotSeeTableRecords([$suspended]);
    }

    public function test_the_panel_shows_none_of_it_with_the_feature_off(): void
    {
        config()->set('magic-starter.features', []);
        $member = $this->member();
        $staff = $this->staff();

        Livewire::actingAs($staff)->test(EditUser::class, ['record' => $member->getKey()])
            ->assertActionHidden('suspend')
            ->assertActionHidden('lift_suspension');

        $page = Livewire::actingAs($staff)->test(ListUsers::class)
            ->assertTableColumnDoesNotExist('suspension')
            ->assertTableActionHidden('suspend', $member);

        $this->assertArrayNotHasKey('suspended', $page->instance()->getTable()->getFilters());
    }

    private function staff(): ConcreteAdminUser
    {
        config()->set('magic-starter.admin.emails', ['staff@example.com']);

        return ConcreteAdminUser::query()->firstOrCreate(['email' => 'staff@example.com'], [
            'name' => 'Staff',
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }

    private function member(string $email = 'member@example.com'): ConcreteAdminUser
    {
        return ConcreteAdminUser::query()->create([
            'name' => 'Member',
            'email' => $email,
            'password' => 'secret',
            'email_verified_at' => Carbon::now(),
        ]);
    }

    private function suspended(): ConcreteAdminUser
    {
        $member = $this->member('suspended@example.com');
        $member->forceFill([
            'suspended_at' => Carbon::now(),
            'suspension_reason' => 'spam',
            'suspension_note' => 'Why staff did it.',
        ])->save();

        return $member;
    }
}
