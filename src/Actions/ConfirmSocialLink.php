<?php

namespace AnilcanCakir\MagicStarter\Actions;

use AnilcanCakir\MagicStarter\Contracts\ConfirmsSocialLinks;
use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use AnilcanCakir\MagicStarter\Support\Suspensions\Suspension;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * Default action joining a confirmed identity through {@see ConnectsSocialAccounts}.
 *
 * The link proves the mailbox and the provider proved the identity for that address, so the new link counts as
 * confirmed by the owner.
 */
class ConfirmSocialLink implements ConfirmsSocialLinks
{
    public function __construct(
        protected SocialLinkConfirmations $confirmations,
        protected ConnectsSocialAccounts $connector,
    ) {}

    public function confirm(string $id, #[SensitiveParameter] string $token): Suspension|bool
    {
        $found = $this->confirmations->waiting($id, $token);
        $account = $found === null ? null : MagicStarter::userModel()::query()->find($found->user_id);

        if (! $account instanceof Model || ! $account instanceof Authenticatable) {
            return false;
        }

        try {
            $outcome = SignInStamp::guard(
                $account,
                fn (Model&Authenticatable $locked): Suspension|SocialSignInRefused|bool => $this->join($locked, $id, $token),
            );
        } catch (AuthenticationException) {
            return false;
        }

        // A refusal leaves the transaction as a value: thrown inside, it would bring the dropped row back.
        if ($outcome instanceof SocialSignInRefused) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * Read the confirmation again under the account's lock, so a second opening finds it used.
     */
    private function join(
        Model&Authenticatable $locked,
        string $id,
        #[SensitiveParameter] string $token,
    ): Suspension|SocialSignInRefused|bool {
        $confirmation = SocialLinkConfirmations::live()
            ->whereNull('confirmed_at')
            ->whereKey($id)
            ->lockForUpdate()
            ->first();

        if ($confirmation === null
            || ! SocialLinkConfirmations::isLinkOf($confirmation, $token)
            || ! SocialLinkConfirmations::stands($confirmation, $locked)
        ) {
            return false;
        }

        $suspension = Suspension::of($locked);

        if ($suspension !== null) {
            return $suspension;
        }

        try {
            $this->connector->connect(
                $locked,
                new VerifiedIdentity(
                    provider: $confirmation->provider,
                    providerUserId: $confirmation->provider_user_id,
                    email: $confirmation->email,
                    emailVerified: true,
                    tenantId: $confirmation->tenant_id,
                ),
                $confirmation->refresh_token,
                $confirmation->client_id,
                ownerConfirmed: true,
            );
        } catch (SocialSignInRefused $refusal) {
            $confirmation->delete();

            return $refusal;
        }

        $confirmation->forceFill([
            'link_hash' => null,
            'client_id' => null,
            'refresh_token' => null,
            'confirmed_at' => Carbon::now(),
        ])->save();

        return true;
    }
}
