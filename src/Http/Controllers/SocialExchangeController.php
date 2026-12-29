<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\ConnectsSocialAccounts;
use AnilcanCakir\MagicStarter\Events\UserRegisteredFromProvider;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AnswersSocialLinks;
use AnilcanCakir\MagicStarter\Http\Controllers\Concerns\AuthenticatesUsers;
use AnilcanCakir\MagicStarter\Http\Middleware\EnforceSuspension;
use AnilcanCakir\MagicStarter\Http\Middleware\RequireTokenAbility;
use AnilcanCakir\MagicStarter\Http\Requests\SocialExchangeRequest;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Social\SocialFlowStore;
use AnilcanCakir\MagicStarter\Social\SocialSignInRefused;
use AnilcanCakir\MagicStarter\Social\VerifiedIdentity;
use AnilcanCakir\MagicStarter\Support\SignInStamp;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;

/**
 * Redeems a social flow's one-time code for what the flow concluded.
 *
 * The code is spent first and answers only to the verifier behind the
 * challenge the flow started with. A sign-in then gets a token, or a 2FA
 * challenge when the account confirmed one. A connect and a confirm need the
 * caller's bearer, read here rather than through middleware because a sign-in
 * on the same route has none: a connect links the staged identity to the
 * ticket's user only for that user's bearer, and a confirm proves the bearer
 * controls an identity already linked to them.
 */
class SocialExchangeController
{
    use AnswersSocialLinks;
    use AuthenticatesUsers;

    /**
     * Exchange the code for a token, a link, or a step-up confirmation.
     */
    public function __invoke(SocialExchangeRequest $request): JsonResponse
    {
        $outcome = app(SocialFlowStore::class)->pullCode(
            (string) $request->validated('code'),
            (string) $request->validated('code_verifier'),
        );

        if ($outcome === null) {
            return $this->socialRefusal('flow_expired', 422);
        }

        if ($outcome['intent'] === SocialFlowStore::INTENT_LINK_CONFIRMATION) {
            $waiting = app(SocialLinkConfirmations::class)->handOver((string) $outcome['confirmation_id']);

            return $waiting === null
                ? $this->socialRefusal('flow_expired', 422)
                : $this->socialLinkRequired(...$waiting);
        }

        if ($outcome['intent'] === SocialFlowStore::INTENT_SIGNIN) {
            $user = MagicStarter::userModel()::query()->find($outcome['user_id']);

            // The account may have been deleted since the callback, or claimed by its mailbox owner.
            if ($user === null || ! SignInStamp::matches($user, $outcome['stamp'])) {
                return $this->socialRefusal('flow_expired', 422);
            }

            $registeredWith = $outcome['registered_with'];

            if ($registeredWith !== null) {
                // Reported, not propagated: the account exists and the code is spent.
                rescue(
                    static fn () => event(new UserRegisteredFromProvider($user, $registeredWith, $request)),
                    report: true,
                );
            }

            try {
                return $this->signInResponse($user, $request);
            } catch (AuthenticationException) {
                return $this->socialRefusal('flow_expired', 422);
            }
        }

        $bearer = RequireTokenAbility::bearer();
        $identity = $outcome['identity'];

        if ($bearer === null || $identity === null) {
            return $this->unauthenticated();
        }

        if ($outcome['intent'] !== SocialFlowStore::INTENT_CONNECT) {
            return $this->confirmSocialIdentity($bearer, $identity);
        }

        return EnforceSuspension::refusalFor($bearer) ?? $this->connect($bearer, $identity, $outcome);
    }

    /**
     * Link the staged identity to the ticket's user, when that user is the caller.
     *
     * @param  array{intent: string, user_id: string|null, identity: VerifiedIdentity|null, refresh_token: string|null, client_id: string|null}  $outcome
     */
    private function connect(Authenticatable $bearer, VerifiedIdentity $identity, array $outcome): JsonResponse
    {
        if ((string) $bearer->getAuthIdentifier() !== $outcome['user_id']) {
            return $this->unauthenticated();
        }

        try {
            $account = app(ConnectsSocialAccounts::class)->connect(
                $bearer,
                $identity,
                $outcome['refresh_token'],
                $outcome['client_id'],
            );
        } catch (SocialSignInRefused $refusal) {
            return $this->socialRefusal($refusal->code(), 409);
        } catch (AuthenticationException) {
            return $this->unauthenticated();
        }

        return response()->json([
            'data' => [
                'provider' => $account->getAttribute('provider'),
                'email' => $account->getAttribute('email_at_link'),
            ],
        ]);
    }
}
