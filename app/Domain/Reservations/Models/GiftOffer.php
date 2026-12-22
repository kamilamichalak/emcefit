<?php

namespace App\Domain\Reservations\Models;

use App\Domain\Memberships\Models\Membership;
use App\Domain\Scheduling\Models\ClassSchedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Wejścia prezentowe na konkretne zajęcia (spec §28): ile darmowych wejść daje studio. */
class GiftOffer extends Model
{
    protected $fillable = ['class_schedule_id', 'total'];

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class, 'class_schedule_id');
    }

    /** Karnety „wejście prezentowe” (po jednym na wzięty prezent). */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }
}
