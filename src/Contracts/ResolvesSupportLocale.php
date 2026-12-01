<?php

namespace AnilcanCakir\MagicStarter\Contracts;

use AnilcanCakir\MagicStarter\Models\SupportConversation;

/**
 * The language a host wants the support desk to write to a conversation's opener in.
 *
 * OPTIONAL, and shipped with no binding: the opener's `locale` is the account's
 * setting, which need not be the language they write their messages in, and only
 * the host knows how to read the language of a message. With nothing bound the
 * desk writes in the opener's own locale, else the application's.
 *
 * {@see \AnilcanCakir\MagicStarter\Support\SupportAi\SupportHandoff::locale()} asks
 * first, so the AI turn, its article cards, the handoff line and the proposal
 * lines all follow the answer. An answer outside `magic-starter.supported_locales`
 * is ignored, as is null. An exception is reported and read as null, so a
 * failing resolver never blocks a reply or a handoff.
 */
interface ResolvesSupportLocale
{
    /**
     * The language the desk should write to this conversation's opener in, or null to keep the default
     * (the opener's own locale, else the application's).
     */
    public function locale(SupportConversation $conversation): ?string;
}
