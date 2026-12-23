<?php

namespace AnilcanCakir\MagicStarter\Support\SupportAi\Tools;

use AnilcanCakir\MagicStarter\Contracts\ResolvesSupportArticlePlaceholders;
use Illuminate\Contracts\Config\Repository;

/**
 * The door knowledge-base articles walk through on their way into a tool
 * result the model reads.
 *
 * Not {@see UntrustedText}: that one labels customer-authored data and caps
 * every string at 500 characters, while an article is staff-authored and its
 * body is the answer itself. The result has the same shape, a provenance line
 * followed by JSON, so a string stays bounded by its quotes.
 *
 * The Markdown is reduced to text in a fixed order:
 *
 * 0. The host's placeholder values filled in, when it binds
 *    {@see ResolvesSupportArticlePlaceholders}, so a value is reduced too.
 * 1. `mb_scrub`, so no `/u` pattern below returns null on invalid bytes, and
 *    invisible format characters removed.
 * 2. An image becomes its alt text and a link its label: the model reads what
 *    a picture shows but never the url behind it. A reference definition
 *    (`[faq]: https://...`) is dropped and an HTML `<img>` keeps its alt.
 * 3. An autolink and any remaining url become `[link]`, then every HTML tag
 *    is stripped; a `<` that opens no tag stays.
 * 4. Heading, emphasis and code markers go, the words stay.
 * 5. Control characters become spaces, newline excepted, and blank-line runs
 *    collapse, so the body keeps its paragraphs.
 * 6. The cap, in characters, with the trailing `…` inside it.
 */
final class SupportArticleText
{
    /** Cap on a search result's excerpt. */
    public const LINE_MAX_LENGTH = 240;

    /** Cap on a question: the 255 characters the panel accepts, with room for the placeholder values in it. */
    public const QUESTION_MAX_LENGTH = 300;

    /** Cap on an article body, long enough for any article written as an answer. */
    public const BODY_MAX_LENGTH = 4000;

    /** Cap on a body handed out as Markdown, which bounds the answer and is far above any real article. */
    public const MARKDOWN_MAX_LENGTH = 50000;

    /**
     * A comment, or a tag whose quoted attributes may hold a `>`; only `<` before a letter, `/` or `!` opens
     * one, so "under <5 kg" keeps its words, which `strip_tags()` drops.
     */
    private const HTML_TAG = '~<!--.*?-->|<[a-z/!](?:[^"\'>]++|"[^"]*"|\'[^\']*\')*+>|<[a-z/!][^>]*>~isu';

    private const LINK_MARKER = '[link]';

    private const ELLIPSIS = '…';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly Repository $config,
        private readonly ?ResolvesSupportArticlePlaceholders $placeholders = null,
    ) {}

    /**
     * An article's question as one line of plain text.
     *
     * @param  string|null  $locale  The language the article is read in; the app's when null.
     */
    public function question(string $question, ?string $locale = null): string
    {
        return $this->cap($this->oneLine($question, $locale), self::QUESTION_MAX_LENGTH);
    }

    /**
     * A body's excerpt for a search result, as one line of plain text.
     *
     * @param  string|null  $locale  The language the article is read in; the app's when null.
     */
    public function line(string $markdown, ?string $locale = null): string
    {
        return $this->cap($this->oneLine($markdown, $locale), self::LINE_MAX_LENGTH);
    }

    /**
     * The article's body as plain text that keeps its paragraphs.
     *
     * @param  string|null  $locale  The language the article is read in; the app's when null.
     */
    public function body(string $markdown, ?string $locale = null): string
    {
        return $this->cap($this->plain($markdown, $locale), self::BODY_MAX_LENGTH);
    }

    /**
     * The Markdown with the host's placeholder values filled in, and otherwise as staff wrote it.
     *
     * @param  string|null  $locale  The language the article is read in; the app's when null.
     */
    public function filled(string $markdown, ?string $locale = null): string
    {
        return $this->placeholders?->resolve($markdown, $locale ?? app()->getLocale()) ?? $markdown;
    }

    /**
     * An article's body handed out as Markdown: valid bytes, held to the cap.
     *
     * A cut falls on the last line break before the cap, so it never halves an image or a link; only a body
     * without any line break is cut inside its line.
     *
     * Links, images and any HTML in it stay, so this is for a reader that renders Markdown, never for the model.
     */
    public function markdown(string $markdown): string
    {
        $markdown = mb_scrub($markdown, 'UTF-8');

        if (mb_strlen($markdown) <= self::MARKDOWN_MAX_LENGTH) {
            return $markdown;
        }

        $break = mb_strrpos(mb_substr($markdown, 0, self::MARKDOWN_MAX_LENGTH - 1), "\n");

        return $break === false
            ? $this->cap($markdown, self::MARKDOWN_MAX_LENGTH)
            : mb_substr($markdown, 0, $break + 1) . self::ELLIPSIS;
    }

    /**
     * The payload as a provenance line naming the app and a JSON document.
     *
     * Pass only text already reduced by {@see self::question()}, {@see self::line()} or {@see self::body()}.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function render(array $payload): string
    {
        $app = (string) $this->config->get('app.name');
        $app = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $app));

        return ($app === '' ? 'Knowledge-base article' : "{$app} knowledge-base article") . ', staff-authored.'
            . "\n"
            . json_encode($payload, self::JSON_FLAGS);
    }

    private function oneLine(string $markdown, ?string $locale): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $this->plain($markdown, $locale)));
    }

    private function plain(string $markdown, ?string $locale): string
    {
        // 0. The host's values first, so they are reduced like the rest.
        $markdown = $this->filled($markdown, $locale);

        // 1. Valid bytes before any /u pattern, and no invisible characters.
        $text = (string) preg_replace('/\p{Cf}/u', '', mb_scrub($markdown, 'UTF-8'));

        // 2. Pictures and links keep their words and lose their targets.
        $text = (string) preg_replace('/!\[([^\]]*)\](?:\([^)]*\)|\[[^\]]*\])/u', '$1', $text);
        $text = (string) preg_replace('/\[([^\]]+)\](?:\([^)]*\)|\[[^\]]*\])/u', '$1', $text);
        $text = (string) preg_replace('/^ {0,3}\[[^\]]+\]:.*$/mu', '', $text);
        $text = (string) preg_replace('/<img\b[^>]*?\balt\s*=\s*(["\'])(.*?)\1[^>]*>/iu', '$2', $text);

        // 3. No url survives, then no tag does.
        $text = (string) preg_replace('/<(?:[a-z][a-z0-9+.\-]*:|www\.)[^>\s]*>/iu', self::LINK_MARKER, $text);
        $text = (string) preg_replace('~\b[a-z][a-z0-9+.\-]*://\S+|\bwww\.\S+~iu', self::LINK_MARKER, $text);
        $text = (string) preg_replace(self::HTML_TAG, '', $text);

        // 4. Markup goes, the words stay.
        $text = (string) preg_replace('/^ {0,3}#{1,6}\s+/mu', '', $text);
        $text = (string) preg_replace('/(\*\*|__)(.+?)\1/u', '$2', $text);
        $text = str_replace('`', '', $text);

        // 5. One kind of line break, paragraphs kept.
        $text = (string) preg_replace('/(?!\n)[\p{Cc}\p{Zl}\p{Zp}]/u', ' ', str_replace("\r\n", "\n", $text));
        $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    private function cap(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return mb_substr($text, 0, $maxLength - 1) . self::ELLIPSIS;
    }
}
