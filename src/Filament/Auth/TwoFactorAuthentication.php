<?php

namespace AnilcanCakir\MagicStarter\Filament\Auth;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\DisablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\EnablesTwoFactorAuthentication;
use AnilcanCakir\MagicStarter\Contracts\GeneratesNewRecoveryCodes;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Support\TwoFactorAuthenticationProvider;
use AnilcanCakir\MagicStarter\Support\UserPassword;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Facades\Filament;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The panel's second factor: the TOTP secret and recovery codes the starter's
 * API uses, asked at the panel login and managed from Filament's profile page
 * and its required set-up page.
 *
 * It reads the same columns and applies the same rule as the API challenge
 * (`AuthenticatesUsers`): the two-factor feature is on and the user confirmed a
 * code. Every write goes through the two-factor contracts, so an application's
 * override holds and a factor set up here is asked at the API sign-in too.
 *
 * Setting up, replacing, turning off and reading or renewing the recovery codes
 * ask for the proof `ConfirmsIdentity` asks of the API. A panel cannot run its
 * social or mailed step-up, so an account with neither a password nor a
 * confirmed factor sets one up in the app.
 *
 * A step that follows a proof takes its data from an encrypted argument bound to
 * the user: Livewire lets a caller mount a nested action without submitting its
 * parent.
 */
class TwoFactorAuthentication implements MultiFactorAuthenticationProvider
{
    public const ID = 'two_factor';

    /**
     * Password or code guesses a user gets per minute on the management actions.
     */
    protected const MAX_ATTEMPTS = 5;

    public static function make(): static
    {
        return app(static::class);
    }

    public function __construct(
        protected TwoFactorAuthenticationProvider $totp,
    ) {}

    public function getId(): string
    {
        return static::ID;
    }

    public function isEnabled(Authenticatable $user): bool
    {
        return Features::hasTwoFactorAuthenticationFeatures()
            && method_exists($user, 'hasEnabledTwoFactorAuthentication')
            && $user->hasEnabledTwoFactorAuthentication();
    }

    public function getLoginFormLabel(): string
    {
        return __('filament-panels::auth/multi-factor/app/provider.login_form.label');
    }

    public function getManagementSchemaComponents(): array
    {
        $user = $this->user();

        // A user model without the trait, or the feature off, leaves nothing here to manage.
        if (! Features::hasTwoFactorAuthenticationFeatures()
            || ! method_exists($user, 'hasEnabledTwoFactorAuthentication')) {
            return [
                Text::make($this->text('managed_in_app')),
            ];
        }

        return [
            Actions::make($this->getActions())
                ->key('two_factor_actions')
                ->label($this->text('label'))
                ->belowContent($this->text('below_content'))
                ->afterLabel(fn (): Text => $this->isEnabled($user)
                    ? Text::make($this->text('enabled'))->badge()->color('success')
                    : Text::make($this->text('disabled'))->badge()),
        ];
    }

    /**
     * @return array<int, Action>
     */
    public function getActions(): array
    {
        $enabled = fn (): bool => $this->isEnabled($this->user());

        return [
            $this->setUpAction(),
            $this->viewRecoveryCodesAction()->visible($enabled),
            $this->regenerateRecoveryCodesAction()->visible($enabled),
            $this->turnOffAction()->visible($enabled),
        ];
    }

