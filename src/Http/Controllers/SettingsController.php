<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\ClientContext;
use AnilcanCakir\MagicStarter\Support\RemoteSwitches\RemoteSwitches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

/**
 * Exposes a strictly allowlisted set of public application settings.
 *
 * This endpoint is intentionally unauthenticated — it provides the Flutter
 * client with enough context (supported locales, timezones, enabled features)
 * to bootstrap itself before a user session exists. It MUST never expose
 * internal configuration values such as frontend_url, token TTLs, model class
 * names, or server file paths.
 */
class SettingsController
{
    /**
     * Return the allowlisted public settings payload.
     *
     * With the remote switches on, the body differs per platform, build and locale. It is then
     * marked `no-store`, and `Vary` names what it depends on for a host that adds its own cache
     * headers through `route_middleware`.
     */
    public function index(Request $request): JsonResponse
    {
        if (! Features::hasRemoteSwitchFeatures()) {
            return response()->json($this->settings());
        }

        return response()
            ->json([
                ...$this->settings(),
                'switches' => app(RemoteSwitches::class)->offFor(ClientContext::fromRequest($request)),
            ])
            ->withHeaders(['Cache-Control' => 'no-store, private'])
            ->setVary([
                ClientContext::PLATFORM_HEADER,
                ClientContext::BUILD_HEADER,
                'Accept-Language',
            ]);
    }

    /**
     * The part of the payload that is the same for every caller.
     *
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'supported_locales' => Config::get('magic-starter.supported_locales', []),
            'features' => [
                'registration' => true,
                'registration_requires_name' => Features::registrationRequiresName(),
                'teams' => Features::hasTeamFeatures(),
                'social_login' => Features::hasSocialLoginFeatures(),
                'email_verification' => Features::hasEmailVerificationFeatures(),
                'guest_auth' => Features::hasGuestAuthFeatures(),
                'phone_otp' => Features::hasPhoneOtpFeatures(),
                'email_otp' => Features::hasEmailOtpFeatures(),
                'pending_email' => Features::hasPendingEmailFeatures(),
                'pending_sign_up' => Features::hasPendingSignUpFeatures(),
                'otp_registration' => Features::hasOtpRegistration(),
                'newsletter' => Features::hasNewsletterSubscriptionFeatures(),
                'extended_profile' => Features::hasExtendedProfileFeatures(),
                'two_factor_authentication' => Features::hasTwoFactorAuthenticationFeatures(),
                'sessions' => Features::hasSessionFeatures(),
                'profile_photos' => Features::hasProfilePhotoFeatures(),
                'notifications' => Features::hasNotificationFeatures(),
                'timezones' => Features::hasTimezoneFeatures(),
                'releases' => Features::hasReleaseFeatures(),
                'announcements' => Features::hasAnnouncementFeatures(),
                'immediate_account_deletion' => Features::allowsImmediateAccountDeletion(),
            ],
            'auth' => [
                'email' => Features::emailIdentity(),
                'phone' => Features::phoneIdentity(),
            ],
            'defaults' => [
                'locale' => Config::get('magic-starter.defaults.locale', 'en'),
                'timezone' => Config::get('magic-starter.defaults.timezone', 'UTC'),
            ],
        ];
    }
}
