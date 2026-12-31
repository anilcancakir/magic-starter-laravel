<?php

namespace AnilcanCakir\MagicStarter;

use Illuminate\Support\Facades\Config;

/**
 * Feature toggle registry for Magic Starter capabilities.
 */
class Features
{
    /**
     * Enable the teams feature.
     */
    public static function teams(): string
    {
        return 'teams';
    }

    /**
     * Enable the restorable team delete: deleting a team hides it for a window in which its owner can restore it.
     */
    public static function restorableTeams(): string
    {
        return 'restorable-teams';
    }

    /**
     * Enable the profile photos feature.
     */
    public static function profilePhotos(): string
    {
        return 'profile-photos';
    }

    /**
     * Enable the session management feature.
     */
    public static function sessions(): string
    {
        return 'sessions';
    }

    /**
     * Enable the social login feature.
     */
    public static function socialLogin(): string
    {
        return 'social-login';
    }

    /**
     * Enable the sign-in handoff: a signed-in session mints a one-time code another origin trades for a sign-in.
     */
    public static function signInHandoff(): string
    {
        return 'sign-in-handoff';
    }

    /**
     * Enable the device-code sign-in: a device without a keyboard shows a code a signed-in session approves.
     */
    public static function deviceCode(): string
    {
        return 'device-code';
    }

    /**
     * Enable the newsletter subscription feature.
     */
    public static function newsletterSubscription(): string
    {
        return 'newsletter-subscription';
    }

    /**
     * Enable the analytics preference feature: an account-level opt-out from usage analytics.
     */
    public static function analyticsPreference(): string
    {
        return 'analytics-preference';
    }

    /**
     * Enable the extended profile feature (phone, timezone, language, locale).
     */
    public static function extendedProfile(): string
    {
        return 'extended-profile';
    }

    /**
     * Enable the notification preferences feature.
     */
    public static function notifications(): string
    {
        return 'notifications';
    }

    /**
     * Enable the OneSignal push notification feature.
     */
    public static function onesignal(): string
    {
        return 'onesignal';
    }

    /**
     * Enable the two-factor authentication feature.
     */
    public static function twoFactorAuthentication(): string
    {
        return 'two-factor-authentication';
    }

    /**
     * Enable the email verification feature.
     */
    public static function emailVerification(): string
    {
        return 'email-verification';
    }

    /**
     * Enable the pending email feature: a new address waits until it is proven, and a password change ends the other
     * sessions.
     */
    public static function pendingEmail(): string
    {
        return 'pending-email';
    }

    /**
     * A registration with an email address opens no session until the address is proven, and answers alike whether
     * or not an account holds it.
     */
    public static function pendingSignUp(): string
    {
        return 'pending-sign-up';
    }

    /**
     * A verified provider identity meeting an account that verified the address and cannot be claimed is mailed a
     * link that joins the two, instead of being refused. Needs `social-login`.
     */
    public static function socialLinkConfirmation(): string
    {
        return 'social-link-confirmation';
    }

    /**
     * Enable the guest authentication feature.
     */
    public static function guestAuth(): string
    {
        return 'guest-auth';
    }

    /**
     * Enable the phone OTP feature.
     */
    public static function phoneOtp(): string
    {
        return 'phone-otp';
    }

    /**
     * Enable the email OTP feature: sign-in with a one-time code mailed to the address.
     */
    public static function emailOtp(): string
    {
        return 'email-otp';
    }

    /**
     * Enable the timezones feature.
     */
    public static function timezones(): string
    {
        return 'timezones';
    }

    /**
     * Enable the billing entitlement feature.
     */
    public static function billing(): string
    {
        return 'billing';
    }

    /**
     * Enable the audit trail feature.
     */
    public static function audit(): string
    {
        return 'audit';
    }

    /**
     * Enable the support desk feature.
     */
    public static function support(): string
    {
        return 'support';
    }

    /**
     * Enable the customer satisfaction rating of a resolved support conversation.
     */
    public static function supportCsat(): string
    {
        return 'support-csat';
    }

