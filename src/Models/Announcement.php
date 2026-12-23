<?php

namespace AnilcanCakir\MagicStarter\Models;

use AnilcanCakir\MagicStarter\Database\Factories\AnnouncementFactory;
use AnilcanCakir\MagicStarter\Enums\AnnouncementPlatform;
use AnilcanCakir\MagicStarter\Enums\AnnouncementSeverity;
use AnilcanCakir\MagicStarter\MagicStarter;
use AnilcanCakir\MagicStarter\Support\ConditionallyUsesUuids;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * A notice staff put in front of the app's users for a while.
 *
 * Global to the app, not to a team. The window is stored in UTC whatever
 * `app.timezone` says. A deleted notice stays as a trashed row, with whoever
 * withdrew it in `updated_by`.
 *
 * @property string|int $id
 * @property array<string, string> $title Plain text, keyed by locale. Never HTML.
 * @property array<string, string> $body Plain text, keyed by locale. Never HTML.
 * @property AnnouncementSeverity $severity
 * @property string $audience An AnnouncementAudience value, or a key of `magic-starter.announcements.audiences`.
 * @property list<string>|null $platforms AnnouncementPlatform values; null means every platform.
 * @property bool $dismissible
 * @property Carbon $starts_at In UTC, inclusive.
 * @property Carbon $ends_at In UTC, exclusive.
 * @property string|int|null $created_by
 * @property string|int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Model|null $creator
 * @property-read Model|null $updater
 */
class Announcement extends Model
{
    use ConditionallyUsesUuids;

    /** @use HasFactory<AnnouncementFactory> */
    use HasFactory;

    use SoftDeletes;

    /** The longest title in one locale, in characters. */
    public const TITLE_MAX_LENGTH = 120;

    /** The longest body in one locale, in characters. */
    public const BODY_MAX_LENGTH = 1000;

