<?php

namespace AnilcanCakir\MagicStarter\Http\Controllers;

use AnilcanCakir\MagicStarter\Contracts\SearchesSupportArticles;
use AnilcanCakir\MagicStarter\Enums\SupportAudience;
use AnilcanCakir\MagicStarter\Http\Requests\BrowseSupportArticlesRequest;
use AnilcanCakir\MagicStarter\Http\Requests\SearchSupportArticlesRequest;
use AnilcanCakir\MagicStarter\Http\Resources\SupportArticleResource;
use AnilcanCakir\MagicStarter\Http\Resources\SupportArticleSectionResource;
use AnilcanCakir\MagicStarter\Http\Resources\SupportArticleSuggestionResource;
use AnilcanCakir\MagicStarter\Support\SupportAi\SupportArticleSearch;
use AnilcanCakir\MagicStarter\Support\SupportArticleBrowser;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The public knowledge base for a signed-in customer: suggestions while they write to support,
 * the articles by section, and one article in full.
 */
class SupportArticleController
{
    /**
     * The best matches for what the customer has typed, at most five.
     *
     * Searched as the public page's audience, not the customer's: a suggestion
     * links to that page, so an `ai_only` article it cannot show is never offered.
     */
    public function index(SearchSupportArticlesRequest $request): AnonymousResourceCollection
    {
        $locale = $request->articleLocale();
        $articles = app(SearchesSupportArticles::class)->search(
            (string) $request->validated('search'),
            SupportAudience::PAGE,
            $locale,
            SupportArticleSearch::MAX_RESULTS,
        );

        // Each entry carries the locale it was searched in, so its text and link are read in the same one.
        return SupportArticleSuggestionResource::collection(array_map(
            static fn (array $article): array => [...$article, 'locale' => $locale],
            $articles,
        ));
    }

    /**
     * Every public article by section, without its body.
     */
    public function sections(
        BrowseSupportArticlesRequest $request,
        SupportArticleBrowser $browser,
    ): AnonymousResourceCollection {
        return SupportArticleSectionResource::collection($browser->sections($request->articleLocale()));
    }

    /**
     * One public article in full; a hidden one answers the same 404 as an unknown slug.
     */
    public function show(
        BrowseSupportArticlesRequest $request,
        SupportArticleBrowser $browser,
        string $slug,
    ): SupportArticleResource {
        $article = $browser->article($slug, $request->articleLocale());

        abort_if($article === null, HttpResponse::HTTP_NOT_FOUND);

        return new SupportArticleResource($article);
    }
}