    /**
     * Enable the in-app 0-10 feedback card.
     */
    public static function supportFeedback(): string
    {
        return 'support-feedback';
    }

    /**
     * Enable subscription change proposals the AI desk records in a support conversation and staff approve.
     */
    public static function supportProposals(): string
    {
        return 'support-proposals';
    }

    /**
     * Enable image and PDF attachments on support messages.
     */
    public static function supportAttachments(): string
    {
        return 'support-attachments';
    }

    /**
     * Enable the client info a support conversation carries.
     */
    public static function supportClientContext(): string
    {
        return 'support-client-context';
    }

    /**
     * Enable the release notes clients read from the public releases endpoint.
     */
    public static function releases(): string
    {
        return 'releases';
    }

    /**
     * Enable the AI run log: every model call a host app records, with its usage, cost and attempts.
     */
    public static function aiRuns(): string
    {
        return 'ai-runs';
    }

    /**
     * Enable the AI prompt overrides: staff tune a registered prompt's body from the admin panel.
     */
    public static function aiPrompts(): string
    {
        return 'ai-prompts';
    }

    /**
     * Enable the AI model settings: staff choose a registered task's model, fallback and limits.
     */
    public static function aiModels(): string
    {
        return 'ai-models';
    }

    /**
     * Enable the AI tasks: one admin page for each registered task, with its limits, schedule and runs.
     */
    public static function aiTasks(): string
    {
        return 'ai-tasks';
    }

    /**
     * Enable the remote switches: staff turn a registered capability off, and the server refuses its routes.
     */
    public static function remoteSwitches(): string
    {
        return 'remote-switches';
    }

    /**
     * Enable account suspensions: staff suspend an account for a reason, and the server refuses its signed-in routes.
     */
    public static function suspensions(): string
    {
        return 'suspensions';
    }

    /**
     * Enable campaigns: staff-managed, time-boxed Stripe promotion codes on catalogue products.
     */
    public static function campaigns(): string
    {
        return 'campaigns';
    }

    /**
     * Enable announcements: time-boxed notices staff show the app's users per locale and audience.
     */
    public static function announcements(): string
    {
        return 'announcements';
    }

    /**
     * Determine whether the given feature is enabled.
     */
    public static function enabled(string $feature): bool
    {
        return in_array($feature, Config::get('magic-starter.features', []), true);
    }

    /**
     * Determine whether the teams feature is enabled.
     */
    public static function hasTeamFeatures(): bool
    {
        return static::enabled(static::teams());
    }

    /**
     * Determine whether the restorable team delete is enabled.
     */
    public static function hasRestorableTeamFeatures(): bool
    {
        return static::enabled(static::restorableTeams());
    }

    /**
     * Determine whether the profile photos feature is enabled.
     */
    public static function hasProfilePhotoFeatures(): bool
    {
        return static::enabled(static::profilePhotos());
    }

    /**
     * Determine whether the session management feature is enabled.
     */
    public static function hasSessionFeatures(): bool
    {
        return static::enabled(static::sessions());
    }

    /**
     * Determine whether the social login feature is enabled.
     */
    public static function hasSocialLoginFeatures(): bool
    {
        return static::enabled(static::socialLogin());
    }

    /**
     * Determine whether the sign-in handoff is enabled.
     */
    public static function hasSignInHandoffFeatures(): bool
    {
        return static::enabled(static::signInHandoff());
    }

    /**
     * Determine whether the device-code sign-in is enabled.
     */
    public static function hasDeviceCodeFeatures(): bool
    {
        return static::enabled(static::deviceCode());
    }

    /**
     * Determine whether the newsletter subscription feature is enabled.
     */
    public static function hasNewsletterSubscriptionFeatures(): bool
    {
        return static::enabled(static::newsletterSubscription());
    }

    /**
     * Determine whether the analytics preference feature is enabled.
     */
    public static function hasAnalyticsPreferenceFeatures(): bool
    {
        return static::enabled(static::analyticsPreference());
    }