    public function getChallengeFormComponents(Authenticatable $user): array
    {
        return [
            OneTimeCodeInput::make('code')
                ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.code.label'))
                ->belowContent(fn (Get $get): Action => Action::make('useRecoveryCode')
                    ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.code.actions.use_recovery_code.label'))
                    ->link()
                    ->action(fn (Set $set) => $set('useRecoveryCode', true))
                    ->visible(fn (): bool => ! $get('useRecoveryCode')))
                ->validationAttribute(__('filament-panels::auth/multi-factor/app/provider.login_form.code.validation_attribute'))
                ->required(fn (Get $get): bool => (! $get('useRecoveryCode')) || blank($get('recoveryCode')))
                ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                    if (is_string($value) && $this->verifyCode($user, $value)) {
                        return;
                    }

                    $fail(__('filament-panels::auth/multi-factor/app/provider.login_form.code.messages.invalid'));
                }),
            TextInput::make('recoveryCode')
                ->label(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.label'))
                ->validationAttribute(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.validation_attribute'))
                ->password()
                ->autocomplete('one-time-code')
                ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                    if (blank($value)) {
                        return;
                    }

                    if (is_string($value) && $this->redeemRecoveryCode($user, $value)) {
                        return;
                    }

                    $fail(__('filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.invalid'));
                })
                ->visible(fn (Get $get): bool => (bool) $get('useRecoveryCode'))
                ->live(onBlur: true),
        ];
    }

    /**
     * The API challenge's check: one step of drift, and a code spent on either
     * surface is spent on both.
     *
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     */
    protected function verifyCode(mixed $user, #[SensitiveParameter] string $code): bool
    {
        return $this->totp->verifyOnce($user->twoFactorSecret() ?? '', $code);
    }

    /**
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     */
    protected function redeemRecoveryCode(mixed $user, #[SensitiveParameter] string $code): bool
    {
        return $user->redeemRecoveryCode($code);
    }

    /**
     * Writes a new, unconfirmed secret, which also switches off a confirmed one, as the API's enable step does.
     */
    protected function setUpAction(): Action
    {
        return Action::make('setUpTwoFactor')
            ->label(fn (): string => $this->text($this->isEnabled($this->user()) ? 'set_up_again' : 'set_up'))
            ->link()
            ->icon(Heroicon::OutlinedLockClosed)
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('set_up_heading'))
            ->modalDescription(fn (): string => $this->text(match (true) {
                ! $this->isEnabled($this->user()) => 'set_up_description',
                $this->isRequired() => 'replace_required_description',
                default => 'replace_description',
            }))
            ->schema(fn (): array => $this->getProofComponents($this->user()))
            ->mountUsing(fn (Action $action, ?Schema $schema) => $this->mountProof($action, $schema))
            ->modalSubmitActionLabel($this->text('continue'))
            ->action(function (HasActions $livewire): void {
                $user = $this->user();

                // Checked again here: a crafted call can reach the submit without the mount.
                if (! $this->canProve($user)) {
                    return;
                }

                // A required panel's middleware guards this page's requests too, so the confirm step could
                // not arrive once the old factor is off: start over on the page that middleware leaves open.
                if ($this->isEnabled($user) && $this->isRequired()) {
                    app(DisablesTwoFactorAuthentication::class)->disable($user);
                    redirect(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());

                    return;
                }

                app(EnablesTwoFactorAuthentication::class)->enable($user);
                $user->refresh();

                $livewire->mountAction('confirmTwoFactor', [
                    'setup' => encrypt([
                        'userKey' => Filament::getUserScopedAuthIdentifier(),
                        'secret' => $user->twoFactorSecret(),
                    ]),
                ]);
            })
            // A failed attempt stays counted when the rate limiter uses the database cache store.
            ->databaseTransaction(false)
            ->registerModalActions([
                $this->confirmAction(),
            ]);
    }

    protected function confirmAction(): Action
    {
        return Action::make('confirmTwoFactor')
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('confirm_heading'))
            ->closeModalByClickingAway(false)
            ->schema(fn (array $arguments): array => $this->getConfirmComponents($arguments))
            ->modalSubmitActionLabel($this->text('confirm'))
            ->action(function (array $arguments, array $data, ?Schema $schema, HasActions $livewire): void {
                $user = $this->user();

                // No schema means the step was submitted without the payload that draws its form.
                if ($schema === null || $this->pendingSecret($user, $arguments) === null) {
                    return;
                }

                try {
                    app(ConfirmsTwoFactorAuthentication::class)->confirm($user, (string) $data['code']);
                } catch (ValidationException $exception) {
                    // The contract names its own field; the message belongs under this form's.
                    throw ValidationException::withMessages([
                        $schema->getStatePath() . '.code' => Arr::flatten($exception->errors()),
                    ]);
                }

                Notification::make()->title($this->text('turned_on'))->success()->send();
                $this->mountRecoveryCodes($livewire);
            })
            ->databaseTransaction(false)
            ->registerModalActions([
                $this->recoveryCodesAction(),
            ]);
    }

    protected function viewRecoveryCodesAction(): Action
    {
        return Action::make('viewTwoFactorRecoveryCodes')
            ->label($this->text('view_codes'))
            ->link()
            ->icon(Heroicon::OutlinedKey)
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('view_codes'))
            ->modalDescription($this->text('view_codes_description'))
            ->schema(fn (): array => $this->getProofComponents($this->user()))
            ->modalSubmitActionLabel($this->text('continue'))
            ->action(fn (HasActions $livewire) => $this->mountRecoveryCodes($livewire))
            ->databaseTransaction(false)
            ->registerModalActions([
                $this->recoveryCodesAction(),
            ]);
    }

    protected function regenerateRecoveryCodesAction(): Action
    {
        return Action::make('regenerateTwoFactorRecoveryCodes')
            ->label($this->text('renew_codes'))
            ->link()
            ->icon(Heroicon::OutlinedArrowPath)
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('renew_codes'))
            ->modalDescription($this->text('renew_codes_description'))
            ->schema(fn (): array => $this->getProofComponents($this->user()))
            ->modalSubmitActionLabel($this->text('renew_codes'))
            ->action(function (HasActions $livewire): void {
                app(GeneratesNewRecoveryCodes::class)->generate($this->user());
                $this->user()->refresh();

                Notification::make()->title($this->text('codes_renewed'))->success()->send();
                $this->mountRecoveryCodes($livewire);
            })
            ->databaseTransaction(false)
            ->registerModalActions([
                $this->recoveryCodesAction(),
            ]);
    }

    protected function turnOffAction(): Action
    {
        return Action::make('turnOffTwoFactor')
            ->label($this->text('turn_off'))
            ->link()
            ->color('danger')
            ->icon(Heroicon::OutlinedLockOpen)
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('turn_off_heading'))
            ->modalDescription($this->text('turn_off_description'))
            ->schema(fn (): array => $this->getProofComponents($this->user()))
            // A required panel leaves an account that cannot prove again stuck on its set-up page.
            ->mountUsing(fn (Action $action, ?Schema $schema) => $this->mountProof($action, $schema))
            ->modalSubmitActionLabel($this->text('turn_off'))
            ->action(function (): void {
                if (! $this->canProve($this->user())) {
                    return;
                }

                app(DisablesTwoFactorAuthentication::class)->disable($this->user());
                $this->user()->refresh();

                Notification::make()->title($this->text('turned_off'))->success()->send();
            })
            ->databaseTransaction(false);
    }

    /**
     * The codes, once, after a step that was entitled to them.
     */
    protected function recoveryCodesAction(): Action
    {
        return Action::make('showTwoFactorRecoveryCodes')
            ->modalWidth(Width::Large)
            ->modalHeading($this->text('codes_heading'))
            ->modalDescription($this->text('codes_description'))
            ->closeModalByClickingAway(false)
            ->schema(fn (array $arguments): array => array_map(
                static fn (string $code): Text => Text::make($code)->fontFamily(FontFamily::Mono)->color('neutral'),
                $this->issuedPayload($this->user(), $arguments, 'codes')['codes'] ?? [],
            ))
            ->modalSubmitActionLabel($this->text('done'))
            ->modalCancelAction(false)
            ->cancelParentActions();
    }

    protected function mountRecoveryCodes(HasActions $livewire): void
    {
        $livewire->mountAction('showTwoFactorRecoveryCodes', [
            'codes' => encrypt([
                'userKey' => Filament::getUserScopedAuthIdentifier(),
                'codes' => $this->user()->recoveryCodes(),
            ]),
        ]);
    }

    /**
     * The proof `ConfirmsIdentity` asks of the API: the password, nothing from a guest without one, and the
     * current code from any other account without one. An unconfirmed secret proves nothing.
     *
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     * @return array<int, TextInput|OneTimeCodeInput>
     */
    protected function getProofComponents(mixed $user): array
    {
        if (UserPassword::isSet($user)) {
            return [
                TextInput::make('password')
                    ->label($this->text('password'))
                    ->password()
                    ->revealable(Filament::arePasswordsRevealable())
                    ->required()
                    ->rule('bail')
                    ->rule($this->throttle('password'))
                    ->currentPassword(guard: Filament::getAuthGuard())
                    ->dehydrated(false),
            ];
        }

        if ((bool) ($user->is_guest ?? false)) {
            return [];
        }

        return [
            OneTimeCodeInput::make('code')
                ->label($this->text('current_code'))
                ->required()
                ->rule('bail')
                ->rule($this->throttle('code'))
                ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail) use ($user): void {
                    $secret = $this->isEnabled($user) ? $user->twoFactorSecret() : null;

                    if ($secret !== null && is_string($value) && $this->totp->verify($secret, $value)) {
                        return;
                    }

                    $fail(__('magic-starter::auth.two_factor.invalid_code'));
                })
                ->dehydrated(false),
        ];
    }

    /**
     * Open a proof form, or say where to go when the account could not finish what the action starts.
     *
     * @param  Schema|null  $schema  Null for a guest without a password, which has no proof to enter.
     */
    protected function mountProof(Action $action, ?Schema $schema): void
    {
        if (! $this->canProve($this->user())) {
            Notification::make()->title($this->text('no_proof'))->warning()->send();
            $action->cancel();
        }

        $schema?->fill();
    }

    /**
     * Whether the account can give the proof for every step the set-up will ask of it.
     *
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     */
    protected function canProve(mixed $user): bool
    {
        // A required panel turns the old factor off before the new set-up, so its code proves only once.
        return UserPassword::isSet($user)
            || (bool) ($user->is_guest ?? false)
            || ($this->isEnabled($user) && ! $this->isRequired());
    }

    protected function isRequired(): bool
    {
        return Filament::getCurrentOrDefaultPanel()->isMultiFactorAuthenticationRequired();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    protected function getConfirmComponents(array $arguments): array
    {
        $user = $this->user();
        $secret = $this->pendingSecret($user, $arguments);

        if ($secret === null) {
            return [];
        }

        return [
            Text::make($this->text('scan'))->color('neutral'),
            Image::make(
                url: 'data:image/svg+xml;base64,' . base64_encode($user->twoFactorQrCodeSvg()),
                alt: $this->text('qr_alt'),
            )
                ->imageHeight('12rem')
                ->alignCenter(),
            Text::make($this->text('key'))->color('neutral'),
            Text::make($secret)->fontFamily(FontFamily::Mono)->color('neutral')->copyable(),
            OneTimeCodeInput::make('code')
                ->label($this->text('code'))
                ->required()
                ->rule('bail')
                ->rule($this->throttle('code')),
        ];
    }

    /**
     * The secret the set-up step wrote, while it still waits for its code.
     *
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     * @param  array<string, mixed>  $arguments
     */
    protected function pendingSecret(mixed $user, array $arguments): ?string
    {
        if ($this->isEnabled($user)) {
            return null;
        }

        $secret = $this->issuedPayload($user, $arguments, 'setup')['secret'] ?? null;

        return $secret !== null && $secret === $user->twoFactorSecret() ? $secret : null;
    }

    /**
     * What an earlier step encrypted for this user, empty when the call brings none.
     *
     * @param  mixed  $user  a user model carrying TwoFactorAuthenticatable
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function issuedPayload(mixed $user, array $arguments, string $name): array
    {
        if (! is_string($arguments[$name] ?? null)) {
            return [];
        }

        $payload = decrypt($arguments[$name]);

        return $payload['userKey'] === Filament::getUserScopedAuthIdentifier($user) ? $payload : [];
    }

    /**
     * A field rule that counts guesses per user, ahead of the rule that checks them.
     */
    protected function throttle(string $field): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            $key = "magic-starter:panel-two-factor:{$field}:" . Filament::getUserScopedAuthIdentifier();

            if (RateLimiter::tooManyAttempts($key, static::MAX_ATTEMPTS)) {
                $fail($this->text('rate_limited', [
                    'seconds' => RateLimiter::availableIn($key),
                ]));

                return;
            }

            RateLimiter::hit($key);
        };
    }

    /**
     * @return mixed the panel's signed-in user model
     */
    protected function user(): mixed
    {
        return Filament::auth()->user();
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    protected function text(string $key, array $replace = []): string
    {
        return (string) __('magic-starter::admin.two_factor.' . $key, $replace);
    }
}
