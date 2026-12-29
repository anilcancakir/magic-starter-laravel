<?php

/**
 * Magic Starter API route definitions.
 *
 * Registers authentication, team management, profile, session, notification,
 * and social sign-in routes conditionally based on enabled features. All routes
 * respect the configured route prefix from `config('magic-starter.route_prefix')`.
 */

use AnilcanCakir\MagicStarter\Contracts\ReportsUsage;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Controllers\AnalyticsPreferenceController;
use AnilcanCakir\MagicStarter\Http\Controllers\AnnouncementController;
use AnilcanCakir\MagicStarter\Http\Controllers\AuthController;
use AnilcanCakir\MagicStarter\Http\Controllers\BillingController;
use AnilcanCakir\MagicStarter\Http\Controllers\ConfirmIdentityController;
use AnilcanCakir\MagicStarter\Http\Controllers\DeviceApprovalController;
use AnilcanCakir\MagicStarter\Http\Controllers\DeviceCodeController;
use AnilcanCakir\MagicStarter\Http\Controllers\EmailVerificationController;
use AnilcanCakir\MagicStarter\Http\Controllers\GuestAuthController;
use AnilcanCakir\MagicStarter\Http\Controllers\HandoffController;
use AnilcanCakir\MagicStarter\Http\Controllers\NewsletterController;
use AnilcanCakir\MagicStarter\Http\Controllers\NotificationController;
use AnilcanCakir\MagicStarter\Http\Controllers\NotificationPreferenceController;
use AnilcanCakir\MagicStarter\Http\Controllers\OtpController;
use AnilcanCakir\MagicStarter\Http\Controllers\PasswordResetController;
use AnilcanCakir\MagicStarter\Http\Controllers\PendingEmailController;
use AnilcanCakir\MagicStarter\Http\Controllers\PendingSignUpController;
use AnilcanCakir\MagicStarter\Http\Controllers\ProfileController;
use AnilcanCakir\MagicStarter\Http\Controllers\ProfilePhotoController;
use AnilcanCakir\MagicStarter\Http\Controllers\PushDeviceController;
use AnilcanCakir\MagicStarter\Http\Controllers\PushTestController;
use AnilcanCakir\MagicStarter\Http\Controllers\ReleaseController;
use AnilcanCakir\MagicStarter\Http\Controllers\SessionController;
use AnilcanCakir\MagicStarter\Http\Controllers\SettingsController;
use AnilcanCakir\MagicStarter\Http\Controllers\SocialAccountController;
use AnilcanCakir\MagicStarter\Http\Controllers\SocialExchangeController;
use AnilcanCakir\MagicStarter\Http\Controllers\SocialLinkController;
use AnilcanCakir\MagicStarter\Http\Controllers\SocialRedirectController;
use AnilcanCakir\MagicStarter\Http\Controllers\SocialTokenController;
use AnilcanCakir\MagicStarter\Http\Controllers\TeamController;
use AnilcanCakir\MagicStarter\Http\Controllers\TeamInvitationController;
use AnilcanCakir\MagicStarter\Http\Controllers\TeamMemberController;
use AnilcanCakir\MagicStarter\Http\Controllers\TeamPhotoController;
use AnilcanCakir\MagicStarter\Http\Controllers\TimezoneController;
use AnilcanCakir\MagicStarter\Http\Controllers\TwoFactorAuthenticationController;
use AnilcanCakir\MagicStarter\Http\Controllers\TwoFactorChallengeController;
use AnilcanCakir\MagicStarter\Http\Controllers\TwoFactorRecoveryCodeController;
use AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireTokenAbility;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireVerifiedEmail;
use AnilcanCakir\MagicStarter\Support\PendingSignUps;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Support\Facades\Route;

