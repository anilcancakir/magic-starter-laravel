<?php

namespace AnilcanCakir\MagicStarter;

use AnilcanCakir\MagicStarter\Console\BillingDoctorCommand;
use AnilcanCakir\MagicStarter\Console\BillingManifestCommand;
use AnilcanCakir\MagicStarter\Console\ExpireBillingGrantsCommand;
use AnilcanCakir\MagicStarter\Console\FilamentEjectCommand;
use AnilcanCakir\MagicStarter\Console\FilamentInstallCommand;
use AnilcanCakir\MagicStarter\Console\InstallCommand;
use AnilcanCakir\MagicStarter\Console\MailDoctorCommand;
use AnilcanCakir\MagicStarter\Console\PruneAiRunsCommand;
use AnilcanCakir\MagicStarter\Console\PruneAuditsCommand;
use AnilcanCakir\MagicStarter\Console\PruneBillingRecordsCommand;
use AnilcanCakir\MagicStarter\Console\PruneMailSendsCommand;
use AnilcanCakir\MagicStarter\Console\PrunePendingSignUpsCommand;
use AnilcanCakir\MagicStarter\Console\PruneSocialLinkConfirmationsCommand;
use AnilcanCakir\MagicStarter\Console\PruneSupportArticleImagesCommand;
use AnilcanCakir\MagicStarter\Console\PurgeDeletedUsersCommand;
use AnilcanCakir\MagicStarter\Console\PurgeTrashedTeamsCommand;
use AnilcanCakir\MagicStarter\Console\ReconcileBillingEntitlements;
use AnilcanCakir\MagicStarter\Console\RunDueAiTasksCommand;
use AnilcanCakir\MagicStarter\Console\SupportDoctorCommand;
use AnilcanCakir\MagicStarter\Console\SweepSupportConversationsCommand;
use AnilcanCakir\MagicStarter\Mail\MailRoute;
use AnilcanCakir\MagicStarter\Mail\OneSignalTransport;
use AnilcanCakir\MagicStarter\Mail\RoutingTransport;
use AnilcanCakir\MagicStarter\Support\MailBrand;
use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\Suspensions\SuspensionReasons;
use Filament\Panel;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
// Aliased because this file already imports the `Event` FACADE below, and the
// scheduler's Event is a different thing entirely: one dispatches listeners, the
// other is a single entry on the schedule.
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Cashier\Cashier;
use Laravel\Sanctum\Sanctum;
use LogicException;
use RuntimeException;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\MicrosoftExtendSocialite;
use Throwable;

/**
 * Service provider for the Magic Starter package.
 *
 * Handles configuration merging, action contract binding,
 * Sanctum token model setup, password reset URL, and
 * personal team creation on registration.
 */