    /**
     * The column's default, so a notice created without the flag says before a reload what was stored.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'dismissible' => true,
    ];

    /** @var list<string> */
    protected $fillable = [
        'title',
        'body',
        'severity',
        'audience',
        'platforms',
        'dismissible',
        'starts_at',
        'ends_at',
        'created_by',
        'updated_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'severity' => AnnouncementSeverity::class,
            'platforms' => 'array',
            'dismissible' => 'boolean',
        ];
    }

    /**
     * @return Attribute<Carbon, DateTimeInterface|string>
     */
    protected function startsAt(): Attribute
    {
        return $this->utcMoment();
    }

    /**
     * @return Attribute<Carbon, DateTimeInterface|string>
     */
    protected function endsAt(): Attribute
    {
        return $this->utcMoment();
    }

    /**
     * Whoever wrote the notice, or null once that user was deleted.
     *
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel(), 'created_by');
    }

    /**
     * Whoever changed or withdrew the notice last, or null once that user was deleted.
     *
     * @return BelongsTo<Model, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(MagicStarter::userModel(), 'updated_by');
    }

    /**
     * Who created, changed and withdrew the notice, kept after it was withdrawn.
     *
     * @return HasMany<AnnouncementChange, $this>
     */
    public function changes(): HasMany
    {
        return $this->hasMany(AnnouncementChange::class);
    }

    /**
     * Everything staff decide about the notice, in one order whatever order it was sent in, so two
     * equal states are identical. Both moments are ISO 8601 in UTC.
     *
     * @return array{
     *     title: array<string, string>,
     *     body: array<string, string>,
     *     severity: string,
     *     audience: string,
     *     platforms: list<string>|null,
     *     dismissible: bool,
     *     starts_at: string,
     *     ends_at: string,
     * }
     */
    public function historyState(): array
    {
        [$title, $body, $platforms] = [$this->title, $this->body, $this->platforms];
        ksort($title);
        ksort($body);

        if ($platforms !== null) {
            sort($platforms);
        }

        return [
            'title' => $title,
            'body' => $body,
            'severity' => $this->severity->value,
            'audience' => $this->audience,
            'platforms' => $platforms,
            'dismissible' => $this->dismissible,
            'starts_at' => $this->starts_at->toIso8601ZuluString(),
            'ends_at' => $this->ends_at->toIso8601ZuluString(),
        ];
    }

    /**
     * Keep who made the change just written and what it replaced. Call it in the transaction of the
     * change; one that changed nothing leaves no row, nor does any before the history migration has run.
     *
     * @param  Authenticatable  $actor  Recorded without a name when it is not of the user model.
     * @param  array<string, mixed>|null  $before  {@see historyState()} read before the change, null for a new notice.
     *
     * @throws RuntimeException When a listener cancelled the insert, so the surrounding transaction rolls back.
     */
    public function recordChange(Authenticatable $actor, ?array $before): void
    {
        // A notice deleted for good is gone without ever being trashed.
        $after = $this->trashed() || ! $this->exists ? null : $this->historyState();

        if ($before === $after || ! AnnouncementChange::tableExists()) {
            return;
        }

        $change = $this->changes()->create([
            'changed_by' => self::actorKey($actor),
            'old_state' => $before,
            'new_state' => $after,
        ]);

        if (! $change->exists) {
            throw new RuntimeException("A listener cancelled the history of the announcement [{$this->getKey()}].");
        }
    }

    /**
     * Notices whose window holds `$at` (default now): the start is inclusive and the end exclusive.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLive(Builder $query, ?CarbonInterface $at = null): Builder
    {
        $moment = ($at ?? now())->copy()->utc()->toDateTimeString();

        return $query
            ->where($this->qualifyColumn('starts_at'), '<=', $moment)
            ->where($this->qualifyColumn('ends_at'), '>', $moment);
    }

    /**
     * Whether a caller on the platform may see the notice; an unknown platform sees only an unfiltered one.
     */
    public function isFor(?AnnouncementPlatform $platform): bool
    {
        return $this->platforms === null || in_array($platform?->value, $this->platforms, true);
    }

    public function titleIn(string $locale): string
    {
        return $this->textIn($this->title, $locale);
    }

    public function bodyIn(string $locale): string
    {
        return $this->textIn($this->body, $locale);
    }

    /**
     * The locales a notice may carry text in: the supported ones, and the default one listed there or not.
     *
     * @return list<string>
     */
    public static function locales(): array
    {
        return array_values(array_unique([
            ...(array) config('magic-starter.supported_locales'),
            (string) config('magic-starter.defaults.locale'),
        ]));
    }

    /**
     * The key to record for an actor, or null when it is not of the user model the columns point at.
     */
    public static function actorKey(Authenticatable $actor): string|int|null
    {
        $userModel = MagicStarter::userModel();

        return $actor instanceof $userModel ? $actor->getAuthIdentifier() : null;
    }

    protected static function newFactory(): AnnouncementFactory
    {
        return AnnouncementFactory::new();
    }

    /**
     * The locale's text, or the default locale's for a blank or unsupported one, as the releases feed answers it.
     *
     * @param  array<string, string|null>  $text
     */
    private function textIn(array $text, string $locale): string
    {
        $supported = in_array($locale, (array) config('magic-starter.supported_locales'), true);

        if ($supported && filled($text[$locale] ?? null)) {
            return (string) $text[$locale];
        }

        return (string) ($text[config('magic-starter.defaults.locale')] ?? '');
    }

    /**
     * A `datetime` cast would drop the offset on write and read the column in `app.timezone`.
     *
     * @return Attribute<Carbon, DateTimeInterface|string>
     */
    private function utcMoment(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?Carbon => $value === null ? null : Carbon::parse($value, 'UTC'),
            set: static fn (DateTimeInterface|string $value): string => Carbon::parse($value)
                ->utc()
                ->toDateTimeString(),
        )->withoutObjectCaching();
    }
}
