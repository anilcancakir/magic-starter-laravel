<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Models\SupportArticle;
use AnilcanCakir\MagicStarter\Support\SupportArticleBrowser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One section of the knowledge base with its articles.
 *
 * `section` is the stored key, null for articles without one. `section_label` is present only when
 * `magic-starter.support.articles.section_labels` names the section. `articles_count` counts every
 * article of the section, so a client sees when `articles` was cut at its limit.
 *
 * @phpstan-import-type Article from SupportArticleBrowser
 *
 * @property array{section: string, locale: string, total: int, articles: list<Article>} $resource
 */
class SupportArticleSectionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $section = $this->resource['section'];
        $label = SupportArticle::sectionLabel($section, $this->resource['locale']);

        return [
            'section' => $section === '' ? null : $section,
            'section_label' => $this->when($label !== null, $label),
            'articles_count' => $this->resource['total'],
            'articles' => SupportArticleLinkResource::collection($this->resource['articles']),
        ];
    }
}
