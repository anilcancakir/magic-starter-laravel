<?php

namespace AnilcanCakir\MagicStarter\Http\Requests;

use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A read of the announcement feed, with the platform the client says it runs on.
 */
class ListAnnouncementsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * No rule on purpose: {@see platform()} reads an unknown value as none, so an app on a platform
     * this version does not know still gets the notices meant for everyone.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * The platform named in the query, or null when it is absent or not one the package knows.
     */
    public function platform(): ?AnnouncementPlatform
    {
        $platform = $this->query('platform');

        return is_string($platform) ? AnnouncementPlatform::tryFrom($platform) : null;
    }
}
