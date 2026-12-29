<?php

namespace AnilcanCakir\MagicStarter\Social;

use AnilcanCakir\MagicStarter\Models\SocialLinkConfirmation;
use SensitiveParameter;

/**
 * The address has an account, and its owner was asked by mail to confirm the identity.
 *
 * A refusal like the others, so a caller that knows nothing of the confirmation still answers it with its code.
 */
final class SocialLinkConfirmationRequired extends SocialSignInRefused
{
    public const CODE = 'social_link_confirmation_required';

    /**
     * @param  string  $handle  What the device that signed in redeems for its session; never put in a url.
     */
    public function __construct(
        public readonly SocialLinkConfirmation $confirmation,
        #[SensitiveParameter]
        public readonly string $handle,
    ) {
        parent::__construct(self::CODE);
    }
}
