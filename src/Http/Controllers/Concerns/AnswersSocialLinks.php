<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers\Concerns;

use AnilcanCakir\MagicStarter\Models\SocialLinkConfirmation;
use AnilcanCakir\MagicStarter\Support\SocialLinkConfirmations;
use Illuminate\Http\JsonResponse;
use SensitiveParameter;

/**
 * The one shape of a waiting social link, for the native sign-in, the browser exchange and a resend.
 */
trait AnswersSocialLinks
{
    /**
     * @param  array<string, string>  $body  `message`, and `code` when the answer refuses.
     */
    private function socialLinkWaiting(
        SocialLinkConfirmation $confirmation,
        #[SensitiveParameter] string $handle,
        array $body,
        int $status,
    ): JsonResponse {
        return response()->json([
            ...$body,
            'data' => [
                'handle' => $handle,
                'email' => $confirmation->email,
                'expires_at' => $confirmation->expires_at->toJSON(),
                'retry_after' => app(SocialLinkConfirmations::class)->retryAfter($confirmation),
            ],
        ], $status);
    }

    /**
     * The 409 a sign-in answers with when the address has an account and its owner was mailed.
     */
    private function socialLinkRequired(
        SocialLinkConfirmation $confirmation,
        #[SensitiveParameter] string $handle,
    ): JsonResponse {
        return $this->socialLinkWaiting($confirmation, $handle, [
            'message' => (string) __('magic-starter::social.social_link_confirmation_required'),
            'code' => 'social_link_confirmation_required',
        ], 409);
    }
}
