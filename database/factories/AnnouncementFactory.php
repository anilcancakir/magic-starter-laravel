<?php

namespace AnilcanCakir\MagicStarter\Database\Factories;

use AnilcanCakir\MagicStarter\Enums\AnnouncementAudience;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\Models\Announcement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Factory for Announcement model.
 *
 * Builds a notice that is live for everyone on every platform, written in English.
 *
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    protected $model = Announcement::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => [
                'en' => fake()->sentence(3),
            ],
            'body' => [
                'en' => fake()->paragraph(2),
            ],
            'severity' => AnnouncementSeverity::INFO,
            'audience' => AnnouncementAudience::EVERYONE->value,
            'platforms' => null,
            'dismissible' => true,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ];
    }
}
