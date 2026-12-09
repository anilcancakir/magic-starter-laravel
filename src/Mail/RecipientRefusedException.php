<?php

namespace AnilcanCakir\MagicStarter\Mail;

use RuntimeException;

/**
 * OneSignal declined a marketing mail, typically because the address unsubscribed.
 *
 * Thrown by `OneSignalTransport` only for mail marked with its `MARKETING_HEADER`,
 * when OneSignal answered the request but sent nothing. The caller should suppress
 * the recipient for marketing mail rather than retry it.
 *
 * It deliberately is not a Symfony `TransportExceptionInterface`: a failover mailer
 * catches only that type, so this exception stops the chain and reaches the caller
 * instead of handing an unsubscribed recipient to the next member (SMTP). A failed
 * request is still a `TransportException` and still fails over.
 *
 * Like every exception of the transport, the message names error keys or counts only,
 * never an address, subject or body, and chains no vendor exception.
 */
final class RecipientRefusedException extends RuntimeException {}