    /**
     * Determine whether the extended profile feature is enabled.
     */
    public static function hasExtendedProfileFeatures(): bool
    {
        return static::enabled(static::extendedProfile());
    }

    /**
     * Determine whether the notification preferences feature is enabled.
     */
    public static function hasNotificationFeatures(): bool
    {
        return static::enabled(static::notifications());
    }

    /**
     * Determine whether the OneSignal push notification feature is enabled.
     */
    public static function hasOnesignalFeatures(): bool
    {
        return static::enabled(static::onesignal());
    }

    /**
     * Determine whether the two-factor authentication feature is enabled.
     */
    public static function hasTwoFactorAuthenticationFeatures(): bool
    {
        return static::enabled(static::twoFactorAuthentication());
    }

    /**
     * Determine whether the email verification feature is enabled.
     */
    public static function hasEmailVerificationFeatures(): bool
    {
        return static::enabled(static::emailVerification());
    }

    /**
     * Determine whether the pending email feature is enabled.
     */
    public static function hasPendingEmailFeatures(): bool
    {
        return static::enabled(static::pendingEmail());
    }

    /**
     * Determine if a registration waits for its address to be proven.
     */
    public static function hasPendingSignUpFeatures(): bool
    {
        return static::enabled(static::pendingSignUp());
    }

    /**
     * Determine if a held address can be linked by a mailed confirmation; only with social login.
     */
    public static function hasSocialLinkConfirmationFeatures(): bool
    {
        return static::enabled(static::socialLinkConfirmation()) && static::hasSocialLoginFeatures();
    }

    /**
     * Determine whether the guest authentication feature is enabled.
     */
    public static function hasGuestAuthFeatures(): bool
    {
        return static::enabled(static::guestAuth());
    }

    /**
     * Determine whether the phone OTP feature is enabled.
     */
    public static function hasPhoneOtpFeatures(): bool
    {
        return static::enabled(static::phoneOtp());
    }

    /**
     * Determine whether the email OTP feature is enabled.
     */
    public static function hasEmailOtpFeatures(): bool
    {
        return static::enabled(static::emailOtp());
    }

    /**
     * Determine whether a verified code for an unknown recipient creates an account.
     *
     * `otp.registration` alone turns nothing on: without a code channel there is no code to verify.
     */
    public static function hasOtpRegistration(): bool
    {
        return (static::hasPhoneOtpFeatures() || static::hasEmailOtpFeatures())
            && (bool) Config::get('magic-starter.otp.registration', false);
    }

    /**
     * Determine whether `POST auth/register` refuses a request without a name.
     */
    public static function registrationRequiresName(): bool
    {
        return (bool) Config::get('magic-starter.registration.requires_name', true);
    }

    /**
     * Determine whether `DELETE user` accepts `immediately`.
     *
     * True when the key is absent: a config file published before it existed
     * replaces the whole `account_deletion` array. A string such as `'false'`
     * written into a published file reads as off.
     */
    public static function allowsImmediateAccountDeletion(): bool
    {
        return filter_var(
            Config::get('magic-starter.account_deletion.allow_immediate', true),
            FILTER_VALIDATE_BOOL,
        );
    }

    /**
     * Determine whether the timezones feature is enabled.
     */
    public static function hasTimezoneFeatures(): bool
    {
        return static::enabled(static::timezones());
    }

    /**
     * Enable local trials and earned plan months. Needs billing.
     */
    public static function planTime(): string
    {
        return 'plan-time';
    }

    /**
     * Determine whether local trials and earned months are enabled.
     */
    public static function hasPlanTimeFeatures(): bool
    {
        return static::enabled(static::planTime()) && static::hasBillingFeatures();
    }

    /**
     * Determine whether the billing entitlement feature is enabled.
     */
    public static function hasBillingFeatures(): bool
    {
        return static::enabled(static::billing());
    }

    /**
     * Keep the package's own record of sales and refunds. Needs billing.
     */
    public static function salesRecord(): string
    {
        return 'sales-record';
    }

    /**
     * Determine whether the sales record is kept.
     */
    public static function hasSalesRecordFeatures(): bool
    {
        return static::enabled(static::salesRecord()) && static::hasBillingFeatures();
    }

