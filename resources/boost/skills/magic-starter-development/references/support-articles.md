# Support Articles

## Where to Find It

- Routes: `src/routes/support.php`, controller `src/Http/Controllers/SupportArticleController.php`
- Reads: `src/Support/SupportArticleFeed.php` (the cached corpus), `src/Support/SupportArticleBrowser.php` (by section, one by slug)
- Text: `src/Support/SupportAi/Tools/SupportArticleText.php`, contract `ResolvesSupportArticlePlaceholders`
- Panel: `src/Filament/Resources/SupportArticles/`

## Enable It

`Features::support()` plus `magic-starter.support.articles.enabled` set to `true`, with the `create_support_articles_table` migration. While it is off the three routes do not exist.

## Routes

All need a signed-in user and take an optional `locale` from `magic-starter.supported_locales` (422 otherwise). They serve only public, published articles, and fall back to the default locale when the requested one has no approved text.

| Route | Answer | Limit |
|---|---|---|
| `GET support/articles?search=` | Up to five suggestions: `id`, `slug`, `question`, `excerpt`, `url` | 60 a minute |
| `GET support/article-sections` | `section`, `section_label`, `articles_count`, `articles` (`id`, `slug`, `question`); at most 50 sections with 50 articles each | 60 a minute, shared with the next one |
| `GET support/articles/{slug}` | `id`, `slug`, `section`, `section_label`, `question`, `body`, `body_format`, `url`, `related` (up to three) | shared |

## What to Watch For

- `body` is staff-written Markdown (`body_format` is `markdown`), not sanitised HTML. Render it with raw HTML turned off. Images uploaded in the panel arrive as absolute urls.
- `section` is the key staff typed, null for an article without one. `section_label` is absent unless `support.articles.section_labels` names the section: `'billing' => 'Billing'`, or labels keyed by locale.
- A hidden article and an unknown slug answer the same 404. Do not tell them apart in the client.
- `ResolvesSupportArticlePlaceholders::resolve()` runs once per text, so once per listed question: load its values once, and leave an unknown token as written instead of throwing.
- Reading articles in PHP: use `SupportArticleFeed::readable(SupportAudience::PAGE, $locale)`, never a query of your own, so visibility, publish date and approval stay in one place.
