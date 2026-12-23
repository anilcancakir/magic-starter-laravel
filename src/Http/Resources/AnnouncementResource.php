<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One live announcement as a client reads it, in the request's locale.
 *
 * The title and the body are plain text exactly as staff typed them: a client
 * must not render them as HTML.
 *
 * @mixin Announcement
 */
class AnnouncementResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => (string) $this->id,
            'severity' => $this->severity->value,
            'title' => $this->titleIn($locale),
            'body' => $this->bodyIn($locale),
            'dismissible' => $this->dismissible,
            'ends_at' => $this->ends_at->toIso8601ZuluString(),
        ];
    }
}