// Every route below carries the host's own middleware, and the default is none.
//
// These routes are loaded by the package's service provider rather than from
// the host's `routes/api.php`, so they join no middleware group on their own:
// Laravel's `api` group, and anything the host added beside it, simply never
// runs on them.
//
// That is invisible until something in a group is load-bearing. It was found on
// a host whose `SetApiLocale` middleware resolves the caller's language from
// their stored `users.locale`: it ran on every route the host wrote and on none
// of this package's, so a Turkish account read a Turkish interface and English
// refusals from exactly the screens this package owns.
//
// The default stays EMPTY rather than `['api']`. Every route here already
// declares the throttle it wants by name, and a host's `api` group usually
// carries `throttle:api` as well, so defaulting into it would silently halve
// the rate limit a prior release granted. The host names what it wants.
//
// Below only. The vendor webhook routes load from `webhooks.php` under their
// own gate and inherit nothing from here, because a vendor calls them rather
// than a user: there is nobody for a locale resolver or a tenant scope to
// resolve, and an auth middleware would reject the call outright.
Route::prefix((string) config('magic-starter.route_prefix', ''))
    ->middleware((array) config('magic-starter.route_middleware', []))
    ->group(function (): void {
        Route::prefix('auth')->middleware(['throttle:magic-starter-auth-login'])->group(function (): void {
            Route::post('login', [AuthController::class, 'login']);
        });

        Route::prefix('auth')->middleware(['throttle:magic-starter-auth-register'])->group(function (): void {
            Route::post('register', [AuthController::class, 'register'])
                ->middleware(Features::hasPendingSignUpFeatures() ? ['throttle:magic-starter-pending-sign-up'] : []);
        });

        // The browser-facing start of a social flow, and the app's exchange of the
        // one-time code it ends in. The provider's callback between them lives in
        // `social.php`, outside this prefix, because provider consoles pin its url.
        // A native SDK skips the browser and posts its provider's ID token instead.
        Route::prefix('auth')->middleware(['throttle:magic-starter-auth-social'])->group(function (): void {
            if (Features::hasSocialLoginFeatures()) {
                Route::get('social/{provider}/redirect', SocialRedirectController::class);
                Route::post('social/exchange', SocialExchangeController::class);
                Route::post('social/{provider}/token', SocialTokenController::class)
                    ->middleware('throttle:magic-starter-identity-check')
                    ->whereIn('provider', SocialTokenController::PROVIDERS);
            }
        });

        // The unauthenticated half of a sign-in handoff: the app trades the code a
        // signed-in session minted at `auth/handoff` (below) for a sign-in.
        Route::prefix('auth')->middleware(['throttle:magic-starter-auth-handoff-exchange'])->group(function (): void {
            if (Features::hasSignInHandoffFeatures()) {
                Route::post('handoff/exchange', [HandoffController::class, 'exchange']);
            }
        });

        // A registration that waits for its address: the handle it answered with is
        // the credential here, and the mailed link carries its own signature.
        if (Features::hasPendingSignUpFeatures()) {
            Route::prefix('auth/pending-sign-up')->group(function (): void {
                Route::middleware(['throttle:magic-starter-pending-sign-up'])->group(function (): void {
                    Route::post('resend', [PendingSignUpController::class, 'resend'])
                        ->name(PendingSignUps::RESEND_ROUTE);
                    Route::put('/', [PendingSignUpController::class, 'changeEmail']);
                });
                Route::middleware(['throttle:magic-starter-pending-sign-up-session'])->group(function (): void {
                    Route::post('session', [PendingSignUpController::class, 'session']);
                    Route::get('verify/{id}/{hash}', [PendingSignUpController::class, 'verify'])
                        ->middleware('signed:relative')
                        ->name(PendingSignUps::LINK_ROUTE);
                });
            });
        }

        // A social sign-in that waits for its mailbox owner: the handle is the device's credential, the signed
        // link with its token the owner's. Only the POST of the link joins anything.
        if (Features::hasSocialLinkConfirmationFeatures()) {
            Route::prefix('auth/social-link')->group(function (): void {
                Route::post('resend', [SocialLinkController::class, 'resend'])
                    ->middleware('throttle:magic-starter-social-link')
                    ->name('magic-starter.social-link.resend');
                Route::post('session', [SocialLinkController::class, 'session'])
                    ->middleware('throttle:magic-starter-social-link-session')
                    ->name('magic-starter.social-link.session');
                // A limit of their own: an app polling the session from the same network must not shut the link out.
                Route::middleware(['throttle:magic-starter-social-link-open'])->group(function (): void {
                    Route::get('confirm/{id}/{hash}', [SocialLinkController::class, 'show'])
                        ->middleware('signed:relative')
                        ->name(SocialLinkConfirmations::LINK_ROUTE);
                    Route::post('confirm/{id}/{hash}', [SocialLinkController::class, 'confirm'])
                        ->middleware('signed:relative')
                        ->name('magic-starter.social-link.confirm');
                });
            });
        }

        // The device's half of a device-code sign-in (RFC 8628): it asks for a
        // code, then polls until a signed-in session decides it. Nobody is signed
        // in on the device, so both limiters bucket on the address alone.
        if (Features::hasDeviceCodeFeatures()) {
            Route::prefix('auth/device')->group(function (): void {
                Route::post('code', [DeviceCodeController::class, 'issue'])
                    ->middleware(['throttle:magic-starter-device-issue']);
                Route::post('token', [DeviceCodeController::class, 'token'])
                    ->middleware(['throttle:magic-starter-device-token']);
            });
        }

        Route::prefix('auth')->middleware(['throttle:magic-starter-auth-password-reset'])->group(function (): void {
            // With a sign-up that waits the mail is deferred, and only this middleware runs deferred work: an
            // application with its own HTTP kernel may not have it globally.
            Route::post('forgot-password', [PasswordResetController::class, 'sendResetLinkEmail'])
                ->middleware(Features::hasPendingSignUpFeatures() ? [InvokeDeferredCallbacks::class] : []);
            Route::post('reset-password', [PasswordResetController::class, 'reset']);
            Route::post('reset-password/check', [PasswordResetController::class, 'check']);
        });

        Route::prefix('auth')->middleware(['throttle:magic-starter-2fa-challenge'])->group(function (): void {
            if (Features::enabled(Features::twoFactorAuthentication())) {
                Route::post('two-factor-challenge', [TwoFactorChallengeController::class, 'store']);
            }
        });

        Route::prefix('auth')->middleware(['throttle:magic-starter-guest-auth'])->group(function (): void {
            if (Features::hasGuestAuthFeatures()) {
                Route::post('guest', [GuestAuthController::class, 'login']);
            }
        });

        Route::prefix('auth')->middleware(['throttle:magic-starter-otp'])->group(function (): void {
            if (Features::hasPhoneOtpFeatures() || Features::hasEmailOtpFeatures()) {
                Route::post('otp/send', [OtpController::class, 'send']);
                Route::post('otp/verify', [OtpController::class, 'verify']);
            }
        });

        Route::middleware(['throttle:magic-starter-settings'])->get('settings', [SettingsController::class, 'index']);

        if (Features::hasTimezoneFeatures()) {
            Route::get('timezones', [TimezoneController::class, 'index']);
        }

        if (Features::hasReleaseFeatures()) {
            Route::middleware(['throttle:magic-starter-releases'])
                ->get('releases', [ReleaseController::class, 'index']);
        }

        // Public like the releases, but it reads a bearer when one is sent: the
        // audience depends on who asks, and a dead token has to answer as none.
        if (Features::hasAnnouncementFeatures()) {
            Route::middleware(['throttle:magic-starter-announcements'])
                ->get('announcements', [AnnouncementController::class, 'index']);
        }

        // What an invitation link shows before anyone signs in: the person
        // opening it may not have an account yet. The token is the credential,
        // so the limiter bounds guessing by address. Accepting stays below,
        // behind a session.
        if (Features::enabled(Features::teams())) {
            Route::middleware(['throttle:magic-starter-invitation-preview'])
                ->get('invitations/{token}', [TeamInvitationController::class, 'show']);
        }

        // To require email verification on protected routes, add the 'verified'
        // middleware: Route::middleware(['auth:sanctum', 'verified'])->group(...)
        // Your User model must implement MustVerifyEmail.
        //
        // The ability gate rides every `auth:sanctum` group and never the
        // public ones above: it reads `magic-starter.required_ability` per
        // request, does nothing while that is unset, and must not sit in
        // `route_middleware`, which also wraps login and register.
        //
        // The suspension check rides them too, and
        // `magic-starter.suspensions.open_routes` keeps routes open by name:
        // EnforceSuspension::DEFAULT_OPEN_ROUTES unless the host lists its own.
        Route::middleware([
            'auth:sanctum',
            RequireTokenAbility::class,
            EnforceSuspension::class,
        ])->group(function (): void {
            Route::prefix('auth')->group(function (): void {
                Route::post('logout', [AuthController::class, 'logout'])->name('magic-starter.auth.logout');
                Route::get('user', [AuthController::class, 'user'])->name('magic-starter.auth.user');

                // The other half of guest auth, and the only one that needs a
                // session: the caller authenticates as the TARGET account and
                // presents the guest session's own token in the body, so the
                // endpoint proves both halves by possession.
                //
                // It carries the guest-auth limiter rather than one of its own.
                // That limiter buckets on the ip plus `device_id`, and this
                // payload has no device id, so here it is ten a minute per
                // address: a claim is one call per sign-in, so a client that
                // reaches that bound is retrying rather than working.
                if (Features::hasGuestAuthFeatures()) {
                    Route::post('guest/claim', [GuestAuthController::class, 'claim'])
                        ->middleware('throttle:magic-starter-guest-auth');
                }

                if (Features::hasSignInHandoffFeatures()) {
                    Route::post('handoff', [HandoffController::class, 'issue'])
                        ->middleware('throttle:magic-starter-auth-handoff');
                }

                // The approver's half of a device-code sign-in: a signed-in
                // person looks up the code a device shows, then decides it.
                // One limiter for all three, so a guess costs the same anywhere.
                if (Features::hasDeviceCodeFeatures()) {
                    Route::prefix('device/{user_code}')
                        ->middleware('throttle:magic-starter-device-approve')
                        ->group(function (): void {
                            Route::get('/', [DeviceApprovalController::class, 'show']);
                            Route::post('approve', [DeviceApprovalController::class, 'approve']);
                            Route::post('deny', [DeviceApprovalController::class, 'deny']);
                        });
                }
            });

            if (Features::enabled(Features::teams())) {
                Route::get('teams', [TeamController::class, 'index']);
                Route::post('teams', [TeamController::class, 'store']);
                Route::get('teams/{team}', [TeamController::class, 'show']);
                Route::put('teams/{team}', [TeamController::class, 'update'])
                    ->middleware('throttle:magic-starter-photo');
                Route::delete('teams/{team}', [TeamController::class, 'destroy'])
                    ->name('magic-starter.teams.destroy');

                Route::prefix('teams/{team}')->group(function (): void {
                    if (Features::hasRestorableTeamFeatures()) {
                        Route::post('restore', [TeamController::class, 'restore']);
                    }

                    Route::get('invitations', [TeamInvitationController::class, 'index']);
                    Route::post('invitations', [TeamInvitationController::class, 'store']);
                    Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'destroy']);

                    if (Features::enabled(Features::profilePhotos())) {
                        Route::post('profile-photo', [TeamPhotoController::class, 'update'])
                            ->middleware('throttle:magic-starter-photo');
                        Route::delete('profile-photo', [TeamPhotoController::class, 'delete']);
                    }

                    Route::get('members', [TeamMemberController::class, 'index']);
                    Route::put('members/{user}', [TeamMemberController::class, 'update']);
                    Route::delete('members/{user}', [TeamMemberController::class, 'destroy'])
                        ->name('magic-starter.teams.members.destroy');
                    Route::delete('leave', [TeamMemberController::class, 'leave']);
                });

                Route::post('invitations/{token}/accept', [TeamInvitationController::class, 'accept']);
                Route::put('user/current-team', [AuthController::class, 'switchTeam'])
                    ->name('magic-starter.user.current-team');
            }

            Route::prefix('user')->group(function (): void {
                // With `pending-email` on a new address needs a proof; the second limiter counts only that save.
                Route::put('profile', [ProfileController::class, 'update'])
                    ->middleware([
                        'throttle:magic-starter-contact-change',
                        ...Features::hasPendingEmailFeatures() ? ['throttle:magic-starter-identity-check'] : [],
                    ]);

                // Without emailed codes the new address is sent a link, which `email/verify` answers.
                if (Features::hasPendingEmailFeatures() && Features::hasEmailOtpFeatures()) {
                    Route::post('pending-email/confirm', [PendingEmailController::class, 'confirm'])
                        ->middleware('throttle:magic-starter-pending-email')
                        ->name('magic-starter.user.pending-email.confirm');
                }

                Route::put('password', [ProfileController::class, 'updatePassword'])
                    ->middleware('throttle:magic-starter-identity-check');
                Route::match(['post', 'delete'], '/', [ProfileController::class, 'destroy'])
                    ->middleware('throttle:magic-starter-identity-check')
                    ->name('magic-starter.user.destroy');

                if (Features::enabled(Features::profilePhotos())) {
                    Route::post('profile-photo', [ProfilePhotoController::class, 'update'])
                        ->middleware('throttle:magic-starter-photo');
                    Route::delete('profile-photo', [ProfilePhotoController::class, 'delete']);
                }

                // Not a social route: a guest has no password either.
                Route::post('password/set', [SocialAccountController::class, 'setPassword'])
                    ->middleware(['throttle:magic-starter-auth-social', 'throttle:magic-starter-identity-check']);

                if (Features::hasPhoneOtpFeatures() || Features::hasEmailOtpFeatures()) {
                    Route::post('confirm-identity', [ConfirmIdentityController::class, 'store'])
                        ->middleware('throttle:magic-starter-confirm-identity')
                        ->name('magic-starter.user.confirm-identity');
                }

                // The profile's sign-in methods. The link ticket starts a
                // connect that finishes in the browser flow above.
                if (Features::hasSocialLoginFeatures()) {
                    Route::middleware(['throttle:magic-starter-auth-social'])->group(function (): void {
                        Route::post('social-accounts/link-ticket', [SocialAccountController::class, 'linkTicket'])
                            ->middleware('throttle:magic-starter-identity-check');
                        Route::delete('social-accounts/{provider}', [SocialAccountController::class, 'destroy']);
                    });
                }
            });

            if (Features::enabled(Features::sessions())) {
                Route::prefix('sessions')->group(function (): void {
                    Route::get('/', [SessionController::class, 'index']);

                    Route::middleware('throttle:magic-starter-identity-check')->group(function (): void {
                        Route::delete('/other', [SessionController::class, 'destroyOther']);
                        Route::delete('/{token}', [SessionController::class, 'destroy']);
                    });
                });
            }

            if (Features::enabled(Features::notifications())) {
                Route::prefix('notifications')->group(function (): void {
                    Route::get('/', [NotificationController::class, 'index']);
                    Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
                    Route::post('/{id}/read', [NotificationController::class, 'markAsRead']);
                    Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
                    Route::delete('/{id}', [NotificationController::class, 'destroy']);

                    // A push the caller sends to their OWN devices, so a person
                    // can find out whether push reaches their phone before an
                    // incident rather than during one. It takes no recipient:
                    // the target comes from the session.
                    //
                    // The limiter is REQUIRED rather than defensive. Nothing in
                    // this group inherits a throttle, and an application that
                    // registers these routes under an api prefix of its own does
                    // not necessarily call `throttleApi()` there either, so
                    // without this the one endpoint here that costs money on
                    // every call would be the one endpoint with no bound.
                    Route::post('/push-test', [PushTestController::class, 'store'])
                        ->middleware('throttle:magic-starter-push-test');
                });

                Route::prefix('notification-preferences')->group(function (): void {
                    Route::get('/', [NotificationPreferenceController::class, 'show']);
                    Route::put('/', [NotificationPreferenceController::class, 'update']);
                });
            }

            // What the caller's own device knows about whether a push can
            // reach it, and the sign-out that withdraws it. No `{user}`
            // segment on either, and that is the authorisation: rows are
            // written and released under the session's user only.
            //
            // Named under `magic-starter.` so they cannot collide with a
            // host's own `api.v1.devices.push-state`. The release is a POST
            // because the subscription id belongs in a body, not in a path
            // segment or an access log, and magic's `Http` facade sends no
            // body on a DELETE.
            //
            // Gated on `notifications` too, because that is the feature
            // `magic-starter:install` ships the `push_devices` table with
            // (`onesignal` is not installable): under `onesignal` alone the
            // first report would hit a missing table and answer 500.
            if (Features::hasOnesignalFeatures() && Features::hasNotificationFeatures()) {
                Route::post('devices/push-state', [PushDeviceController::class, 'store'])
                    ->name('magic-starter.devices.push-state');
                Route::post('devices/push-state/release', [PushDeviceController::class, 'release'])
                    ->name('magic-starter.devices.push-state.release');
            }

            if (Features::enabled(Features::twoFactorAuthentication())) {
                Route::middleware('throttle:magic-starter-identity-check')->group(function (): void {
                    // A second factor is set up beside a proven address.
                    Route::middleware(RequireVerifiedEmail::class)->group(function (): void {
                        Route::post('two-factor-authentication', [TwoFactorAuthenticationController::class, 'store']);
                        Route::post('two-factor-authentication/confirm', [TwoFactorAuthenticationController::class, 'confirm']);
                    });
                    Route::delete('two-factor-authentication', [TwoFactorAuthenticationController::class, 'destroy']);

                    Route::post('two-factor-recovery-codes/show', [TwoFactorRecoveryCodeController::class, 'index']);
                    Route::post('two-factor-recovery-codes', [TwoFactorRecoveryCodeController::class, 'store']);
                });
            }

            if (Features::hasNewsletterSubscriptionFeatures()) {
                Route::get('user/newsletter', [NewsletterController::class, 'show']);
                Route::put('user/newsletter', [NewsletterController::class, 'update']);
            }

            if (Features::hasAnalyticsPreferenceFeatures()) {
                Route::get('user/analytics', [AnalyticsPreferenceController::class, 'show']);
                Route::put('user/analytics', [AnalyticsPreferenceController::class, 'update']);
            }

            if (Features::hasBillingFeatures()) {
                Route::get('billing', [BillingController::class, 'show'])->name('magic-starter.billing.show');
                Route::get('billing/plans', [BillingController::class, 'plans']);
                Route::get('billing/invoices', [BillingController::class, 'invoices']);
                Route::get('billing/payment-method', [BillingController::class, 'paymentMethod']);
                // Asked by the client before it offers a STORE purchase: one
                // store account can fund only one subject, so a second purchase
                // would transfer the subscription rather than add one.
                Route::get('billing/store-funded-team', [BillingController::class, 'storeFundedTeam']);
                Route::get('billing/portal', [BillingController::class, 'portal'])
                    ->name('magic-starter.billing.portal');

                // The running campaign, or `{"data": null}`. Absent, so a 404,
                // while campaigns are off: the client then shows no banner.
                if (Features::hasCampaignFeatures()) {
                    Route::get('billing/campaign', [BillingController::class, 'campaign']);
                }

                // Registered ONLY when a consumer has bound the usage contract,
                // because this package cannot count what it does not know. An
                // unbound application therefore 404s here, which is an honest
                // "not wired yet"; a bound-by-default empty map would read to
                // every cap the consumer gates on it as "you have used nothing"
                // and open all of them. See the ReportsUsage docblock.
                if (app()->bound(ReportsUsage::class)) {
                    Route::get('billing/usage', [BillingController::class, 'usage']);
                }

                // The three card-rail WRITES. Registered beside the reads and
                // gated the same way, because what separates them is not the
                // route file: they are the OWNER's while the reads are open to
                // any member, and that gate lives on the policy the controller
                // asks rather than on a middleware here. They act on a tier the
                // adopter publishes, so an application that has published no
                // catalogue serves these routes and refuses every call to them,
                // which is a different fact from the route being absent.
                Route::middleware('throttle:magic-starter-billing-write')->group(function (): void {
                    Route::post('billing/checkout', [BillingController::class, 'checkout']);
                    Route::post('billing/swap', [BillingController::class, 'swap']);
                    Route::post('billing/cancel', [BillingController::class, 'cancel'])
                        ->name('magic-starter.billing.cancel');
                });
            }
        });

        if (Features::hasEmailVerificationFeatures() || Features::hasPendingEmailFeatures()) {
            // Public route — signed URL acts as authentication. The signature
            // covers the path, not the host: the mail goes out from whichever
            // host the request came in on (the staff panel resends from its own),
            // and the link is replayed against the API host.
            Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
                ->middleware('signed:relative')
                ->name('verification.verify');
        }

        if (Features::hasEmailVerificationFeatures()) {
            // Protected route — requires Sanctum authentication and is rate-limited.
            Route::middleware([
                'auth:sanctum',
                RequireTokenAbility::class,
                EnforceSuspension::class,
                'throttle:magic-starter-email-verification',
            ])->group(function (): void {
                Route::post('email/verification-notification', [EmailVerificationController::class, 'sendVerificationNotification'])
                    ->name('verification.send');
            });
        }
    });
