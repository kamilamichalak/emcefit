<?php

namespace App\Domain\Scheduling\Models;

use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use Carbon\Carbon;
use Database\Factories\ClassScheduleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClassSchedule extends Model
{
    /** @use HasFactory<ClassScheduleFactory> */
    use HasFactory;

    protected $table = 'class_schedule';

    protected $fillable = [
        'class_variant_id',
        'class_group_id',
        'date',
        'start_time',
        'status',
        'cancellation_reason',
        'holiday',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'status' => ClassOccurrenceStatus::class,
            'holiday' => 'boolean',
        ];
    }

    protected static function newFactory(): ClassScheduleFactory
    {
        return ClassScheduleFactory::new();
    }

    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function variant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ClassVariant::class, 'class_variant_id');
    }

    /**
     * Moment rozpoczęcia zajęć. Godziny w grafiku są czasem polskim, a aplikacja liczy w UTC —
     * bez tego „godzinę przed zajęciami” liczyło się godzinę za późno (zgłoszenie 7.12.2026).
     */
    public function startsAtMoment(): \Carbon\CarbonImmutable
    {
        return \Carbon\CarbonImmutable::parse(
            $this->date->toDateString().' '.$this->start_time,
            config('app.class_timezone', 'Europe/Warsaw'),
        )->setTimezone(config('app.timezone'));
    }

    /** Godzina rozpoczecia w formacie H:i. */
    public function startsAt(): string
    {
        return Carbon::parse($this->start_time)->format('H:i');
    }

    public function isCancelled(): bool
    {
        return $this->status === ClassOccurrenceStatus::Cancelled;
    }

    /** Wejścia prezentowe na te zajęcia (spec §28). */
    public function giftOffer(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Domain\Reservations\Models\GiftOffer::class, 'class_schedule_id');
    }
}
