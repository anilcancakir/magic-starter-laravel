<?php

namespace AnilcanCakir\MagicStarter\Support;

use AnilcanCakir\MagicStarter\Enums\SupportAudience;

/**
 * The public knowledge base as an in-app help page reads it: by section, and one article in full.
 *
 * Every read is {@see SupportArticleFeed::readable()} for the public page's audience, so a hidden
 * article is never in the list this class looks a slug up in, and both answers fall back to the
 * default locale the same way.
 *
 * @phpstan-type Article array{id: string|int, slug: string, section: string, question: string, body: string, locale: string}
 */
final class SupportArticleBrowser
{
    /** The most sections one answer lists; the rest are left out, in the corpus order. */
    public const MAX_SECTIONS = 50;

    /** The most articles one section lists; `total` still counts every one. */
    public const MAX_ARTICLES = 50;

    /** The most articles of the same section named beside an article. */
    public const MAX_RELATED = 3;

    /**
     * The articles grouped by section, both in the corpus order.
     *
     * @return list<array{section: string, locale: string, total: int, articles: list<Article>}>
     */
    public function sections(string $locale): array
    {
        $sections = [];

        foreach ($this->articles($locale) as $article) {
            $sections[$article['section']][] = $article;
        }

        // The key is read from an article: PHP turns a numeric section into an integer array key.
        return array_map(
            static fn (array $articles): array => [
                'section' => $articles[0]['section'],
                'locale' => $locale,
                'total' => count($articles),
                'articles' => array_slice($articles, 0, self::MAX_ARTICLES),
            ],
            array_slice(array_values($sections), 0, self::MAX_SECTIONS),
        );
    }

    /**
     * One article with the first others of its section, or null for a hidden and an unknown slug alike.
     *
     * An article without a section has nothing in common with the others that lack one, so it relates to none.
     *
     * @return array{article: Article, related: list<Article>}|null
     */
    public function article(string $slug, string $locale): ?array
    {
        $articles = $this->articles($locale);
        $article = array_column($articles, null, 'slug')[$slug] ?? null;

        if ($article === null) {
            return null;
        }

        $related = array_filter(
            $articles,
            static fn (array $other): bool => $article['section'] !== ''
                && $other['section'] === $article['section']
                && $other['slug'] !== $slug,
        );

        return [
            'article' => $article,
            'related' => array_slice(array_values($related), 0, self::MAX_RELATED),
        ];
    }

    /**
     * The readable corpus, each entry with the locale it was asked for in.
     *
     * @return list<Article>
     */
    private function articles(string $locale): array
    {
        return array_map(
            static fn (array $article): array => [...$article, 'locale' => $locale],
            SupportArticleFeed::readable(SupportAudience::PAGE, $locale),
        );
    }
}
