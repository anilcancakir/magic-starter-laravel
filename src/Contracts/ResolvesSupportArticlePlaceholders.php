<?php

namespace AnilcanCakir\MagicStarter\Contracts;

/**
 * A host's own values for the placeholder tokens its knowledge-base articles carry.
 *
 * OPTIONAL, and shipped with no binding: an article may name a figure the host
 * computes (a plan limit, a region count) as a token instead of typing it, and
 * only the host knows the value. With nothing bound the text is read as written.
 *
 * {@see \AnilcanCakir\MagicStarter\Support\SupportAi\Tools\SupportArticleText} asks
 * before it reduces the Markdown to text, so every reader the package serves (the
 * FAQ tools the model calls, the in-app suggestions and the browse routes) sees the
 * values, and a value written in Markdown is reduced like the rest of the article.
 * The browse routes send the body as Markdown, so a value is Markdown there too.
 *
 * It is called once per text: an answer that lists a section's questions asks for
 * each of them, so keep the values at hand instead of computing them per call.
 */
interface ResolvesSupportArticlePlaceholders
{
    /**
     * The Markdown with every token the host knows replaced by its value; unknown tokens are left as written.
     *
     * @param  string  $locale  The language the article is read in.
     */
    public function resolve(string $markdown, string $locale): string;
}