    /**
     * Determine whether the audit trail feature is enabled.
     */
    public static function hasAuditFeatures(): bool
    {
        return static::enabled(static::audit());
    }

    /**
     * Determine whether the support desk feature is enabled.
     */
    public static function hasSupportFeatures(): bool
    {
        return static::enabled(static::support());
    }

    /**
     * Determine whether the support satisfaction rating is enabled.
     */
    public static function hasSupportCsatFeatures(): bool
    {
        return static::enabled(static::supportCsat());
    }

    /**
     * Determine whether the in-app feedback card is enabled.
     */
    public static function hasSupportFeedbackFeatures(): bool
    {
        return static::enabled(static::supportFeedback());
    }

    /**
     * Determine whether support proposals are enabled.
     *
     * Needs the support desk to host them and billing to supply the owner gate (`manageBilling`) that decides who
     * may ask for one, so listing the flag alone turns nothing on.
     */
    public static function hasSupportProposalFeatures(): bool
    {
        return static::enabled(static::supportProposals())
            && static::hasSupportFeatures()
            && static::hasBillingFeatures();
    }

    /**
     * Determine whether support attachments are enabled.
     */
    public static function hasSupportAttachmentsFeatures(): bool
    {
        return static::enabled(static::supportAttachments());
    }

    /**
     * Determine whether the support client context is enabled.
     */
    public static function hasSupportClientContextFeatures(): bool
    {
        return static::enabled(static::supportClientContext());
    }

    /**
     * Determine whether the release notes feature is enabled.
     */
    public static function hasReleaseFeatures(): bool
    {
        return static::enabled(static::releases());
    }

    /**
     * Determine whether the AI run log feature is enabled.
     */
    public static function hasAiRunFeatures(): bool
    {
        return static::enabled(static::aiRuns());
    }

    /**
     * Determine whether the AI prompt overrides feature is enabled.
     */
    public static function hasAiPromptFeatures(): bool
    {
        return static::enabled(static::aiPrompts());
    }

    /**
     * Determine whether the AI model settings feature is enabled.
     */
    public static function hasAiModelFeatures(): bool
    {
        return static::enabled(static::aiModels());
    }

    /**
     * Determine whether the AI tasks feature is enabled.
     */
    public static function hasAiTaskFeatures(): bool
    {
        return static::enabled(static::aiTasks());
    }

    /**
     * Determine whether the remote switches feature is enabled.
     */
    public static function hasRemoteSwitchFeatures(): bool
    {
        return static::enabled(static::remoteSwitches());
    }

    /**
     * Determine whether the account suspensions feature is enabled.
     */
    public static function hasSuspensionFeatures(): bool
    {
        return static::enabled(static::suspensions());
    }

    /**
     * Determine whether the campaigns feature is enabled.
     */
    public static function hasCampaignFeatures(): bool
    {
        return static::enabled(static::campaigns());
    }

    /**
     * Determine whether the announcements feature is enabled.
     */
    public static function hasAnnouncementFeatures(): bool
    {
        return static::enabled(static::announcements());
    }

    /**
     * Determine whether email identity is enabled in config.
     */
    public static function emailIdentity(): bool
    {
        return Config::get('magic-starter.auth.email', true);
    }

    /**
     * Determine whether phone identity is enabled in config.
     */
    public static function phoneIdentity(): bool
    {
        return Config::get('magic-starter.auth.phone', false);
    }

    /**
     * Determine whether a phone number signs an account in, by password or by a one-time code.
     *
     * One number must then belong to one account: the sign-in looks its account up by it.
     */
    public static function phoneSignsIn(): bool
    {
        return static::phoneIdentity() || static::hasPhoneOtpFeatures();
    }

    /**
     * Determine whether timezones or extended profile feature is enabled.
     */
    public static function hasTimezoneOrExtendedProfileFeatures(): bool
    {
        return static::hasTimezoneFeatures() || static::hasExtendedProfileFeatures();
    }
}
