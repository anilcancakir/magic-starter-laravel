<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Actions\Concerns\PromotesGuests;
use AnilcanCakir\MagicStarter\Contracts\CompletesPendingSignUps;
use AnilcanCakir\MagicStarter\Contracts\RevokesApiTokens;
use AnilcanCakir\MagicStarter\Enums\DeviceCodeStatus;
use AnilcanCakir\MagicStarter\Features;
use AnilcanCakir\MagicStarter\Http\Requests\CheckResetTokenRequest;
use AnilcanCakir\MagicStarter\Http\Requests\ForgotPasswordRequest;
use AnilcanCakir\MagicStarter\Http\Requests\ResetPasswordRequest;
use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Social\UnconfirmedLinks;
use AnilcanCakir\MagicStarter\Support\PendingEmail;
use AnilcanCakir\MagicStarter\Support\PendingSignUps;
use AnilcanCakir\MagicStarter\Support\ResetTokenCheck;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Handles password reset link delivery, the check of its token and password reset.
 */
class PasswordResetController
{
    use PromotesGuests;

    /**
     * Send a password reset link to the given user.
     *
     * Always returns 200 OK regardless of whether the email exists,
     * to prevent user enumeration attacks.
     */
    public function sendResetLinkEmail(ForgotPasswordRequest $request): JsonResponse
    {
        // With a sign-up that waits, the answer must not take longer for one address than another.
        if (Features::hasPendingSignUpFeatures()) {
            $credentials = $request->validated();

            defer(fn () => app(PendingSignUps::class)->sendResetLink($credentials));
        } else {
            Password::sendResetLink($request->validated());
        }

        // Always return 200 with a generic message to prevent email enumeration.
        return response()->json([
            'data' => null,
            'message' => __('magic-starter::auth.password.reset_link_sent'),
        ]);
    }

    /**
     * Tell whether a reset token is still good, without consuming it.
     *
     * An unknown address answers exactly as a wrong, expired or used token
     * does, to prevent user enumeration attacks.
     */
    public function check(
        CheckResetTokenRequest $request,
        ResetTokenCheck $check,
        PendingSignUps $signUps,
    ): JsonResponse|Response {
        $input = $request->validated();
        $passes = $check->passes($input)
            || (Features::hasPendingSignUpFeatures()
                && $signUps->findByReset($input['email'], $input['token']) !== null);

        return $passes ? response()->noContent() : $this->refusal();
    }

    /**
     * Reset the user's password.
     *
     * A completed reset proves control of the mailbox, so it signs every device
     * out and severs the provider links that mailbox's owner never confirmed:
     * on an account whose address was never proven, every link. A guest that
     * gained the address becomes a registered account. With `pending-email` on
     * it also drops a pending email change.
     *
     * Every refusal is the one the check gives, whatever the broker calls it.
     */
    public function reset(ResetPasswordRequest $request, UnconfirmedLinks $unconfirmedLinks): JsonResponse
    {
        // The broker sees only a good token: it hashes for some refusals and not for others.
        if (! app(ResetTokenCheck::class)->passes($request->safe(['token', 'email']))) {
            return $this->completeSignUp($request) ?? $this->refusal();
        }

        try {
            $status = Password::reset(
                $request->validated(),
                function (mixed $user, string $password) use ($unconfirmedLinks): void {
                    $hash = Hash::make($password);

                    $severed = SignInStamp::guard($user, function (
                        Model $locked,
                    ) use ($user, $hash, $unconfirmedLinks): Collection {
                        // Read off the column: the package's `hasVerifiedEmail()` answers yes for every guest.
                        $isUnproven = $user instanceof MustVerifyEmail
                            && $locked->getAttribute('email_verified_at') === null;

                        // A pending change started since the broker loaded the user has to be seen to be dropped.
                        if (Features::hasPendingEmailFeatures()) {
                            $user->setRawAttributes($locked->getAttributes(), sync: true);
                            PendingEmail::clear($user);
                        }

                        $user->forceFill([
                            'password' => $hash,
                        ])->setRememberToken(Str::random(60));

                        // On an account nobody proved, the mailbox owner adds the number that signs in.
                        if (Features::hasPhoneOtpFeatures() && $isUnproven) {
                            $user->forceFill(['phone' => null]);
                        }

                        $user->save();

                        if ($user instanceof Authenticatable) {
                            $this->promoteQualifyingGuest($user);
                        }

                        // An approval nobody polled yet would still sign its device in.
                        if (Features::hasDeviceCodeFeatures()) {
                            DeviceCode::query()
                                ->where('user_id', $user->getKey())
                                ->where('status', DeviceCodeStatus::APPROVED)
                                ->delete();
                        }

                        if (! $user instanceof Authenticatable) {
                            return new Collection;
                        }

                        $links = $unconfirmedLinks->detach($user, withConfirmed: $isUnproven);

                        if (method_exists($user, 'tokens')) {
                            app(RevokesApiTokens::class)->revoke($user);
                        }

                        return $links;
                    });

                    $unconfirmedLinks->revokeGrants($severed);

                    event(new PasswordReset($user));
                },
            );
        } catch (AuthenticationException) {
            // The account was claimed or reset since the link was checked, so the link is spent.
            $status = Password::INVALID_TOKEN;
        }

        if ($status !== Password::PASSWORD_RESET) {
            return $this->refusal();
        }

        // Sign-ups still waiting for this address end as they would had it none: the handle tells nothing apart.
        if (Features::hasPendingSignUpFeatures()) {
            app(PendingSignUps::class)->end((string) $request->validated('email'));
        }

        return response()->json(['data' => null, 'message' => __($status)]);
    }

    /**
     * A reset asked for an address that has only a pending sign-up completes it, and answers as any reset does.
     */
    private function completeSignUp(ResetPasswordRequest $request): ?JsonResponse
    {
        $completed = Features::hasPendingSignUpFeatures() && app(CompletesPendingSignUps::class)->byReset(
            (string) $request->validated('email'),
            (string) $request->validated('token'),
            (string) $request->validated('password'),
        );

        return $completed
            ? response()->json(['data' => null, 'message' => __(Password::PASSWORD_RESET)])
            : null;
    }

    /**
     * The one answer for a token that does not reset the address's password.
     */
    private function refusal(): JsonResponse
    {
        return response()->json([
            'data' => null,
            'message' => __(Password::INVALID_TOKEN),
        ], 422);
    }
}
