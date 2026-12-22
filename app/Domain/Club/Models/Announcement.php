<?php

namespace App\Domain\Club\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Komunikat od studia na stronie Start klientki (spec §27, 22.12.2026).
 * Jeden aktywny naraz, widoczny dla wszystkich klientek; zamknięcie krzyżykiem
 * zapamiętane na koncie (announcement_dismissals).
 */
class Announcement extends Model
{
    /** Gotowe tła — klucz => nazwa w panelu. Klasy CSS są w AnnouncementCard.vue. */
    public const BACKGROUNDS = [
        'zwykle' => 'Zwykłe',
        'wazne' => 'Ważne / odwołanie',
        'dobra' => 'Dobra wiadomość',
        'swiateczne' => 'Świąteczne',
        'energia' => 'Energia',
        'elegancko' => 'Elegancko',
    ];

    public const TIMEZONE = 'Europe/Warsaw';

    protected $fillable = ['title', 'body', 'background', 'visible_until', 'published_at', 'ended_at'];

    protected function casts(): array
    {
        return [
            'visible_until' => 'date',
            'published_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function dismissedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'announcement_dismissals')->withTimestamps();
    }

    /** @param  Builder<Announcement>  $query */
    public function scopeVisible(Builder $query): void
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();

        $query->whereNull('ended_at')
            ->where(fn (Builder $q) => $q->whereNull('visible_until')->orWhereDate('visible_until', '>=', $today));
    }

    /** Aktualny komunikat (najnowszy niezakończony i w terminie). */
    public static function current(): ?self
    {
        return self::query()->visible()->latest('published_at')->latest('id')->first();
    }

    public function isVisible(): bool
    {
        return $this->ended_at === null
            && ($this->visible_until === null || $this->visible_until->toDateString() >= CarbonImmutable::now(self::TIMEZONE)->toDateString());
    }

    /** Stan do historii: teraz / zakończony / minął termin. */
    public function stateLabel(): string
    {
        return match (true) {
            $this->ended_at !== null => 'zakończony',
            $this->isVisible() => 'teraz',
            default => 'minął termin',
        };
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        $published = CarbonImmutable::parse($this->published_at)->setTimezone(self::TIMEZONE);

        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'background' => $this->background,
            'visible_until' => $this->visible_until?->toDateString(),
            'published_label' => $published->translatedFormat('j F'),
        ];
    }
}