class MagicStarterServiceProvider extends ServiceProvider
{
    /**
     * Register package services, merge configuration, and bind action contracts.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/magic-starter.php',
            'magic-starter',
        );

        // Prevent Sanctum from auto-loading its own migrations — we provide a custom version.
        if (class_exists(Sanctum::class) && method_exists(Sanctum::class, 'ignoreMigrations')) {
            Sanctum::ignoreMigrations();
        }

        // Bind all action contracts to package default implementations.
        // Consuming apps can override any of these with singleton() in their AppServiceProvider.
        $this->app->bind(Contracts\CreatesUsers::class, Actions\CreateUser::class);
        $this->app->bind(Contracts\UpdatesUserProfiles::class, Actions\UpdateUserProfile::class);
        $this->app->bind(Contracts\ConfirmsPendingEmails::class, Actions\ConfirmPendingEmail::class);
        $this->app->bind(Contracts\CompletesPendingSignUps::class, Actions\CompletePendingSignUp::class);
        $this->app->bind(Contracts\UpdatesUserPasswords::class, Actions\UpdateUserPassword::class);
        $this->app->bind(Contracts\DeletesUsers::class, Actions\DeleteUser::class);
        $this->app->bind(Contracts\SchedulesUserDeletion::class, Actions\ScheduleUserDeletion::class);
        $this->app->bind(Contracts\ReleasesUserBilling::class, Actions\ReleaseUserBilling::class);
        $this->app->bind(Contracts\CreatesTeams::class, Actions\CreateTeam::class);
        $this->app->bind(Contracts\UpdatesTeams::class, Actions\UpdateTeam::class);
        // Bound to the subscription-guarded action rather than the plain one.
        // The guard is unconditional like every binding above it: the store
        // half reads `plan_provider`/`plan_status` through Eloquent's own
        // attribute access, which answers null on a table that never got the
        // provenance columns, and the card half answers false for a model
        // without Cashier's trait (billing feature off, or `billing.billable`
        // pointed elsewhere), so the extra checks are a safe no-op there and
        // real ones only where the schema and the config both say they should be.
        $this->app->bind(Contracts\DeletesTeams::class, Actions\SubscriptionGuardedDeleteTeam::class);
        // The restorable half of a team delete, behind the same guard: with the
        // restorable-teams feature on, `DELETE teams/{team}` trashes through this
        // contract instead of deleting, and must refuse a billed team just as the
        // line above does. Unconditional like every binding here; only the
        // feature decides whether the endpoint reaches it.
        $this->app->bind(Contracts\TrashesTeams::class, Actions\SubscriptionGuardedTrashTeam::class);
        $this->app->bind(Contracts\AddsTeamMembers::class, Actions\AddTeamMember::class);
        $this->app->bind(Contracts\RemovesTeamMembers::class, Actions\RemoveTeamMember::class);
        $this->app->bind(Contracts\InvitesTeamMembers::class, Actions\InviteTeamMember::class);
        $this->app->bind(Contracts\AcceptsTeamInvitations::class, Actions\AcceptTeamInvitation::class);
        $this->app->bind(Contracts\UpdatesTeamMemberRoles::class, Actions\UpdateTeamMemberRole::class);
        $this->app->bind(Contracts\TransfersTeamOwnership::class, Actions\TransferTeamOwnership::class);
        $this->app->bind(Contracts\CancelsTeamInvitations::class, Actions\CancelTeamInvitation::class);
        $this->app->bind(Contracts\ResendsTeamInvitations::class, Actions\ResendTeamInvitation::class);
        $this->app->bind(Contracts\CancelsUserDeletion::class, Actions\CancelUserDeletion::class);
        $this->app->bind(Contracts\SuspendsUsers::class, Actions\SuspendUser::class);
        $this->app->bind(Contracts\LiftsSuspensions::class, Actions\LiftSuspension::class);
        $this->app->bind(Contracts\RevokesApiTokens::class, Actions\RevokeApiTokens::class);
        $this->app->bind(Contracts\CreatesGuestUsers::class, Actions\CreateGuestUser::class);
        $this->app->bind(Contracts\ClaimsGuestAccounts::class, Actions\ClaimGuestAccount::class);
        $this->app->bind(Contracts\IssuesHandoffCodes::class, Actions\IssueHandoffCode::class);
        $this->app->bind(Contracts\ExchangesHandoffCodes::class, Actions\ExchangeHandoffCode::class);
        $this->app->bind(Contracts\IssuesDeviceCodes::class, Actions\IssueDeviceCode::class);
        $this->app->bind(Contracts\ExchangesDeviceCodes::class, Actions\ExchangeDeviceCode::class);
        $this->app->bind(Contracts\ApprovesDeviceCodes::class, Actions\ApproveDeviceCode::class);
        $this->app->bind(Contracts\SendsOtpCodes::class, Actions\LogOtpProvider::class);
        $this->app->bind(Contracts\SendsEmailOtpCodes::class, Actions\SendEmailOtpCode::class);
        $this->app->bind(Contracts\VerifiesOtpCodes::class, Actions\CacheOtpVerifier::class);
        $this->app->bind(Contracts\ResolvesOtpUsers::class, Actions\ResolveOtpUser::class);
        $this->app->singleton(Support\TwoFactorAuthenticationProvider::class);
        // One instance, so the mail router and a transport further down its chain read the same class.
        $this->app->singleton(MailRoute::class);
        // A singleton (not the `#[Singleton]` attribute, which needs Laravel 12.21
        // while the package floors at 12.0) so tests hand every Apple provider one client.
        $this->app->singleton(Social\AppleProviderFactory::class);
        $this->app->bind(Contracts\ResolvesSocialUsers::class, Actions\ResolveSocialUser::class);
        $this->app->bind(Contracts\CreatesUsersFromProvider::class, Actions\CreateUserFromProvider::class);
        $this->app->bind(Contracts\ConnectsSocialAccounts::class, Actions\ConnectSocialAccount::class);
        $this->app->bind(Contracts\DisconnectsSocialAccounts::class, Actions\DisconnectSocialAccount::class);
        $this->app->bind(Contracts\ConfirmsSocialLinks::class, Actions\ConfirmSocialLink::class);
        $this->app->bind(Contracts\SetsUserPasswords::class, Actions\SetUserPassword::class);
        $this->app->bind(Contracts\EnablesTwoFactorAuthentication::class, Actions\EnableTwoFactorAuthentication::class);
        $this->app->bind(Contracts\ConfirmsTwoFactorAuthentication::class, Actions\ConfirmTwoFactorAuthentication::class);
        $this->app->bind(Contracts\DisablesTwoFactorAuthentication::class, Actions\DisableTwoFactorAuthentication::class);
        $this->app->bind(Contracts\GeneratesNewRecoveryCodes::class, Actions\GenerateNewRecoveryCodes::class);
        $this->app->bind(Contracts\OpensSupportConversations::class, Actions\OpenSupportConversation::class);
        $this->app->bind(Contracts\PostsCustomerSupportMessages::class, Actions\PostCustomerSupportMessage::class);
        $this->app->bind(Contracts\RepliesToSupport::class, Actions\ReplyToSupportConversation::class);
        $this->app->bind(Contracts\ChangesSupportConversations::class, Actions\ChangeSupportConversation::class);

        // How the support AI records a billing change for staff to decide. Unconditional
        // like the AppRelease binds: the action answers its own refusal while the
        // support-proposals feature is off, and a consumer swaps it before switching it on.
        $this->app->bind(Contracts\RecordsSupportProposals::class, Actions\RecordSupportProposal::class);

        // How staff decide those proposals. Only staff of a Filament panel decide, and the
        // action checks panel access and billing clearance, so it exists only where Filament does.
        if (class_exists(Panel::class)) {
            $this->app->bind(Contracts\DecidesSupportProposals::class, Actions\DecideSupportProposal::class);
        }

        // How staff curate app releases. Unconditional like every binding above it.
        $this->app->bind(Contracts\CreatesAppReleases::class, Actions\CreateAppRelease::class);
        $this->app->bind(Contracts\UpdatesAppReleases::class, Actions\UpdateAppRelease::class);
        $this->app->bind(Contracts\DeletesAppReleases::class, Actions\DeleteAppRelease::class);
        $this->app->bind(Contracts\UpdatesMinimumBuilds::class, Actions\UpdateMinimumBuilds::class);

        // How staff curate campaigns. Unconditional like the AppRelease binds:
        // a consumer swaps the action before it switches campaigns on. The code
        // check gets Cashier's client so it shares the rail's key and pinned
        // API version; a test or a custom Stripe wrapper binds over it.
        $this->app->bind(Contracts\CreatesCampaigns::class, Actions\CreateCampaign::class);
        $this->app->bind(Contracts\UpdatesCampaigns::class, Actions\UpdateCampaign::class);
        $this->app->bind(
            Support\CampaignCodeValidator::class,
            static fn (): Support\CampaignCodeValidator => new Support\CampaignCodeValidator(Cashier::stripe()),
        );

        // How staff publish announcements. Unconditional like the AppRelease binds.
        // `ResolvesAnnouncementAudience` is the host's to bind and has no default.
        $this->app->bind(Contracts\CreatesAnnouncements::class, Actions\CreateAnnouncement::class);
        $this->app->bind(Contracts\UpdatesAnnouncements::class, Actions\UpdateAnnouncement::class);
        $this->app->bind(Contracts\DeletesAnnouncements::class, Actions\DeleteAnnouncement::class);

        // Bound unconditionally, like every binding above it: the billing
        // feature gates the SCHEMA (see InstallCommand), not the arbitration
        // contract. A consumer has to be able to bind its own entitlement
        // writer before it decides to switch billing on.
        $this->app->bind(Contracts\WritesEntitlement::class, Actions\WriteEntitlement::class);

        // Where a verified store purchase goes. The default discards it: the
        // package ships no table for a purchase history, so a consumer that
        // wants one binds its own.
        $this->app->bind(Contracts\RecordsStoreTransaction::class, Actions\DiscardStoreTransaction::class);

        // The operator side of billing, bound beside the writer it writes
        // through and unconditionally for the same reason: a consumer binds its
        // own before switching the panel's billing actions on.
        $this->app->bind(Contracts\AdministersBilling::class, Actions\AdministerBilling::class);

        // Local trials and earned months; the actions refuse while the feature is off.
        $this->app->bind(Contracts\StartsLocalTrials::class, Actions\StartLocalTrial::class);
        $this->app->bind(Contracts\EarnsPlanTime::class, Actions\EarnPlanTime::class);

        // Which web currency a caller is shown and charged in. Unconditional
        // like the two above: an adopter replaces the rule before switching
        // billing on, not after.
        $this->app->bind(Contracts\ResolvesBillingCurrency::class, Actions\ResolveBillingCurrency::class);

        // The trial card check's two Stripe calls. Bound so an application
        // with its own Stripe wrapper binds a subclass over it, and so a test
        // replaces the network without replacing the job's rules.
        $this->app->bind(Support\TrialCardGateway::class);

        // Unconditional for the same reason as WritesEntitlement: every
        // billing path records through it whatever the feature flags say. A
        // singleton so the table check runs once per worker.
        $this->app->singleton(Support\BillingEventRecorder::class);

        // Unconditional like the billing recorder: the recorder itself answers
        // null while the ai-runs feature is off, so a host records without
        // branching. A singleton so each table check runs once per worker.
        $this->app->singleton(Contracts\RecordsAiRuns::class, Support\AiRuns\AiRunRecorder::class);

        // Unconditional like the recorder: a host registers its prompts at boot
        // whatever the flags say, and the resolver answers the code default
        // while the ai-prompts feature is off. The registry is a singleton
        // because it IS the registration; the resolver keeps no state of its own.
        $this->app->singleton(Support\AiPrompts\PromptRegistry::class);
        $this->app->bind(Contracts\ResolvesPrompts::class, Support\AiPrompts\PromptResolver::class);

        // The support tools a host registers at boot. Unconditional like the
        // prompt registry, and a singleton for the same reason: it IS the
        // registration. It holds class-strings and builds tools per turn.
        $this->app->singleton(Support\SupportAi\Tools\SupportToolRegistry::class);

        // How the support AI's knowledge-base tools rank articles. Unconditional
        // like the registry: a host with an embedding index binds its own, and
        // the tools are only offered once the host registers them.
        $this->app->bind(Contracts\SearchesSupportArticles::class, Support\SupportAi\SupportArticleSearch::class);

        // How staff tune a registered prompt. Unconditional like the AppRelease
        // binds: a consumer swaps the action before it switches ai-prompts on.
        $this->app->bind(Contracts\SavesAiPromptOverrides::class, Actions\SaveAiPromptOverride::class);
        $this->app->bind(Contracts\DeletesAiPromptOverrides::class, Actions\DeleteAiPromptOverride::class);

        // The model settings of a registered AI task, on the terms of the
        // prompts: the registry IS the registration, and with the ai-models
        // feature off the resolver answers the code defaults.
        $this->app->singleton(Support\AiModels\ModelRegistry::class);
        $this->app->bind(Contracts\ResolvesModelSettings::class, Support\AiModels\ModelSettingsResolver::class);
        $this->app->bind(Contracts\SavesAiModelSettings::class, Actions\SaveAiModelSettings::class);
        $this->app->bind(Contracts\RestoresAiModelSettings::class, Actions\RestoreAiModelSettings::class);
        $this->app->bind(Contracts\ResetsAiModelSettings::class, Actions\ResetAiModelSettings::class);
        // The AI tasks a host registers at boot, on the terms of the models: with
        // the ai-tasks feature off nothing is read, scheduled or mounted.
        $this->app->singleton(Support\AiTasks\AiTaskRegistry::class);
        $this->app->singleton(Support\AiTasks\AiTaskRunLog::class);
        $this->app->bind(Contracts\ResolvesAiTaskSettings::class, Support\AiTasks\AiTaskSettingsResolver::class);
        $this->app->bind(Contracts\ChecksAiTaskDayLimits::class, Support\AiTasks\AiTaskSettingsResolver::class);
        $this->app->bind(Contracts\SavesAiTaskSettings::class, Actions\SaveAiTaskSettings::class);
        $this->app->bind(Contracts\ResetsAiTaskSettings::class, Actions\ResetAiTaskSettings::class);
        $this->app->bind(Contracts\StartsAiTasks::class, Actions\StartAiTask::class);

        // The remote switches a host registers at boot, and how staff flip one.
        // Unconditional like the prompt registry: with the feature off every
        // switch is on and nothing is read.
        $this->app->singleton(Support\RemoteSwitches\RemoteSwitchRegistry::class);
        $this->app->bind(Contracts\UpdatesRemoteSwitches::class, Actions\UpdateRemoteSwitch::class);

        // Cashier is wired HERE and never in boot(), because boot() is already
        // too late: CashierServiceProvider::boot() registers the stripe/webhook
        // route under config('cashier.path') the moment it runs, and every
        // provider's register() runs before any provider's boot(), so this is
        // the only phase that can still refuse those routes (maintainer
        // confirmed, laravel/cashier#1739). The package serves the webhook
        // itself, under a key of its own, so Cashier's copy would be a second
        // endpoint on the same events.
        //
        // The gate is the billing feature and not the mere presence of Cashier,
        // because the require is unconditional (see the Billing block in
        // config/magic-starter.php): an adopter who installs this package and
        // drives Cashier directly keeps Cashier's own routes untouched.
        //
        // The useXModel() family belongs in this phase for the same reason, and
        // the maintainer's answer on #1739 covers both: Cashier resolves these
        // statics from its own boot() onwards, so register() is the last phase
        // that still lands.
        //
        // The two subscription calls hand over a CLASS NAME the package owns
        // outright, and neither instantiates a model nor reads the billable
        // subject. They are skipped when 'billing.package_subscription_models'
        // is false: an application whose subscription tables came from
        // Cashier's own migrations has bigint keys there, and the package's
        // models would key them by use_uuids, so every subscription write would
        // fail. Cashier's own integer-keyed models are left in place for it.
        // useCustomerModel() is the one that DOES resolve the billable,
        // which is why the guard runs beside it here rather than only in boot():
        // by boot() Cashier has already been handed a model, so a refusal there
        // would come after the wrong one was accepted.
        //
        // Wiring it is not optional now that the Stripe rail ships. Cashier's
        // findBillable() reads this static, and left at its 'App\Models\User'
        // default it searches the users table on a team-billing application and
        // matches nobody: every delivery resolves no customer, returns 200, and
        // writes no entitlement.
        if (Features::hasBillingFeatures()) {
            Cashier::ignoreRoutes();

            if (config('magic-starter.billing.package_subscription_models', true)) {
                Cashier::useSubscriptionModel(Models\Subscription::class);
                Cashier::useSubscriptionItemModel(Models\SubscriptionItem::class);
            }

            $this->guardBillableSubject();

            Cashier::useCustomerModel(MagicStarter::billableModel());
        }

        // OneSignal SDK client singleton (resolved lazily, only when injected).
        $this->app->singleton(\onesignal\client\api\DefaultApi::class, function (): \onesignal\client\api\DefaultApi {
            $restApiKey = MagicStarter::onesignalRestApiKey();

            if ($restApiKey === null) {
                throw new \RuntimeException(
                    'OneSignal REST API key missing. Set ONESIGNAL_REST_API_KEY, magic-starter.onesignal.rest_api_key, or services.onesignal.rest_api_key.',
                );
            }

            $config = \onesignal\client\Configuration::getDefaultConfiguration()
                ->setRestApiKeyToken($restApiKey);

            // Bounded on purpose: a send that hangs never fails, so a failover mailer would never move on, and a
            // status-page subscribe confirmation is sent inside a web request. The bound is on the shared client,
            // so push and SMS calls through it are limited too.
            $client = new \GuzzleHttp\Client(['timeout' => 10, 'connect_timeout' => 5]);

            return new \onesignal\client\api\DefaultApi($client, $config);
        });
    }

    /**
     * Bootstrap package routes, commands, Sanctum, password reset, and event listeners.
     */
    public function boot(): void
    {
        // 0. Refuse a billable subject the rest of this boot cannot serve.
        $this->guardBillableSubject();

        // 0b. Refuse an AI run mask pattern that would otherwise fail every write.
        $this->guardAiRunMaskPatterns();

        // 0c. Refuse suspension reasons no suspension could be stored or explained with.
        $this->guardSuspensionReasons();

        // 0d. Refuse suspension lengths the panel could offer no choice from.
        $this->guardSuspensionLengths();

        // 1. Register named rate limiters for package endpoints.
        $this->configureRateLimiting();

        // 1b. The `onesignal` mail transport, chosen per mailer by `mail.mailers.*.transport`. Nothing selects
        //     it until a mailer asks for it, so registering it changes no existing mail.
        Mail::extend(OneSignalTransport::TRANSPORT, fn () => new OneSignalTransport($this->app));

        // 1c. The class-based mail router: a mailer with `transport` `magic-starter-router` sends each mail class
        //     through the mailer `magic-starter.mail.onesignal` names, or through its own `default`. The stamp
        //     only touches mail on such a mailer, so a mail on any other mailer keeps its headers.
        Mail::extend(RoutingTransport::TRANSPORT, fn (array $config) => new RoutingTransport(
            $this->app->make('mail.manager'),
            $config['default'] ?? 'smtp',
            $this->app->make(MailRoute::class),
        ));
        Event::listen(MessageSending::class, Listeners\StampMailClass::class);

        // A rolled back guest column must not stay a cached "yes", or the panel queries a column that is gone.
        Event::listen(MigrationsEnded::class, static fn () => Support\GuestColumn::forget());

        // 2. Sanctum personal access token model binding.
        if (class_exists(Sanctum::class)) {
            Sanctum::usePersonalAccessTokenModel(
                Models\PersonalAccessToken::class,
            );
        }

        // 2. Password reset URL using package config with app config fallback.
        ResetPassword::createUrlUsing(
            fn (object $notifiable, string $token): string => Support\PasswordResetUrl::to(
                // An address cast to an object would otherwise be left out of the query.
                (string) $notifiable->getEmailForPasswordReset(),
                $token,
            ),
        );

        // 3. Auto-register team policy and personal team creation when teams feature is enabled.
        if (Features::hasTeamFeatures()) {
            Gate::policy(MagicStarter::teamModel(), Policies\TeamPolicy::class);

            Event::listen(
                Registered::class,
                Listeners\CreatePersonalTeamListener::class,
            );
        }

        // 3.4. Register the billing WRITE gate when the billing feature is on.
        //
        // A NAMED ABILITY and never `Gate::policy(MagicStarter::billableModel(),
        // ...)`, and the difference is load-bearing rather than stylistic. The
        // policy map is keyed by model class and `Gate::policy()` is a plain
        // assignment, so under `billing.billable = 'team'` the billable model IS
        // the team model and a second registration would REPLACE the entry made
        // three lines above: either team member management, invitations and
        // deletion go unguarded, or every billing write is refused. Nothing on
        // the billing side could observe it, because the billing ability would
        // keep answering correctly the whole time.
        //
        // Gated on the feature and defined AFTER the teams block on purpose: the
        // coexistence this comment defends is only real when both are on, so the
        // two registrations sit where a reader sees them together.
        //
        // 3.4a. Refuse a catalogue that would sell the wrong thing.
        //
        // A throw, unlike the store-rail log below, because what it catches
        // moves money the wrong way rather than leaving a rail inert: a config
        // published before the catalogue existed (the merge is shallow, so it
        // maps no tier at all), a buyable free floor, one Play subscription
        // granting two tiers. First in the gate so nothing below it registers
        // against a catalogue it cannot trust; the one process it lets through,
        // `billing:doctor`, registers nothing else.
        if (Features::hasBillingFeatures() && $this->billingCatalogueBoots()) {
            Gate::define('manageBilling', [Policies\BillingPolicy::class, 'manage']);

            // 3.4b. Say ONCE that a configured store rail has no signing secret.
            //
            // Boot rather than per request, and a log line rather than a throw,
            // because the proportion matters: the rail cannot work, and nothing
            // else about the application is broken by it. A throw here would take
            // artisan down with the web surface (see guardBillableSubject() for
            // what that costs), and a per-request warning would say the same
            // thing once per delivery of an endpoint that is not even
            // registered, since the route file withholds it on this exact
            // condition.
            $this->warnAboutHalfConfiguredStoreRail();

            // 3.4c. Schedule the sweep that heals a dropped webhook.
            //
            // Registered by the PACKAGE rather than left to the adopter, because
            // a rail that only heals when somebody remembered to schedule
            // something is a rail that does not heal, and the two failures it
            // repairs are both silent: a dropped expiry is a paid tier held for
            // free forever, and a dropped purchase is a paying customer stuck on
            // the free tier with no self-serve way out.
            $this->scheduleEntitlementReconciler();

            // 3.4d. Register the reconciler with the feature, so an application
            // that does not bill has no `billing:reconcile` at all. Outside the
            // console guard, because the admin panel's "Reconcile now" runs it
            // through Artisan inside a web request; `commands()` only queues an
            // Artisan starting callback, so a request that never calls Artisan
            // pays nothing. The schedule runs it as a SEPARATE artisan process,
            // which boots this provider again and reaches this same gate, so
            // the two registrations cannot disagree.
            $this->commands([
                ReconcileBillingEntitlements::class,
            ]);

            // 3.4e. The agent-facing pair: describe what the vendors must hold,
            // and check that they hold it. Console-only, unlike the reconciler,
            // because nothing in a web request runs either.
            if ($this->app->runningInConsole()) {
                $this->commands([
                    BillingManifestCommand::class,
                    BillingDoctorCommand::class,
                ]);
            }
        }

        // 3.45. Earned months begin when a subscription ends and wait when one
        //       starts: both arrive as an applied entitlement.
        if (Features::hasPlanTimeFeatures()) {
            Event::listen(Events\Billing\EntitlementApplied::class, Listeners\SettlePlanTime::class);
        }

        // 3.5. Auto-gate notification channels when notification feature is enabled.
        if (Features::hasNotificationFeatures()) {
            Event::listen(
                NotificationSending::class,
                Listeners\GateNotificationChannels::class,
            );
        }

        // 3.6. Register OneSignal push + SMS channels when onesignal feature is enabled.
        if (Features::hasOnesignalFeatures()) {
            $channelManager = $this->app->make(\Illuminate\Notifications\ChannelManager::class);

            $channelManager->extend('onesignal', fn ($app) => $app->make(
                \AnilcanCakir\MagicStarter\Notifications\Channels\OneSignalChannel::class,
            ));

            // SMS rides the same channel via a distinct driver + builder (toSms),
            // so push and SMS stay independently toggleable. Adding sms to a
            // notification's channel set stays an opt-in consumer decision, and
            // so does the subscription: the notification's toSms() calls
            // OneSignalSubscriptions::ensureSmsSubscription() before it targets
            // the sms channel (this driver only sends).
            $channelManager->extend('onesignal-sms', fn ($app) => $app->make(
                \AnilcanCakir\MagicStarter\Notifications\Channels\OneSignalChannel::class,
                ['builderMethod' => 'toSms'],
            ));

            NotificationPreferenceRegistry::channelAliases([
                'push' => 'onesignal',
                'sms' => 'onesignal-sms',
            ]);
        }

        // 3.65. Record every model create, update and delete when the audit
        //       feature is on. Off by default: the listener is then never
        //       registered and model events cost nothing extra.
        if (Features::hasAuditFeatures()) {
            Event::listen(
                [
                    'eloquent.created: *',
                    'eloquent.updated: *',
                    'eloquent.deleted: *',
                ],
                Audit\ModelAuditListener::class,
            );

            // The panel's own writes arrive as one event and become one `admin.*` row.
            Event::listen(Events\AdminActionPerformed::class, Audit\RecordAdminAction::class);

            // Without this the trail only grows; see schedulePruneAudits().
            $this->schedulePruneAudits();
        }

        // 3.66. Hand a proven address's public support conversations to its
        //       account. `Verified` only: `Registered` proves no mailbox.
        if (Features::hasSupportFeatures()) {
            Event::listen(Verified::class, Listeners\LinkSupportConversationsOnVerified::class);

            // Tell the staff recipients a conversation is waiting on them.
            Event::listen(
                Events\SupportConversationNeedsStaff::class,
                Listeners\NotifyStaffOfSupportConversation::class,
            );

            // No pending conversation waits forever; see scheduleSupportSweep().
            $this->scheduleSupportSweep();

            // An article's images leave the public disk with it, after the commit. An upload no
            // article ever saved is the daily prune's (see schedulePruneSupportArticleImages()).
            Event::listen(
                'eloquent.deleted: ' . Models\SupportArticle::class,
                [Listeners\RemoveSupportArticleImages::class, 'deleted'],
            );
            Event::listen(
                'eloquent.updated: ' . Models\SupportArticle::class,
                [Listeners\RemoveSupportArticleImages::class, 'updated'],
            );
        }

        // 3.665. Keep each newsletter row's address in step with its owner's. A wildcard
        //        with a user-model check at event time, because `useUserModel()` may run
        //        after this boot and a subclass fires an event under its own name.
        if (Features::hasNewsletterSubscriptionFeatures()) {
            Event::listen('eloquent.updated: *', Listeners\SyncNewsletterEmail::class);
        }

        // 3.67. The route middleware that refuses a switched-off capability. With the feature, so a
        //       route that names the alias without it fails instead of running unguarded.
        if (Features::hasRemoteSwitchFeatures()) {
            $this->app->make(Router::class)->aliasMiddleware(
                'remote-switch',
                Http\Middleware\EnforceRemoteSwitch::class,
            );
        }

        // 3.671. The same for the app's own routes a suspended account must not reach.
        if (Features::hasSuspensionFeatures()) {
            $this->app->make(Router::class)->aliasMiddleware(
                'not-suspended',
                Http\Middleware\EnforceSuspension::class,
            );
        }

        // 3.68. The address gate and the suspension check read the caller, so they run after the authentication
        //       even where a group lists them first. On the kernel and not the router: Sanctum, booting later,
        //       copies the kernel's list over the router's.
        $kernel = $this->app->make(HttpKernel::class);
        $kernel->addToMiddlewarePriorityAfter(
            AuthenticatesRequests::class,
            Http\Middleware\RequireVerifiedEmail::class,
        );
        $kernel->addToMiddlewarePriorityAfter(
            AuthenticatesRequests::class,
            Http\Middleware\EnforceSuspension::class,
        );

        // 3.7. Register package translations, and the framework's own mail strings (password reset,
        // template chrome), which Laravel ships as English JSON keys with no translation. The JSON
        // file lives outside `lang/` because the `magic-starter-lang` tag publishes that whole
        // directory to `lang/vendor/magic-starter/`, where Laravel never reads a JSON file. An app's
        // own `lang/<locale>.json` loads after this path and wins per key.
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'magic-starter');
        $this->loadJsonTranslationsFrom(__DIR__ . '/../resources/lang');

