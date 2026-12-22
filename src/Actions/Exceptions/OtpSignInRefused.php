<?php

namespace AnilcanCakir\MagicStarter\Actions\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A right code for an address whose account must not be handed over by a code.
 *
 * The message is the translated sentence a client shows, {@see code()} the
 * stable machine code it switches on. A host's own `ResolvesOtpUsers` refuses
 * with a code and a message of its own.
 */
class OtpSignInRefused extends RuntimeException
{
    public const EMAIL_UNCONFIRMED = 'email_unconfirmed';

    /**
     * @param  string  $refusal  The snake_case code of the answer.
     * @param  string|null  $message  The translated sentence; null reads `auth.otp.<refusal>` of this package.
     */
    public function __construct(
        private readonly string $refusal = self::EMAIL_UNCONFIRMED,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message ?? (string) __('magic-starter::auth.otp.' . $refusal), 0, $previous);
    }

    /**
     * The stable snake_case code clients switch on.
     */
    public function code(): string
    {
        return $this->refusal;
    }
}
