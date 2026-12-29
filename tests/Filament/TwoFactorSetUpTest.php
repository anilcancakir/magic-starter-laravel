<?php

namespace AnilcanCakir\MagicStarter\Tests\Filament;

use AnilcanCakir\MagicStarter\Actions\EnableTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\EnablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Filament\Auth\TwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Tests\Fixtures\ConcreteAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Auth\Pages\EditProfile;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/**
 * A staff member turns the second factor on, renews it and turns it off from
 * the panel, on the same columns and through the same contracts as the API, so
 * one factor serves both.
 */
class TwoFactorSetUpTest extends FilamentTestCase
{
    protected const ADMIN_EMAIL = 'ops@example.com';

    protected const PASSWORD = 'correct-horse';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('magic-starter.admin.emails', [self::ADMIN_EMAIL]);
    }

    /**
     * The feature is set before boot so the API's challenge route exists.
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('magic-starter.features', [Features::twoFactorAuthentication()]);
        $app['config']->set('auth.providers.users.model', ConcreteAdminUser::class);
    }

    public function test_the_profile_page_offers_only_the_set_up_while_the_factor_is_off(): void
    {
        $this->actingAs($this->adminUser());

        Livewire::test(EditProfile::class)
            ->assertActionVisible($this->action('setUpTwoFactor'))
            ->assertActionDoesNotExist($this->action('viewTwoFactorRecoveryCodes'))
            ->assertActionDoesNotExist($this->action('regenerateTwoFactorRecoveryCodes'))
            ->assertActionDoesNotExist($this->action('turnOffTwoFactor'));
    }

    public function test_setting_up_with_a_wrong_password_writes_no_secret(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'), ['password' => 'not-the-password'])
            ->assertHasActionErrors(['password']);

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_setting_up_shows_the_key_and_leaves_the_factor_off_until_confirmed(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user);

        $page = $this->startSetUp();

        $secret = (string) $user->fresh()->twoFactorSecret();

        $this->assertNotSame('', $secret);
        $page->assertMountedActionModalSee($secret);
        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_wrong_code_does_not_turn_the_factor_on(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user);

        $this->startSetUp()
            ->setActionData(['code' => $this->wrongCode($user->fresh())])
            ->callMountedAction()
            ->assertHasActionErrors(['code']);

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_the_code_turns_the_factor_on_and_shows_the_recovery_codes(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user);

        $page = $this->startSetUp()
            ->setActionData(['code' => $this->currentCode($user->fresh())])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());

        $page->assertMountedActionModalSee($user->fresh()->recoveryCodes());

        $page->callMountedAction()->assertActionNotMounted();
    }

    public function test_a_factor_set_up_in_the_panel_is_asked_at_both_sign_ins(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user);

        $this->startSetUp()
            ->setActionData(['code' => $this->currentCode($user->fresh())])
            ->callMountedAction();

        auth()->logout();
        [$first, $second] = $user->fresh()->recoveryCodes();

        // 1. The API answers the password with a challenge, not a token.
        $challenge = $this->postJson('/auth/login', [
            'email' => self::ADMIN_EMAIL,
            'password' => self::PASSWORD,
        ])->assertOk()->assertJson(['two_factor' => true]);

        $this->postJson('/auth/two-factor-challenge', [
            'two_factor_token' => $challenge->json('two_factor_token'),
            'recovery_code' => $first,
        ])->assertOk();

        // 2. The panel does the same on the same codes.
        auth()->logout();

        Livewire::test(Login::class)
            ->set('data.email', self::ADMIN_EMAIL)
            ->set('data.password', self::PASSWORD)
            ->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value): bool => filled($value))
            ->set('data.multiFactor.two_factor.useRecoveryCode', true)
            ->set('data.multiFactor.two_factor.recoveryCode', $second)
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_recovery_codes_are_shown_after_the_password(): void
    {
        $user = $this->adminUser(twoFactor: true);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('viewTwoFactorRecoveryCodes'), ['password' => 'not-the-password'])
            ->assertHasActionErrors(['password'])
            ->assertMountedActionModalDontSee('first-recovery');

        Livewire::test(EditProfile::class)
            ->callAction($this->action('viewTwoFactorRecoveryCodes'), ['password' => self::PASSWORD])
            ->assertMountedActionModalSee(['first-recovery', 'second-recovery']);
    }

    public function test_renewing_the_recovery_codes_needs_the_password(): void
    {
        $user = $this->adminUser(twoFactor: true);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('regenerateTwoFactorRecoveryCodes'))
            ->assertHasActionErrors(['password']);

        $this->assertContains('first-recovery', $user->fresh()->recoveryCodes());

        $page = Livewire::test(EditProfile::class)
            ->callAction($this->action('regenerateTwoFactorRecoveryCodes'), ['password' => self::PASSWORD])
            ->assertHasNoActionErrors();

        $codes = $user->fresh()->recoveryCodes();

        $this->assertNotContains('first-recovery', $codes);
        $page->assertMountedActionModalSee($codes[0]);
    }

    public function test_turning_off_needs_the_password(): void
    {
        $user = $this->adminUser(twoFactor: true);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('turnOffTwoFactor'))
            ->assertHasActionErrors(['password']);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('turnOffTwoFactor'), ['password' => 'not-the-password'])
            ->assertHasActionErrors(['password']);

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());

        Livewire::test(EditProfile::class)
            ->callAction($this->action('turnOffTwoFactor'), ['password' => self::PASSWORD])
            ->assertHasNoActionErrors();

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_replacing_a_confirmed_factor_needs_the_password(): void
    {
        $user = $this->adminUser(twoFactor: true);
        $this->actingAs($user);
        $secret = $user->twoFactorSecret();

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'))
            ->assertHasActionErrors(['password']);

        $this->assertSame($secret, $user->fresh()->twoFactorSecret());
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_account_without_a_password_proves_with_its_current_code(): void
    {
        $user = $this->adminUser(twoFactor: true, attributes: ['password' => null]);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'), ['code' => $this->wrongCode($user)])
            ->assertHasActionErrors(['code']);

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());

        $secret = $user->twoFactorSecret();

        $page = Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'), ['code' => $this->currentCode($user)])
            ->assertHasNoActionErrors();

        $this->assertNotSame($secret, $user->fresh()->twoFactorSecret());

        // The replacement still finishes, although the old code no longer proves anything.
        $page->setActionData(['code' => $this->currentCode($user->fresh())])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_account_with_nothing_to_prove_with_is_sent_to_the_app(): void
    {
        $user = $this->adminUser(attributes: ['password' => null]);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->mountAction($this->action('setUpTwoFactor'))
            ->assertActionNotMounted()
            ->assertNotified(__('magic-starter::admin.two_factor.no_proof'));

        $this->assertNull($user->fresh()->two_factor_secret);
    }

    public function test_the_confirm_step_shows_nothing_to_a_call_that_skipped_the_password(): void
    {
        // A secret still waiting for its code, which the confirm step would show.
        $user = $this->adminUser(twoFactor: true, attributes: ['two_factor_confirmed_at' => null]);
        $this->actingAs($user);
        $secret = (string) $user->twoFactorSecret();

        Livewire::test(EditProfile::class)
            ->mountAction($this->action('setUpTwoFactor'))
            ->call('mountAction', 'confirmTwoFactor')
            ->assertSet('mountedActions.1.name', 'confirmTwoFactor')
            ->assertMountedActionModalDontSee($secret)
            ->callMountedAction();

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        Livewire::test(EditProfile::class)
            ->mountAction($this->action('viewTwoFactorRecoveryCodes'))
            ->call('mountAction', 'showTwoFactorRecoveryCodes')
            ->assertSet('mountedActions.1.name', 'showTwoFactorRecoveryCodes')
            ->assertMountedActionModalDontSee('first-recovery');
    }

    public function test_repeated_wrong_passwords_are_throttled(): void
    {
        $this->actingAs($this->adminUser(twoFactor: true));

        foreach (range(1, 5) as $attempt) {
            Livewire::test(EditProfile::class)
                ->callAction($this->action('turnOffTwoFactor'), ['password' => 'guess-' . $attempt])
                ->assertHasActionErrors(['password']);
        }

        // Even the right password waits once the attempts are used up.
        Livewire::test(EditProfile::class)
            ->callAction($this->action('turnOffTwoFactor'), ['password' => self::PASSWORD])
            ->assertHasActionErrors(['password']);
    }

    public function test_the_required_set_up_page_turns_the_factor_on(): void
    {
        Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()], isRequired: true);

        $user = $this->adminUser();
        $this->actingAs($user);

        $page = Livewire::test(SetUpRequiredMultiFactorAuthentication::class)
            ->assertNoRedirect();

        $this->assertFalse($page->instance()->isEnabled());

        $page->callAction($this->action('setUpTwoFactor'), ['password' => self::PASSWORD])
            ->setActionData(['code' => $this->currentCode($user->fresh())])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->callMountedAction()
            ->assertActionNotMounted();

        // What the page's Continue button waits for.
        $this->assertTrue($page->instance()->isEnabled());
        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_replacing_on_a_required_panel_continues_on_the_set_up_page(): void
    {
        // Filament's middleware stops every later request of a guarded page once the factor is off,
        // so the confirm step could not arrive from the profile page.
        Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()], isRequired: true);
        Route::get('set-up', static fn (): string => '')->name(
            Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationRouteName(),
        );
        Route::getRoutes()->refreshNameLookups();

        $user = $this->adminUser(twoFactor: true);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'))
            ->assertHasActionErrors(['password'])
            ->assertNoRedirect();

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'), ['password' => self::PASSWORD])
            ->assertRedirect(url('set-up'));

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_account_without_a_password_cannot_replace_on_a_required_panel(): void
    {
        Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()], isRequired: true);

        $user = $this->adminUser(twoFactor: true, attributes: ['password' => null]);
        $this->actingAs($user);

        // Once the old factor is off it has nothing left to prove with on the set-up page.
        Livewire::test(EditProfile::class)
            ->mountAction($this->action('setUpTwoFactor'))
            ->assertActionNotMounted()
            ->assertNotified(__('magic-starter::admin.two_factor.no_proof'));

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_an_account_without_a_password_cannot_turn_off_on_a_required_panel(): void
    {
        Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()], isRequired: true);

        $user = $this->adminUser(twoFactor: true, attributes: ['password' => null]);
        $this->actingAs($user);

        // The set-up page it would land on has nothing it could prove with.
        Livewire::test(EditProfile::class)
            ->mountAction($this->action('turnOffTwoFactor'))
            ->assertActionNotMounted()
            ->assertNotified(__('magic-starter::admin.two_factor.no_proof'));

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_submit_that_passed_the_mount_earlier_is_checked_again(): void
    {
        $user = $this->adminUser(twoFactor: true, attributes: ['password' => null]);
        $this->actingAs($user);
        $secret = $user->twoFactorSecret();

        // Mounted while the account could prove, submitted once the panel requires the factor.
        foreach (['turnOffTwoFactor', 'setUpTwoFactor'] as $action) {
            Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()]);
            $page = Livewire::test(EditProfile::class)->mountAction($this->action($action));

            Filament::getPanel('admin')->multiFactorAuthentication([TwoFactorAuthentication::make()], isRequired: true);
            $page->setActionData(['code' => $this->currentCode($user)])->callMountedAction();
        }

        $this->assertTrue($user->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame($secret, $user->fresh()->twoFactorSecret());
    }

    public function test_a_guest_without_a_password_has_nothing_to_prove(): void
    {
        $user = $this->adminUser(twoFactor: true, attributes: ['password' => null, 'is_guest' => true]);
        $this->actingAs($user);

        Livewire::test(EditProfile::class)
            ->callAction($this->action('turnOffTwoFactor'))
            ->assertHasNoActionErrors();

        $this->assertFalse($user->fresh()->hasEnabledTwoFactorAuthentication());

        Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'))
            ->assertHasNoActionErrors();

        $this->assertNotNull($user->fresh()->two_factor_secret);
    }

    public function test_with_the_feature_off_the_profile_only_says_where_the_factor_lives(): void
    {
        config()->set('magic-starter.features', []);
        $this->actingAs($this->adminUser());

        Livewire::test(EditProfile::class)
            ->assertSee(__('magic-starter::admin.two_factor.managed_in_app'))
            ->assertActionDoesNotExist($this->action('setUpTwoFactor'));
    }

    public function test_setting_up_goes_through_the_applications_contract(): void
    {
        $enables = new class(app(TwoFactorAuthenticationProvider::class)) extends EnableTwoFactorAuthentication
        {
            public int $calls = 0;

            public function enable(mixed $user): array
            {
                $this->calls++;

                return parent::enable($user);
            }
        };

        $this->app->instance(EnablesTwoFactorAuthentication::class, $enables);
        $this->actingAs($this->adminUser());

        $this->startSetUp();

        $this->assertSame(1, $enables->calls);
    }

    /**
     * @return \Livewire\Features\SupportTesting\Testable
     */
    private function startSetUp()
    {
        return Livewire::test(EditProfile::class)
            ->callAction($this->action('setUpTwoFactor'), ['password' => self::PASSWORD])
            ->assertHasNoActionErrors();
    }

    private function action(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('two_factor.two_factor_actions', schema: 'content');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function adminUser(bool $twoFactor = false, array $attributes = []): ConcreteAdminUser
    {
        $engine = app(TwoFactorAuthenticationProvider::class)->engine;

        $user = new ConcreteAdminUser;
        $user->forceFill([
            'name' => 'Ops',
            'email' => self::ADMIN_EMAIL,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            ...($twoFactor ? [
                'two_factor_secret' => encrypt($engine->generateSecretKey()),
                'two_factor_recovery_codes' => encrypt(json_encode(['first-recovery', 'second-recovery'])),
                'two_factor_confirmed_at' => now(),
            ] : []),
            ...$attributes,
        ])->save();

        return $user;
    }

    private function currentCode(ConcreteAdminUser $user): string
    {
        return app(TwoFactorAuthenticationProvider::class)->engine->getCurrentOtp((string) $user->twoFactorSecret());
    }

    /**
     * A well-formed code the verifier's one-step window can never accept.
     */
    private function wrongCode(ConcreteAdminUser $user): string
    {
        $engine = app(TwoFactorAuthenticationProvider::class)->engine;
        $secret = (string) $user->twoFactorSecret();

        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while ($engine->verifyKey($secret, $code, 1));

        return $code;
    }
}
