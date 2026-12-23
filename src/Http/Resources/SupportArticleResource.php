<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Listeners\RemoveSupportArticleImages;
use AnilcanCakir\MagicStarter\Models\SupportArticle;
use AnilcanCakir\MagicStarter\Support\SupportAi\Tools\SupportArticleText;
use AnilcanCakir\MagicStarter\Support\SupportArticleBrowser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One public knowledge-base article in full, with the others of its section.
 *
 * `body` is Markdown as staff wrote it in the admin panel, never text of a customer, and
 * `body_format` says so to the client. The package does not remove HTML typed inside the Markdown,
 * so a client draws it with a Markdown renderer that leaves raw HTML off.
 *
 * @phpstan-import-type Article from SupportArticleBrowser
 *
 * @property array{article: Article, related: list<Article>} $resource
 */
class SupportArticleResource extends JsonResource
{
    public const BODY_FORMAT = 'markdown';

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $text = app(SupportArticleText::class);
        $article = $this->resource['article'];
        $label = SupportArticle::sectionLabel($article['section'], $article['locale']);

        return [
            'id' => $article['id'],
            'slug' => $article['slug'],
            'section' => $article['section'] === '' ? null : $article['section'],
            'section_label' => $this->when($label !== null, $label),
            'question' => $text->question($article['question'], $article['locale']),
            // An upload is stored by its disk path, which no client can load. A placeholder may name one, so the
            // values go in first, and its url is longer, so the cap comes last.
            'body' => $text->markdown(
                app(RemoveSupportArticleImages::class)->absoluteImages(
                    $text->filled($article['body'], $article['locale']),
                ),
            ),
            'body_format' => self::BODY_FORMAT,
            'url' => SupportArticle::publicUrl($article['slug'], $article['locale']),
            'related' => SupportArticleLinkResource::collection($this->resource['related']),
        ];
    }
}