        // 3.71. Register package views: the staff thread of the Filament inbox lives here.
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'magic-starter');

        // 3.72. Brand every markdown mail the app sends, once the app opted in; off, mail stays stock.
        if (MailBrand::enabled()) {
            $this->registerMailBrand();
        }

        // 4. Load package routes unless explicitly ignored.
        if (! MagicStarter::shouldIgnoreRoutes()) {
            $this->loadRoutesFrom(__DIR__ . '/routes/api.php');

            // 4b. The vendor webhook routes, loaded from a SEPARATE file with a
            // separate gate. Everything in api.php sits under
            // `magic-starter.route_prefix`, which an adopter may move with a
            // deploy; a webhook URL is registered in a vendor dashboard and
            // cannot move at all, so it must not inherit that prefix. The file
            // groups each rail under its own key and carries the reasoning.
            if (Features::hasBillingFeatures()) {
                $this->loadRoutesFrom(__DIR__ . '/routes/webhooks.php');
            }

            // 4c. The social callback, from its own file for the same reason:
            // its url is registered in every provider's console.
            if (Features::hasSocialLoginFeatures()) {
                $this->loadRoutesFrom(__DIR__ . '/routes/social.php');
            }

            // The customer side of the support desk, absent with the feature off.
            if (Features::hasSupportFeatures()) {
                $this->loadRoutesFrom(__DIR__ . '/routes/support.php');
            }

            // The public unsubscribe link, from its own file: every mail sent carries its url.
            if (Features::hasNewsletterSubscriptionFeatures()) {
                $this->loadRoutesFrom(__DIR__ . '/routes/newsletter.php');
            }
        }

        // 4c2. A password or address change ends the confirmations asked for before it.
        if (Features::hasSocialLinkConfirmationFeatures()) {
            $this->dropSocialLinkConfirmationsOnCredentialChange();
        }

        // 4d. Socialite has no core Microsoft driver; socialiteproviders adds it
        // only for a SocialiteWasCalled listener, so the package wires the one
        // driver it signs users in with rather than leaving every adopter to.
        if (Features::hasSocialLoginFeatures()) {
            Event::listen(SocialiteWasCalled::class, [MicrosoftExtendSocialite::class, 'handle']);

            // 4e. Say once that the Android target can be claimed by another app.
            $this->warnAboutInterceptableAndroidTarget();
        }

        // 5. Console-only: publish config, migrations, and stubs.
        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                PurgeDeletedUsersCommand::class,
                PurgeTrashedTeamsCommand::class,
                MailDoctorCommand::class,
                PruneMailSendsCommand::class,
            ]);

            // Not gated: the mail router is a config switch, not a feature, and the prune skips a
            // host whose `magic_starter_mail_sends` table was never published.
            $this->schedulePruneMailSends();

            // Not gated here either: the entry itself asks whether an idle limit applies.
            $this->schedulePruneIdleTokens();

            if (Features::hasPendingSignUpFeatures()) {
                $this->commands([
                    PrunePendingSignUpsCommand::class,
                ]);
                $this->schedulePrunePendingSignUps();
            }

            if (Features::hasSocialLinkConfirmationFeatures()) {
                $this->commands([
                    PruneSocialLinkConfirmationsCommand::class,
                ]);
                $this->schedulePruneSocialLinkConfirmations();
            }

            // Registered with the feature, like the reconciler (3.4d): the table
            // the command prunes exists only once the audit migration does.
            if (Features::hasAuditFeatures()) {
                $this->commands([
                    PruneAuditsCommand::class,
                ]);
            }

            // Registered and scheduled with the feature: the tables the command
            // prunes exist only once the ai-runs migrations did.
            if (Features::hasAiRunFeatures()) {
                $this->commands([
                    PruneAiRunsCommand::class,
                ]);

                $this->schedulePruneAiRuns();
            }

            if (Features::hasAiTaskFeatures()) {
                $this->commands([
                    RunDueAiTasksCommand::class,
                ]);

                $this->scheduleDueAiTasks();
            }

            // Webhook claims accumulate whether or not a catalogue boots, so this
            // is gated on the feature alone, unlike the reconciler (3.4c).
            if (Features::hasBillingFeatures()) {
                $this->commands([
                    PruneBillingRecordsCommand::class,
                    ExpireBillingGrantsCommand::class,
                ]);

                $this->schedulePruneBillingRecords();
                $this->scheduleExpireBillingGrants();
            }

            // The AI desk's sweeper and doctor, with the feature like its routes.
            if (Features::hasSupportFeatures()) {
                $this->commands([
                    SweepSupportConversationsCommand::class,
                    SupportDoctorCommand::class,
                ]);

                // The knowledge base's own switch as well: its migration is published, not loaded, so a host
                // that upgrades with the articles off has no table for a daily prune to read.
                if (config('magic-starter.support.articles.enabled')) {
                    $this->commands([PruneSupportArticleImagesCommand::class]);
                    $this->schedulePruneSupportArticleImages();
                }
            }

            // Filament is an optional dependency: its commands exist only where it
            // is installed, so the package boots without it.
            if (class_exists(Panel::class)) {
                $this->commands([
                    FilamentInstallCommand::class,
                    FilamentEjectCommand::class,
                ]);
            }

            $this->publishes([
                __DIR__ . '/../config/magic-starter.php' => config_path('magic-starter.php'),
            ], 'magic-starter-config');

            $this->publishesMigrations([
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ], 'magic-starter-migrations');

            $this->publishes([
                __DIR__ . '/../stubs/actions' => app_path('Actions/MagicStarter'),
            ], 'magic-starter-stubs');

            $this->publishes([
                __DIR__ . '/../stubs/policies' => app_path('Policies'),
            ], 'magic-starter-policies');
            $this->publishes([
                __DIR__ . '/../stubs/models/Team.php' => app_path('Models/Team.php'),
                __DIR__ . '/../stubs/models/TeamUser.php' => app_path('Models/TeamUser.php'),
                __DIR__ . '/../stubs/models/TeamInvitation.php' => app_path('Models/TeamInvitation.php'),
            ], 'magic-starter-models');
            $this->publishes([
                __DIR__ . '/../lang' => $this->app->langPath('vendor/magic-starter'),
            ], 'magic-starter-lang');
            $this->publishes([
                __DIR__ . '/../stubs/models/User.php' => app_path('Models/User.php'),
            ], 'magic-starter-user-model');
            $this->publishes([
                __DIR__ . '/../stubs/factories/UserFactory.php' => database_path('factories/UserFactory.php'),
            ], 'magic-starter-factories');

        }
    }

    /**
     * Refuse to boot when the declared billable subject cannot exist.
     *
     * `magic-starter.billing.billable` names WHAT this application bills, and
     * `'team'` is only answerable while the teams feature is on: with teams off
     * this provider registers no personal-team listener (step 3 below), so there
     * is no team at all, not even a personal one, and every entitlement write
     * would have nothing to land on. Saying so here costs one boot; saying it at
     * the first payment costs a customer their tier.
     *
     * CALLED FROM BOTH PHASES, and neither call is redundant. Config is loaded
     * before any provider registers, so both phases can read the token, and what
     * decides where the guard belongs is ORDER OF USE. In `boot()` the first use
     * is the teams gate's `Gate::policy` further down this method, so a refusal
     * at the top of it is strictly earlier. In `register()` the first use is
     * `Cashier::useCustomerModel(MagicStarter::billableModel())`, which Cashier
     * requires in that phase, and `boot()` would be too late to stop the wrong
     * model being handed over. The `register()` call sits inside the billing
     * gate with the reader it protects; this one covers every application that
     * has teams and no billing at all.
     *
     * The method is idempotent by construction: it reads config and either
     * throws or returns, so calling it twice costs two config reads.
     *
     * @throws RuntimeException
     */
    private function guardBillableSubject(): void
    {
        $subject = config('magic-starter.billing.billable');

        // The token is validated EXHAUSTIVELY here and not only on the 'team'
        // branch below, because an unrecognised value is the failure this guard
        // exists to make early. Left to the lazy path it boots cleanly and throws
        // at whatever first resolves the billable, which from the moment a rail
        // ships is a payment webhook: money taken, entitlement unwritten, and a
        // typo like 'teams' as the cause. The migration was rescued from exactly
        // this shape of deferred failure, so the guard must not reintroduce it.
        // ABSENCE is exempt, not NULL, and the distinction is the whole point.
        // `mergeConfigFrom` is a shallow merge, so a consumer who published a
        // `billing` block before this key existed has no key at all, and
        // `billableModel()`'s `'user'` default is what serves them; refusing to
        // boot over that would break every such adopter on upgrade.
        //
        // But an EXPLICIT null is a present key, and `config()`'s default only
        // fires for a missing one (`Arr::get` treats a null value as existing),
        // so `billableModel()` throws on it. Exempting null here rather than
        // absence would therefore boot green and defer that throw to whatever
        // first resolves the billable, which is the exact deferral this guard
        // exists to remove. `has()` is what tells the two apart.
        if (config()->has('magic-starter.billing.billable')
            && ! in_array($subject, ['user', 'team'], true)
        ) {
            throw new RuntimeException(sprintf(
                '[magic-starter.billing.billable] is [%s], which is not a billable subject. '
                . "Set it to 'user' or to 'team'.",
                is_string($subject) ? $subject : get_debug_type($subject),
            ));
        }

        if ($subject !== 'team') {
            return;
        }

        if (Features::hasTeamFeatures()) {
            return;
        }

        throw new RuntimeException(sprintf(
            "[magic-starter.billing.billable] is set to 'team', which requires the [%s] feature: "
            . 'with teams off no team exists to hold an entitlement, so nothing could be billed. '
            . "Enable it in [magic-starter.features], or bill the 'user' subject instead. "
            . 'This throws from boot, so artisan is down while it holds: if the value came from a '
            . 'cached config, delete bootstrap/cache/config.php by hand, because config:clear '
            . 'cannot run either.',
            Features::teams(),
        ));
    }

    /**
     * Refuse to boot when an extra AI run mask pattern does not compile.
     *
     * The masker runs inside the host's AI call path, where an invalid pattern
     * would raise a warning, which Laravel turns into an `ErrorException`, on
     * every recorded call. Failing the deploy once is the cheaper outcome, like
     * {@see self::guardBillableSubject()}. Checked only while the ai-runs feature
     * is on, since nothing reads the patterns otherwise.
     *
     * @throws RuntimeException
     */
    private function guardAiRunMaskPatterns(): void
    {
        if (! Features::hasAiRunFeatures()) {
            return;
        }

        /** @var list<string> $patterns */
        $patterns = config('magic-starter.ai_runs.mask.extra_patterns', []);

        foreach ($patterns as $pattern) {
            // Silenced because the exception below carries the same compile error and names the pattern.
            if (@preg_match($pattern, '') !== false) {
                continue;
            }

            throw new RuntimeException(sprintf(
                '[magic-starter.ai_runs.mask.extra_patterns] holds [%s], which is not a valid PCRE pattern: %s. '
                . 'Fix or remove it; the AI run log masks every body with it.',
                $pattern,
                error_get_last()['message'] ?? preg_last_error_msg(),
            ));
        }
    }

    /**
     * Refuse to boot with suspensions on and a length that is neither a whole number of days nor null.
     *
     * @throws RuntimeException When `magic-starter.suspensions.lengths` lists anything else.
     */
    private function guardSuspensionLengths(): void
    {
        $lengths = config('magic-starter.suspensions.lengths');

        if (! Features::hasSuspensionFeatures() || $lengths === null) {
            return;
        }

        $valid = is_array($lengths) && array_filter(
            $lengths,
            static fn (mixed $length): bool => $length !== null && ! (is_int($length) && $length > 0),
        ) === [];

        if (! $valid) {
            throw new RuntimeException(
                '[magic-starter.suspensions.lengths] must be null or a list of whole numbers of days above zero, '
                . 'with null for no end.',
            );
        }
    }

    /**
     * Refuse to boot with suspensions on and reasons that are not a {@see Contracts\DescribesSuspension} enum.
     *
     * @throws RuntimeException When `magic-starter.suspensions.reasons` names anything else.
     */
    private function guardSuspensionReasons(): void
    {
        if (! Features::hasSuspensionFeatures()) {
            return;
        }

        $reasons = SuspensionReasons::configured();

        if (is_string($reasons) && is_subclass_of($reasons, Contracts\DescribesSuspension::class)) {
            return;
        }

        throw new RuntimeException(sprintf(
            '[magic-starter.suspensions.reasons] holds [%s], which is not a backed enum that implements [%s]. '
            . 'Name one; staff choose the reason of a suspension from it.',
            is_string($reasons) ? $reasons : get_debug_type($reasons),
            Contracts\DescribesSuspension::class,
        ));
    }

    /**
     * Whether the billing catalogue validates, refusing boot when it does not.
     *
     * One process is let through: `billing:doctor`, which exists to report this
     * exact failure and cannot while boot throws before it is registered. It
     * logs the refusal, registers the doctor alone and answers false, so no
     * gate, schedule or reconciler is wired against the catalogue. Every other
     * process keeps the throw, the console included: a deploy's `migrate`
     * failing on the catalogue is what stops a broken config before the web
     * serves it.
     *
     * @throws LogicException The catalogue's own refusal, outside the doctor.
     */
    private function billingCatalogueBoots(): bool
    {
        try {
            Support\BillingCatalogue::validate();
        } catch (LogicException $refusal) {
            if (! $this->app->runningConsoleCommand(BillingDoctorCommand::NAME)) {
                throw $refusal;
            }

            Log::error($refusal->getMessage(), [
                'reason' => 'invalid_billing_catalogue',
            ]);

            $this->commands([
                BillingDoctorCommand::class,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Log, once per boot, that the store rail is configured without the secret
     * that authenticates its deliveries.
     *
     * ERROR level rather than warning, and the distinction is the point: a
     * warning is a decision not to act on something a rail said, and this is a
     * rail that cannot say anything at all. The whole store surface is inert
     * while it holds, and nothing else in the application will ever mention it.
     *
     * The `reason` is DISTINCT from the per-request `unconfigured_secret` the
     * controller refuses a delivery with, deliberately. The two describe
     * different failures: this one is a rail that was never registered, that one
     * is a registered endpoint refusing a caller it cannot identify, which is
     * what an adopter who configured nothing but the route still gets. A shared
     * reason would make a boot-time misconfiguration indistinguishable from a
     * forged delivery in the log.
     *
     * {@see StoreRailConfiguration::isMisconfigured()} is the one predicate
     * behind this line, the route file's registration and the installer's
     * refusal, so the three cannot drift into disagreeing about what a
     * configured rail is.
     */
    private function warnAboutHalfConfiguredStoreRail(): void
    {
        if (! Support\StoreRailConfiguration::isMisconfigured()) {
            return;
        }

        Log::error(
            'The RevenueCat store rail is configured without a webhook signing secret, so its endpoint is '
            . 'not registered and no store purchase can reach this application. Set REVENUECAT_WEBHOOK_SECRET '
            . '(or [magic-starter.billing.revenuecat.webhook_secret]) to the secret from the RevenueCat '
            . 'dashboard webhook integration.',
            [
                'reason' => 'store_rail_without_webhook_secret',
                'path' => config('magic-starter.billing.revenuecat.path', 'webhooks/revenuecat'),
            ],
        );
    }

    /**
     * Log, once per boot, that the Android social redirect target is not an https App Link.
     *
     * Any Android app can register the same custom scheme, and the system may
     * hand it the browser's return, one-time code included; a verified App
     * Link can only open the app that owns the domain. The code stays bound to
     * the starting app's PKCE verifier, so an interceptor cannot redeem it, but
     * it can still swallow the sign-in. A warning rather than a refusal: the
     * target works, it is only weaker than it should be.
     */
    private function warnAboutInterceptableAndroidTarget(): void
    {
        $target = config('magic-starter.social.redirects.android');

        if (! is_string($target) || $target === '' || str_starts_with(strtolower($target), 'https://')) {
            return;
        }

        Log::warning(
            '[magic-starter.social.redirects.android] is not an https App Link, so another app registering '
            . 'the same scheme can catch the sign-in. Point MAGIC_STARTER_SOCIAL_ANDROID_REDIRECT at a verified '
            . 'https App Link.',
            [
                'target' => $target,
            ],
        );
    }

    /**
     * Put `billing:reconcile` on the schedule, at the adopter's cadence.
     *
     * Attached through `callAfterResolving()` rather than from `$this->app->
     * booted()`, so the scheduler is touched only by the processes that actually
     * consult it (`schedule:run`, `schedule:list`, `schedule:work`) instead of
     * being built on every web request for a task no web request runs.
     *
     * `withoutOverlapping()` is not boilerplate here: the sweep makes one network
     * read per store subject, so it can outlive its own tick, and two of them
     * would re-read the same subscriber and write the same row twice.
     *
     * `onOneServer()` IS NOT FLEET-WIDE PROTECTION ON EVERY CACHE STORE, and
     * saying so is the whole reason this docblock exists. Laravel takes the
     * once-per-fleet lock through the default cache store
     * ({@see \Illuminate\Console\Scheduling\CacheSchedulingMutex::create()}), and
     * both the `file` and the `array` store implement `LockProvider` LOCALLY: a
     * file on that server's own disk, an array in that process's own memory. So
     * on either of them every server acquires its own lock, every server runs its
     * own sweep, and nothing raises or warns. An adopter who needs one sweep per
     * fleet points the default cache at a shared store (redis, memcached,
     * database, dynamodb); an adopter who does not gets one sweep per server,
     * which costs one authoritative store read per subject per server.
     */
    private function scheduleEntitlementReconciler(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->applyReconcilerCadence(
                $schedule->command(ReconcileBillingEntitlements::NAME)
                    ->name(ReconcileBillingEntitlements::NAME)
                    ->withoutOverlapping()
                    ->onOneServer(),
            );
        });
    }

    /**
     * Put `magic-starter:audit:prune` on the schedule, daily.
     *
     * Attached through `callAfterResolving()` for the reason
     * {@see self::scheduleEntitlementReconciler()} gives: only the processes
     * that consult the scheduler build it. `withoutOverlapping()` keeps a run
     * that outlasts its tick, on a trail that has grown for years, from racing
     * its successor over the same rows. The time of day is
     * `magic-starter.schedule.audit_prune`; the cadence stays daily, because
     * retention is counted in days and a faster sweep finds nothing new.
     */
    private function schedulePruneAudits(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneAuditsCommand::NAME)
                ->name(PruneAuditsCommand::NAME)
                ->cron($this->scheduledTime('audit_prune', '0 0 * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * Put `magic-starter:ai-runs:prune` on the schedule, hourly.
     *
     * Attached through `callAfterResolving()` for the reason
     * {@see self::scheduleEntitlementReconciler()} gives, and mirroring
     * {@see self::schedulePruneAudits()}: `withoutOverlapping()` keeps a run
     * that outlasts its tick from racing its successor over the same rows.
     * Hourly rather than daily because the abandon threshold is counted in
     * minutes (30 by default): a daily sweep would leave a dead run `running`
     * for up to a day. The body pass finds nothing new on most ticks. The minute
     * is `magic-starter.schedule.ai_runs_prune`; the cadence stays hourly for
     * that reason.
     */
    private function schedulePruneAiRuns(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneAiRunsCommand::NAME)
                ->name(PruneAiRunsCommand::NAME)
                ->cron($this->scheduledTime('ai_runs_prune', '0 * * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * Put `magic-starter:ai-tasks:run-due` on the schedule, every minute.
     *
     * Building the schedule, which many artisan commands do, reads no table: the task settings are read by the
     * command and, inside `schedule:run` alone, by {@see self::anyAiTaskCanBeDue()}, which spares a PHP process
     * a minute while nothing is scheduled. The overlap lock expires after five minutes so a killed run does not
     * stop the tasks for a day. `onOneServer()` with the cache-store caveat of
     * {@see self::scheduleEntitlementReconciler()}.
     */
    private function scheduleDueAiTasks(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(RunDueAiTasksCommand::NAME)
                ->name(RunDueAiTasksCommand::NAME)
                ->everyMinute()
                ->when(fn (): bool => $this->anyAiTaskCanBeDue())
                ->withoutOverlapping(5)
                ->onOneServer();
        });
    }

    /**
     * Whether a registered task has a schedule at all, in code or stored by staff. Which one is in force and
     * whether it is due stays the command's question.
     *
     * Never throws: an exception in a `when()` ends `schedule:run` and with it every later event of the
     * application. Any failure answers true, so the command starts, meets it and reports it.
     */
    private function anyAiTaskCanBeDue(): bool
    {
        try {
            $tasks = array_filter(
                $this->app->make(Support\AiTasks\AiTaskRegistry::class)->all(),
                static fn (Support\AiTasks\AiTaskDefinition $task): bool => $task->run !== null && $task->schedulable,
            );

            foreach ($tasks as $task) {
                if ($task->schedule !== null) {
                    return true;
                }
            }

            return $tasks !== []
                && Schema::hasTable('ai_task_overrides')
                && Models\AiTaskOverride::query()
                    ->whereIn('key', array_map(strval(...), array_keys($tasks)))
                    ->whereNotNull('schedule')
                    ->where('schedule', '!=', Support\AiTasks\AiTaskSchedule::OFF)
                    ->exists();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Put `magic-starter:mail:prune-sends` on the schedule, daily.
     *
     * Attached through `callAfterResolving()` for the reason
     * {@see self::scheduleEntitlementReconciler()} gives, and mirroring
     * {@see self::schedulePruneAudits()}: `withoutOverlapping()` keeps a run
     * that outlasts its tick from racing its successor over the same rows. The
     * time of day is `magic-starter.schedule.mail_prune_sends`; the cadence stays
     * daily because retention is counted in days.
     */
    private function schedulePruneMailSends(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneMailSendsCommand::NAME)
                ->name(PruneMailSendsCommand::NAME)
                ->cron($this->scheduledTime('mail_prune_sends', '0 0 * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * Put the prune of expired pending sign-ups on the schedule, hourly, or as
     * `magic-starter.schedule.pending_sign_up_prune` says.
     */
    private function schedulePrunePendingSignUps(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PrunePendingSignUpsCommand::NAME)
                ->name(PrunePendingSignUpsCommand::NAME)
                ->cron($this->scheduledTime('pending_sign_up_prune', '0 * * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * Drop an account's social link confirmations when its password or address changes, whichever path wrote it.
     *
     * A wildcard, because the application may name its user model after the package boots.
     */
    private function dropSocialLinkConfirmationsOnCredentialChange(): void
    {
        Event::listen('eloquent.updated: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            $userModel = MagicStarter::userModel();

            if ($model instanceof $userModel && $model->wasChanged(['email', 'password'])) {
                $this->app->make(Support\SocialLinkConfirmations::class)->drop($model);
            }
        });
    }

    /**
     * Put the prune of expired social link confirmations on the schedule, hourly, or as
     * `magic-starter.schedule.social_link_prune` says.
     */
    private function schedulePruneSocialLinkConfirmations(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneSocialLinkConfirmationsCommand::NAME)
                ->name(PruneSocialLinkConfirmationsCommand::NAME)
                ->cron($this->scheduledTime('social_link_prune', '0 * * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * Put the prune of idle access tokens on the schedule, daily, while `token_idle_minutes` applies.
     *
     * Laravel's own `model:prune` for the token model Sanctum uses, read when
     * the scheduler resolves so a host's subclass is the one pruned. A host
     * model that does not extend the package's knows no idle limit and gets no
     * entry. `withoutOverlapping()` and `onOneServer()` as in
     * {@see self::schedulePruneBillingRecords()}. The time of day is
     * `magic-starter.schedule.idle_tokens_prune`; daily is enough because an
     * idle token is refused whether or not its row is still there.
     */
    private function schedulePruneIdleTokens(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $model = Sanctum::personalAccessTokenModel();

            if (! is_a($model, Models\PersonalAccessToken::class, true) || $model::idleMinutes() === null) {
                return;
            }

            $schedule->command('model:prune', ['--model' => $model])
                ->name('magic-starter idle tokens prune')
                ->cron($this->scheduledTime('idle_tokens_prune', '0 0 * * *'))
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Put `magic-starter:billing:prune` on the schedule, daily.
     *
     * Attached through `callAfterResolving()` for the reason
     * {@see self::scheduleEntitlementReconciler()} gives, and mirroring
     * {@see self::schedulePruneAudits()}: `withoutOverlapping()` keeps a run
     * that outlasts its tick from racing its successor over the same rows. It
     * also takes `onOneServer()`, with the cache-store caveat that method's
     * docblock spells out: the sweep is idempotent, so a fleet that cannot
     * share a lock only repeats a delete that finds nothing. The time of day is
     * `magic-starter.schedule.billing_prune`; the cadence stays daily because
     * retention is counted in days.
     */
    private function schedulePruneBillingRecords(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneBillingRecordsCommand::NAME)
                ->name(PruneBillingRecordsCommand::NAME)
                ->cron($this->scheduledTime('billing_prune', '0 0 * * *'))
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Put `magic-starter:support:sweep` on the schedule, every minute.
     *
     * Registered by the package for the reason the reconciler is (see
     * {@see self::scheduleEntitlementReconciler()}): a pending conversation
     * whose responder job died is only ever handed to staff by this sweep, so
     * a host that forgot to schedule it would leave customers waiting on
     * nobody. Every minute because the sweep's own threshold is counted in
     * minutes. `withoutOverlapping()` and `onOneServer()` keep two sweeps off
     * one conversation; the handoff is idempotent anyway, so a fleet that
     * cannot share a lock only repeats an update that changes nothing.
     *
     * `when()` keeps the minute-by-minute cost at two cheap reads: the command
     * is spawned as its own PHP process, about half a second of CPU each time,
     * so it is spawned only while
     * {@see SweepSupportConversationsCommand::hasStranded()} finds a turn to
     * hand off. The gate runs in the scheduler's own process and shares the
     * command's predicate, so it cannot skip a turn the command would take.
     */
    private function scheduleSupportSweep(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SweepSupportConversationsCommand::NAME)
                ->name(SweepSupportConversationsCommand::NAME)
                ->everyMinute()
                ->when(static fn (): bool => SweepSupportConversationsCommand::hasStranded())
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Put `magic-starter:support-articles:prune-images` on the schedule, daily.
     *
     * Attached through `callAfterResolving()` for the reason
     * {@see self::scheduleEntitlementReconciler()} gives, and mirroring
     * {@see self::schedulePruneAudits()}: `withoutOverlapping()` keeps a run
     * that outlasts its tick from racing its successor over the same files. It
     * also takes `onOneServer()`, since the disk is shared: a fleet that cannot
     * share a lock only repeats a delete that finds nothing. The time of day is
     * `magic-starter.schedule.support_article_images_prune`; the cadence stays
     * daily because the grace is counted in hours.
     */
    private function schedulePruneSupportArticleImages(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneSupportArticleImagesCommand::NAME)
                ->name(PruneSupportArticleImagesCommand::NAME)
                ->cron($this->scheduledTime('support_article_images_prune', '0 0 * * *'))
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * Point Laravel's markdown mail at the package components and theme.
     *
     * The package directory is appended, never prepended, so a component an app
     * keeps in its own `mail.markdown.paths` still wins over the package one. It
     * is written in boot because the Markdown singleton reads both keys once, at
     * its first resolve. `config:cache` stores the config as boot left it, so the
     * next boot already finds the path and must not add it a second time.
     */
    protected function registerMailBrand(): void
    {
        $path = dirname(__DIR__) . '/resources/views/mail';
        $paths = config('mail.markdown.paths', []);

        if (! in_array($path, $paths, true)) {
            config(['mail.markdown.paths' => [...$paths, $path]]);
        }

        config(['mail.markdown.theme' => 'magic-starter::mail.theme']);
    }

    /**
     * Put `magic-starter:billing:expire-grants` on the schedule, hourly.
     *
     * Mirrors {@see self::schedulePruneBillingRecords()}: `withoutOverlapping()`
     * keeps a slow run from racing its successor over the same grants and
     * `onOneServer()` keeps a fleet from settling one grant twice. Hourly rather
     * than daily, because a grant's expiry is an instant an operator chose and
     * a day's lag is a day of a plan nobody granted. The minute is
     * `magic-starter.schedule.billing_expire_grants`; the cadence stays hourly
     * for that reason.
     */
    private function scheduleExpireBillingGrants(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(ExpireBillingGrantsCommand::NAME)
                ->name(ExpireBillingGrantsCommand::NAME)
                ->cron($this->scheduledTime('billing_expire_grants', '0 * * * *'))
                ->withoutOverlapping()
                ->onOneServer();
        });
    }

    /**
     * The cron expression `magic-starter.schedule.<key>` names, or the shipped default.
     *
     * The default is written at the call site as well as in the config file
     * because `mergeConfigFrom` is a shallow merge: a host that published the
     * config before the `schedule` block existed has no such key at all, and an
     * absent, null, blank or non-string value must keep today's time. Any other
     * string is passed on as it is, so an invalid expression raises from
     * `schedule:run` instead of being replaced.
     */
    private function scheduledTime(string $key, string $default): string
    {
        $configured = config("magic-starter.schedule.{$key}");

        if (! is_string($configured) || trim($configured) === '') {
            return $default;
        }

        return trim($configured);
    }

    /**
     * Apply the configured cadence to the reconciler's schedule entry.
     *
     * DAILY BY DEFAULT, and the default is the only lever this package has over
     * what the sweep costs. The application this rail was extracted from runs it
     * hourly, which heals inside the window the damage arrives in; but the sweep
     * makes one authoritative RevenueCat read per store subject per run, and this
     * package registers the schedule for every adopter who switches billing on,
     * including ones who never thought about the cadence. An hourly fleet walk is
     * an API bill nobody agreed to, so the shipped value is the conservative one
     * and an adopter selling mostly through the stores sets `hourly` themselves.
     * Daily is still comfortably inside Stripe's roughly three-day abandonment
     * window; what it can be a day behind is a store expiry.
     *
     * A word from the table below, or ANY cron expression, which is the escape
     * hatch for a cadence no word names. An unrecognised word therefore falls to
     * `cron()` and raises from `schedule:run` when it is not a valid expression,
     * which is the loud failure; it is never quietly reinterpreted as the
     * default. The one value that DOES read as the default is an absent, null or
     * non-string key, because `mergeConfigFrom` is a shallow merge and an adopter
     * who published the `billing` block before this key existed has no key at all.
     */
    private function applyReconcilerCadence(ScheduledEvent $event): void
    {
        $configured = config('magic-starter.billing.reconcile.cadence', 'daily');
        $cadence = is_string($configured) ? trim($configured) : '';

        match ($cadence) {
            'everyMinute' => $event->everyMinute(),
            'everyFiveMinutes' => $event->everyFiveMinutes(),
            'everyTenMinutes' => $event->everyTenMinutes(),
            'everyFifteenMinutes' => $event->everyFifteenMinutes(),
            'everyThirtyMinutes' => $event->everyThirtyMinutes(),
            'hourly' => $event->hourly(),
            'everyTwoHours' => $event->everyTwoHours(),
            'everySixHours' => $event->everySixHours(),
            'twiceDaily' => $event->twiceDaily(),
            'daily', '' => $event->daily(),
            'weekly' => $event->weekly(),
            default => $event->cron($cadence),
        };
    }

    /**
     * The source address as a limiter key, with IPv6 collapsed to its /64 ({@see NetworkAddress::key()}).
     *
     * Every limiter below that keys on the address goes through this and none
     * calls `ip()` itself: a key on the full IPv6 address lets one host rotate
     * the low 64 bits and start again.
     */
    private function addressKey(Request $request): string
    {
        return NetworkAddress::key((string) $request->ip());
    }

    /**
     * A request field as part of a limiter key, empty for anything but a string.
     *
     * A limiter runs before validation, so the field can still be an array,
     * and joining one into the key would answer 500 instead of the 422.
     */
    private function inputKey(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }

    /**
     * The `email` field as part of a limiter key, folded the way the endpoints
     * fold it, so each spelling of one address does not get attempts of its own,
     * and hashed.
     *
     * Accents, marks and characters that are not drawn go too, because a database
     * that compares by letters finds one account with and without them. The value
     * is not validated yet, so it is cut to a column's length before that work.
     */
    private function emailKey(Request $request): string
    {
        return $this->mailboxKey($this->inputKey($request, 'email'));
    }

    /**
     * An address as a limiter key, see {@see self::emailKey()}.
     */
    private function mailboxKey(string $address): string
    {
        $email = mb_strtolower(mb_substr(trim($address), 0, 255));

        return Support\KeyedHash::of(Str::transliterate((string) preg_replace('/[\p{M}\p{C}]/u', '', $email)));
    }

    /**
     * The account a live two-factor challenge names, as a limiter key.
     *
     * Null for any other token, one that expired or that a reset or a claim
     * ended included: the endpoint refuses those before it checks a code, so
     * they are no guess, and counting them would let the holder of an old
     * challenge lock the account out.
     */
    private function challengedAccount(Request $request): ?string
    {
        $challenge = Support\TwoFactorChallengeToken::read($this->inputKey($request, 'two_factor_token'));

        if ($challenge === null || $challenge['user_id'] === null || Support\TwoFactorChallengeToken::hasExpired($challenge)) {
            return null;
        }

        $user = MagicStarter::userModel()::query()->find($challenge['user_id']);

        if ($user === null || ! Support\SignInStamp::matches($user, $challenge['stamp'])) {
            return null;
        }

        return (($challenge['handoff'] ?? false) === true ? 'handoff|' : '') . $challenge['user_id'];
    }

    private function isSocialTokenRoute(Request $request): bool
    {
        return is_a((string) $request->route()?->getControllerClass(), Http\Controllers\SocialTokenController::class, true);
    }

    /**
     * The session the caller is on, among those of its account.
     *
     * A session can open any number of others through a handoff or a device code, so all of those count as one.
     */
    private function sessionKey(Request $request, Authenticatable $caller): string
    {
        $token = method_exists($caller, 'currentAccessToken') ? $caller->currentAccessToken() : null;

        if ($token instanceof Model) {
            return in_array(MagicStarter::OPENED_SESSION_ABILITY, (array) $token->getAttribute('abilities'), true)
                ? 'opened'
                : 'token|' . $token->getKey();
        }

        return $request->hasSession() ? 'cookie|' . $request->session()->getId() : '';
    }

    /**
     * Whether a profile request names another email address or phone number than the account has.
     *
     * The email is compared as the endpoint stores it, in lower case, and the phone only with the extended profile,
     * which alone saves one. It runs before validation, so a value that is no string counts as a change.
     */
    private function changesContact(Request $request, Authenticatable $caller): bool
    {
        foreach (Features::hasExtendedProfileFeatures() ? ['email', 'phone'] : ['email'] as $field) {
            if (! $request->exists($field)) {
                continue;
            }

            $sent = $request->input($field) ?? '';

            if (! is_string($sent) || Str::lower(trim($sent)) !== Str::lower((string) ($caller->{$field} ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a request names another email address than the account has, as the profile request reads it.
     */
    private function changesEmail(Request $request, Authenticatable $caller): bool
    {
        return $request->exists('email') && PendingEmail::changes($caller, $request->input('email'));
    }

    /**
     * Whether the request saves the profile, on the package's route or on one of the host's to the same action.
     */
    private function isProfileUpdate(Request $request): bool
    {
        $route = $request->route();

        return is_a((string) $route?->getControllerClass(), Http\Controllers\ProfileController::class, true)
            && $route->getActionMethod() === 'update';
    }

    /**
     * What one caller may guess at a secret: the session's share first, then what the account has over all of them.
     *
     * @return list<Limit>
     */
    private function guessLimits(Request $request, Authenticatable $caller, int $accountPerHour): array
    {
        $account = $caller::class . '|' . $caller->getAuthIdentifier();
        $session = $account . '|' . $this->sessionKey($request, $caller);

        return [
            Limit::perMinute(10)->by('session-minute|' . $session),
            Limit::perHour(30)->by('session-hour|' . $session),
            Limit::perHour($accountPerHour)->by('account-hour|' . $account),
        ];
    }

    /**
     * The recipient an OTP request names, spelled as the endpoints read it.
     *
     * The phone comes first: with the phone channel alone an email beside it is
     * ignored, and reading that email here would let a made-up one open a fresh
     * bucket for the same phone. Every other mix of the two is refused. The field
     * is part of the key, or an address sent as a `phone` would spend its budget.
     */
    private function otpRecipientKey(Request $request): string
    {
        foreach (['phone', 'email'] as $field) {
            $value = $request->input($field);

            if (is_string($value) && trim($value) !== '') {
                return $field . '|' . Str::lower(trim($value));
            }
        }

        return '';
    }

    /**
     * The signed-in caller when an OTP request names the verified email they confirm their identity with, else null.
     *
     * A phone never counts: nobody proved it, so each account could add its own
     * sends to a number of somebody else's. The route takes no authentication,
     * so the bearer is read here.
     */
    private function sendsToOwnAddress(string $recipientKey): ?Authenticatable
    {
        $caller = Http\Middleware\RequireTokenAbility::bearer();
        $own = $caller === null ? null : Support\IdentityCodeRecipient::for($caller);

        return $own?->channel === 'email' && 'email|' . $own->address === $recipientKey ? $caller : null;
    }

    /**
     * The part of the guess limit's key that names the recipient and the latest send to it.
     *
     * With no send in the life of a code the recipient alone is counted, so
     * guessing at nothing stays limited. The count shows that a code was sent,
     * as the send limit does, but not whether it was used or an account holds
     * the recipient: `OtpController::send()` caches an id for every recipient,
     * and nothing deletes it when the code is used.
     */
    private function otpGuessKey(string $recipientKey): string
    {
        $hashed = Support\KeyedHash::of($recipientKey);

        // 1. The bare recipient, spelled as `recipient()` on the requests spells
        //    it, or the id of the send would not be found.
        $recipient = Str::after($recipientKey, '|');

        // 2. Validation has not run yet: a phone no code can be sent to is not looked up.
        if (! str_contains($recipient, '@') && ! Str::isMatch('/^\+\d{1,15}$/D', $recipient)) {
            return $hashed;
        }

        // 3. A random id rather than the code, which is gone once it is used.
        $sendId = Cache::get(Actions\CacheOtpVerifier::sendKey($recipient));

        return is_string($sendId) ? $hashed . '|' . $sendId : $hashed;
    }

    /**
     * Configure named rate limiters for Magic Starter endpoints.
     */
    private function configureRateLimiting(): void
    {
        // Authentication endpoints
        // The address has a wide limit of its own beside the one per email, here
        // and on the reset, since the email is whatever the client sends.
        RateLimiter::for('magic-starter-auth-login', function ($request) {
            // An email that is not read here must not open attempts of its own for the same phone.
            $phoneAlone = Features::phoneIdentity() && ! Features::emailIdentity();
            $email = $phoneAlone ? '' : $this->emailKey($request);
            $address = $this->addressKey($request);

            return [
                Limit::perMinute(60)->by('ip|' . $address),
                Limit::perMinute(5)->by($address . '|' . $email),
            ];
        });

        RateLimiter::for('magic-starter-auth-register', function ($request) {
            return Limit::perMinute(3)->by($this->addressKey($request));
        });

        // Each of these mails an address somebody typed. The address is counted
        // last, so a request the network limit refuses costs it nothing. A phone
        // alone mails nothing and is not limited here.
        RateLimiter::for('magic-starter-pending-sign-up', function ($request) {
            if (! Features::hasPendingSignUpFeatures()) {
                return Limit::none();
            }

            // A resend mails the sign-up's own address, whatever else the body names.
            $isResend = $request->routeIs(Support\PendingSignUps::RESEND_ROUTE);
            $email = $isResend
                ? (string) $this->app->make(Support\PendingSignUps::class)
                    ->find($this->inputKey($request, 'handle'))?->email
                : trim($this->inputKey($request, 'email'));

            if ($email === '' && ! $isResend) {
                return Limit::none();
            }

            $perHour = (int) config('magic-starter.pending_sign_up.requests_per_hour_per_ip', 30);
            $limits = [
                Limit::perHour($perHour)->by('ip|' . $this->addressKey($request)),
            ];

            if ($email !== '') {
                $limits[] = Limit::perDay((int) config('magic-starter.pending_sign_up.mails_per_address_per_day', 10))
                    ->by('address|' . $this->mailboxKey($email));
            }

            return $limits;
        });

        // A client polls its handle while the person looks for the mail.
        RateLimiter::for('magic-starter-pending-sign-up-session', function ($request) {
            return Limit::perMinute(30)->by($this->addressKey($request));
        });

        // A resend mails the confirmation's own address; the daily limit per address is counted where mails are sent.
        RateLimiter::for('magic-starter-social-link', function ($request) {
            $perHour = (int) config('magic-starter.social_link_confirmation.requests_per_hour_per_ip', 30);

            return Limit::perHour($perHour)->by($this->addressKey($request));
        });

        // A client polls its handle while the person looks for the mail.
        RateLimiter::for('magic-starter-social-link-session', function ($request) {
            return Limit::perMinute(30)->by($this->addressKey($request));
        });

        RateLimiter::for('magic-starter-social-link-open', function ($request) {
            return Limit::perMinute(30)->by($this->addressKey($request));
        });

        RateLimiter::for('magic-starter-auth-social', function ($request) {
            return Limit::perMinute(10)->by($this->addressKey($request) . '|' . $request->route('provider', ''));
        });

        // Sign-in handoff. The mint is a signed-in call, so it buckets on the
        // caller and the address; the exchange has nobody signed in yet, so it
        // buckets on the address alone, like the social exchange.
        RateLimiter::for('magic-starter-auth-handoff', function ($request) {
            return Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() . '|' . $this->addressKey($request));
        });

        RateLimiter::for('magic-starter-auth-handoff-exchange', function ($request) {
            return Limit::perMinute(10)->by($this->addressKey($request));
        });

        // Device-code sign-in, the device's half: nobody is signed in on it, so
        // both bucket on the address. A device issues one code per sign-in; the
        // poll is paced by `slow_down`, and its limit only stops a flood from
        // queueing on the row lock. A refusal keeps the endpoints' never-cached
        // `{error}` shape.
        $deviceRefusal = static fn (Request $request, array $headers) => response()->json([
            'error' => 'slow_down',
        ], 429, [
            ...$headers,
            'Cache-Control' => 'no-store',
        ]);

        RateLimiter::for('magic-starter-device-issue', function ($request) use ($deviceRefusal) {
            return Limit::perMinute(10)->by($this->addressKey($request))->response($deviceRefusal);
        });

        RateLimiter::for('magic-starter-device-token', function ($request) use ($deviceRefusal) {
            return Limit::perMinute(60)->by($this->addressKey($request))->response($deviceRefusal);
        });

        // The approver's half: lookup, approve and deny share both budgets, so
        // a guess at a user code costs the same whichever endpoint makes it.
        // Two separate limits, one per account and one per address, so a fresh
        // account on the same network starts with no fresh address budget. One
        // honest approval costs two to four calls (lookup, a retyped lookup, a
        // 423 step-up and its retry), and the address budget is shared behind
        // CGNAT, so each allows ten in ten minutes.
        $approverRefusal = static fn (Request $request, array $headers) => response()->json([
            'error' => 'too_many_attempts',
        ], 429, $headers);

        RateLimiter::for('magic-starter-device-approve', function ($request) use ($approverRefusal) {
            return [
                Limit::perMinutes(10, 10)
                    ->by('user|' . $request->user()?->getAuthIdentifier())
                    ->response($approverRefusal),
                Limit::perMinutes(10, 10)
                    ->by('ip|' . $this->addressKey($request))
                    ->response($approverRefusal),
            ];
        });

        RateLimiter::for('magic-starter-auth-password-reset', function ($request) {
            $address = $this->addressKey($request);

            return [
                Limit::perMinute(30)->by('ip|' . $address),
                Limit::perMinute(3)->by($address . '|' . $this->emailKey($request)),
            ];
        });

        // 2FA challenge
        // The guesses are counted per account, whatever address or challenge they
        // come with, and the hour slows a patient search of the six digits. A
        // challenge from a handoff counts apart: it takes a session and no first
        // factor, so whoever holds one must not use up the owner's guesses.
        RateLimiter::for('magic-starter-2fa-challenge', function ($request) {
            $perAddress = Limit::perMinute(30)->by('2fa-ip|' . $this->addressKey($request));
            $account = $this->challengedAccount($request);

            return $account === null ? [$perAddress] : [
                $perAddress,
                Limit::perMinute(5)->by('2fa-account|' . $account),
                Limit::perHour(20)->by('2fa-account-hour|' . $account),
            ];
        });

        // Guest auth. The device id is whatever the client sends, so the address
        // has a limit of its own, wide enough for many people behind one.
        RateLimiter::for('magic-starter-guest-auth', function ($request) {
            $address = $this->addressKey($request);

            return [
                Limit::perMinute(60)->by('guest-ip|' . $address),
                Limit::perMinute(10)->by(
                    $address . '|' . Support\KeyedHash::of($this->inputKey($request, 'device_id')),
                ),
            ];
        });

        // OTP endpoints - combined limiter for both send and verify. The limits
        // are checked in order, and a refusal leaves the later ones uncounted.
        RateLimiter::for('magic-starter-otp', function ($request) {
            $address = $this->addressKey($request);
            $recipientKey = $this->otpRecipientKey($request);
            $guesses = (int) config('magic-starter.otp.max_guesses', 5);

            // 1. One address may not spray guesses over many recipients, nor
            //    spend the guesses of one code: `CacheOtpVerifier` allows twice
            //    as many across addresses. The second limit restarts with every
            //    send, so whoever mistyped can ask for a new code and use it.
            if (! $request->is('*otp/send*')) {
                return [
                    Limit::perMinute(30)->by('otp-verify-ip|' . $address),
                    Limit::perSecond($guesses, Actions\CacheOtpVerifier::TTL_SECONDS)
                        ->by($address . '|verify|' . $this->otpGuessKey($recipientKey)),
                ];
            }

            $sends = (int) config('magic-starter.otp.max_sends', 5);
            $minutes = (int) config('magic-starter.otp.send_window_minutes', 15);
            $daily = (int) config('magic-starter.otp.max_sends_per_day', 20);

            // 2. Whoever is signed in and sends to the verified email they
            //    confirm their identity with has a budget of their own, counted per
            //    account and shared among its sessions, so sends from anywhere
            //    else never hold up a confirmation.
            $caller = $this->sendsToOwnAddress($recipientKey);
            $recipient = Support\KeyedHash::of(
                $caller === null ? $recipientKey : 'own|' . $caller::class . '|' . $caller->getAuthIdentifier(),
            );
            $sender = $caller === null ? $address : $this->sessionKey($request, $caller);

            // 3. A send is limited per address, or one could mail everybody,
            //    and per recipient whatever address asks, or many could flood
            //    one inbox. One address gets half of a recipient's sends, of the
            //    window's and of the day's, rounded up, so it cannot keep the
            //    owner from asking. The window's share is checked before the
            //    wait and counted after it, and the day's codes are counted by
            //    the send itself, so a resend tapped too early costs neither.
            (new Support\OtpDayLimit($recipient, $sender, $daily))->enforce($request);

            return [
                Limit::perMinutes($minutes, (int) config('magic-starter.otp.max_sends_per_ip', 30))
                    ->by('otp-send-ip|' . $address),
                Limit::perMinutes($minutes, intdiv($sends + 1, 2))
                    ->by($sender . '|send|' . $recipient)
                    ->after(fn (): bool => true),
                Limit::perSecond(1, (int) config('magic-starter.otp.resend_seconds', 30))
                    ->by('otp-resend|' . $recipient),
                Limit::perMinutes($minutes, $sends)->by('otp-window|' . $recipient),
            ];
        });

        // Confirming identity with a code. The recipient is the caller's own, so
        // the guesses are counted per account, whatever address they come from.
        RateLimiter::for('magic-starter-confirm-identity', function ($request) {
            return Limit::perSecond(
                (int) config('magic-starter.otp.max_guesses', 5),
                Actions\CacheOtpVerifier::TTL_SECONDS,
            )->by((string) $request->user()?->getAuthIdentifier());
        });

        // A signed-in request that proves who is asking, by a password or a code.
        // Every such route shares the budgets. The one of the session comes first
        // and is the smaller, and the sessions another session opened share one, so
        // whoever holds a session cannot use up what the owner needs to end it.
        RateLimiter::for('magic-starter-identity-check', function ($request) {
            $social = $this->isSocialTokenRoute($request);

            // The caller the route let in is the one whose proof is checked. The
            // social token route has no guard of its own and reads the bearer.
            $caller = $social
                ? Auth::guard('sanctum')->user()
                : $request->user() ?? Auth::guard('sanctum')->user();

            // On that route only a connect proves a bearer.
            if ($caller === null || ($social && $request->input('intent') !== Social\SocialFlowStore::INTENT_CONNECT)) {
                return Limit::none();
            }

            // A profile save proves nothing unless it asks for a new address that has to be proven.
            if ($this->isProfileUpdate($request)
                && ! (Features::hasPendingEmailFeatures() && $this->changesEmail($request, $caller))
            ) {
                return Limit::none();
            }

            $limits = $this->guessLimits($request, $caller, 100);

            // A token without the required ability is refused before a proof is
            // checked, where the route asks for the ability, so there it must not
            // spend what the account has.
            $asksForAbility = $social || in_array(
                Http\Middleware\RequireTokenAbility::class,
                $request->route()?->gatherMiddleware() ?? [],
                true,
            );

            return $asksForAbility && ! Http\Middleware\RequireTokenAbility::allows($caller)
                ? array_slice($limits, 0, 2)
                : $limits;
        });

        // The code that proves a new address. One change takes `otp.max_guesses`; this bounds them over all changes.
        // A token the route refuses anyway must not spend what the account has.
        RateLimiter::for('magic-starter-pending-email', function ($request) {
            $caller = $request->user();

            if ($caller === null) {
                return Limit::none();
            }

            $limits = $this->guessLimits($request, $caller, 60);

            return Http\Middleware\RequireTokenAbility::allows($caller) ? $limits : array_slice($limits, 0, 2);
        });

        // A new email address is sent a mail and is looked up, so a profile save
        // that changes it or the phone is limited per account; any other save is
        // not. A token the route refuses anyway must not spend what the account has.
        //
        // With a pending email the new address is mailed whoever holds it. A session
        // has half of the account's changes, so no single one uses them all, and the
        // receiving address is counted last, so a request that another limit refuses
        // costs it nothing.
        RateLimiter::for('magic-starter-contact-change', function ($request) {
            $caller = $request->user();

            if ($caller === null
                || ! Http\Middleware\RequireTokenAbility::allows($caller)
                || ! $this->changesContact($request, $caller)
            ) {
                return Limit::none();
            }

            $account = $caller::class . '|' . $caller->getAuthIdentifier();
            $hourly = (int) config('magic-starter.profile.contact_changes_per_hour', 5);

            if (! Features::hasPendingEmailFeatures()) {
                return Limit::perHour($hourly)->by($account);
            }

            $limits = [
                Limit::perHour(intdiv($hourly + 1, 2))
                    ->by('session|' . $account . '|' . $this->sessionKey($request, $caller)),
                Limit::perHour((int) config('magic-starter.profile.contact_changes_per_hour_per_ip', 30))
                    ->by('ip|' . $this->addressKey($request)),
                Limit::perHour($hourly)->by('account|' . $account),
            ];

            if ($this->changesEmail($request, $caller) && trim($this->inputKey($request, 'email')) !== '') {
                $limits[] = Limit::perDay((int) config('magic-starter.profile.email_changes_per_address_per_day', 10))
                    ->by('address|' . $this->emailKey($request));
            }

            return $limits;
        });

        // The billing writes (checkout, plan change, cancel): each one talks to the payment rail. One
        // budget per caller across the three.
        RateLimiter::for('magic-starter-billing-write', function ($request) {
            return Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?: $this->addressKey($request));
        });

        // Public settings
        RateLimiter::for('magic-starter-settings', function ($request) {
            return Limit::perMinute(30)->by($this->addressKey($request));
        });

        // Public releases feed: cached server-side, so the limit only guards the cache hit.
        RateLimiter::for('magic-starter-releases', function ($request) {
            return Limit::perMinute(60)->by($this->addressKey($request));
        });

        // Public announcements. Per address and not per caller: a made-up token must not open a fresh bucket.
        RateLimiter::for('magic-starter-announcements', function ($request) {
            return Limit::perMinute(60)->by($this->addressKey($request));
        });

        // Public invitation preview: the token is the only credential, so the bound is on guessing by address.
        RateLimiter::for('magic-starter-invitation-preview', function ($request) {
            return Limit::perMinute(30)->by($this->addressKey($request));
        });

        // Email verification
        RateLimiter::for('magic-starter-email-verification', function ($request) {
            return Limit::perMinute(1)->by($request->user()?->id ?: $this->addressKey($request));
        });

        // Self-addressed push test. Bucketed on the caller and not on the IP,
        // because the recipient IS the caller: one person behind a shared egress
        // must not be able to spend the office's budget, and the same person on
        // a phone that changes network must not get a fresh allowance by moving.
        // Five a minute is a person pressing a button, not a client loop.
        RateLimiter::for('magic-starter-push-test', function ($request) {
            return Limit::perMinute(5)->by($request->user()?->getAuthIdentifier() ?: $this->addressKey($request));
        });

        // Decoding a photo costs far more than sending one. The team update carries one only sometimes.
        RateLimiter::for('magic-starter-photo', function ($request) {
            return $request->hasFile('photo')
                ? Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier())
                : Limit::none();
        });

        // Support desk, signed in: bucketed on the caller like the push test.
        // Only writing a conversation or a message is held to 6 a minute;
        // reads and seen receipts ride a looser bucket, because opening a
        // thread costs a show, a receipt and a list reread and the client
        // polls every 30 seconds.
        RateLimiter::for('magic-starter-support', function ($request) {
            $caller = $request->user()?->getAuthIdentifier() ?: $this->addressKey($request);
            $path = $request->path();

            // The help page is read, not typed into: its own bucket, so neither it nor the suggestions
            // starve the other. Matched to the end of the path, because a host's prefix may hold any word.
            if (preg_match('#(^|/)support/(article-sections|articles/[^/]+)$#', $path) === 1) {
                return Limit::perMinute(60)->by('browse|' . $caller);
            }

            // A thread of images fetches each file as it scrolls, so files ride
            // their own bucket and cannot starve the thread's own polling.
            if (str_contains($path, '/attachments/')) {
                return Limit::perMinute(120)->by('file|' . $caller);
            }

            // Article suggestions refresh as the customer types a subject, so
            // they ride their own bucket and cannot starve the thread's polling.
            if (str_ends_with($path, 'support/articles')) {
                return Limit::perMinute(60)->by('articles|' . $caller);
            }

            $writes = $request->isMethod('POST') && ! str_ends_with($path, '/seen');

            return $writes
                ? Limit::perMinute(6)->by('write|' . $caller)
                : Limit::perMinute(60)->by('read|' . $caller);
        });

        // Support desk, public. A submission is bounded per IP and per address,
        // so neither a single sender nor a botnet aimed at one inbox floods the
        // desk. That address is not folded like a sign-in's: two people whose
        // addresses differ by an accent do not share three messages a day. A
        // reply is bounded per thread; the token is hashed before it
        // becomes a cache key. Reading a thread is bounded per IP and loosely,
        // so a visitor who keeps the page open is not locked out of it.
        RateLimiter::for('magic-starter-support-public', function ($request) {
            $token = $request->route('token');

            if (! is_string($token)) {
                return [
                    Limit::perHour(3)->by('ip|' . $this->addressKey($request)),
                    Limit::perDay(3)->by('email|' . Support\KeyedHash::of(
                        mb_strtolower(trim($this->inputKey($request, 'email'))),
                    )),
                ];
            }

            if ($request->isMethod('GET')) {
                return Limit::perMinute(60)->by('read|' . $this->addressKey($request));
            }

            return Limit::perHour(10)->by('thread|' . hash('sha256', $token));
        });

        // Newsletter one-click unsubscribe. The POST is bucketed on the hashed
        // token: one-click requests arrive from a mail provider's shared egress,
        // so a tight IP bucket would let one inbox's traffic lock out every other
        // reader behind the same provider. The loose IP ceiling only stops one
        // address from spraying guessed tokens at the lookup. The page is a plain read.
        RateLimiter::for('magic-starter-newsletter-unsubscribe', function ($request) {
            return [
                Limit::perMinute(10)->by('newsletter|' . hash('sha256', (string) $request->route('token'))),
                Limit::perMinute(300)->by('newsletter-ip|' . $this->addressKey($request)),
            ];
        });

        RateLimiter::for('magic-starter-newsletter-unsubscribe-page', function ($request) {
            return Limit::perMinute(60)->by($this->addressKey($request));
        });
    }
}
