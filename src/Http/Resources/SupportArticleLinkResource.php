<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Support\SupportAi\Tools\SupportArticleText;
use AnilcanCakir\MagicStarter\Support\SupportArticleBrowser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One knowledge-base article as a row to open: its question as plain text, never its body.
 *
 * @phpstan-import-type Article from SupportArticleBrowser
 *
 * @property Article $resource
 */
class SupportArticleLinkResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'slug' => $this->resource['slug'],
            'question' => app(SupportArticleText::class)->question(
                $this->resource['question'],
                $this->resource['locale'],
            ),
        ];
    }
}
