<?php

namespace App\Domain\Reservations\Models;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Deductions;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Support\PolishMonth;
use Carbon\CarbonImmutable;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    protected $attributes = [
        'kind' => 'stala',
        'late_release' => false,
    ];

    protected $fillable = [
        'client_id',
        'class_schedule_id',
        'membership_id',
        'status',
        'kind',
        'makeup_credit_id',
        'late_release',
        'reported_at',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'kind' => ReservationKind::class,
            'late_release' => 'boolean',
            'reported_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    protected static function newFactory(): ReservationFactory
    {
        return ReservationFactory::new();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function classSchedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function makeupCredit(): HasOne
    {
        return $this->hasOne(MakeupCredit::class, 'source_reservation_id');
    }

    /** Odrobienie wykorzystane na to miejsce (gdy kind = odrobienie). */
    public function consumedCredit(): BelongsTo
    {
        return $this->belongsTo(MakeupCredit::class, 'makeup_credit_id');
    }

    /**
     * Za jakie zajęcia klientka odrabia, np. „pon 30.11, 17:55 Funkcjonal Choreo Step”.
     * Null, gdy to nie odrobienie albo źródła nie da się ustalić.
     */
    public function makeupSourceLabel(): ?string
    {
        $source = $this->consumedCredit?->sourceReservation?->classSchedule;

        if ($this->kind !== ReservationKind::Makeup || $source === null) {
            return null;
        }

        return $source->date->translatedFormat('D j.m').', '.CarbonImmutable::parse($source->start_time)->format('H:i')
            .' '.$source->classGroup->classType->name;
    }

    /**
     * Co się stało z odrobieniem przy zwolnionym miejscu — opis dla klientki:
     * „odrobione: czw 19.11, 20:05 Body Pump”, „do odrobienia”, „odrobienie przepadło…”.
     */
    /**
     * Czy klientka może sama zwolnić to miejsce: potwierdzone albo — zajęcia stałe —
     * czekające na zaksięgowanie wpłaty.
     */
    public function isReleasableByClient(): bool
    {
        return $this->status === ReservationStatus::Confirmed
            || ($this->status === ReservationStatus::PendingPayment && $this->kind === ReservationKind::Fixed);
    }

    public function releaseNote(): ?string
    {
        if ($this->status !== ReservationStatus::Released) {
            return null;
        }

        if ($this->kind === ReservationKind::Makeup) {
            if (! $this->late_release) {
                return 'odrobienie wróciło — możesz wybrać inny termin';
            }

            $source = $this->consumedCredit?->sourceReservation?->classSchedule;

            return 'odrobienie'.($source ? ' za '.$source->date->translatedFormat('D j.m') : '').' przepadło (zwolnione później niż godzinę przed)';
        }

        if ($this->kind === ReservationKind::OpenEntry) {
            return $this->late_release ? 'wejście przepadło (zwolnione za późno)' : ($this->membership?->isSingleEntry() ? 'wejście wróciło — wybierz inny termin w „Wolnych miejscach”' : 'wejście wróciło na karnet');
        }

        $credit = $this->makeupCredit;

        if ($credit === null) {
            return 'bez odrobienia (zwolnione później niż godzinę przed)';
        }

        return $this->creditNote($credit);
    }

    /** Czy studio odwołało zajęcia, na które jest ta rezerwacja. */
    public function isClassCancelled(): bool
    {
        return $this->classSchedule->status === ClassOccurrenceStatus::Cancelled;
    }

    /**
     * Opis dla zapisu stałego na zajęcia odwołane przez studio (null, gdy nie dotyczy).
     */
    public function cancelledNote(): ?string
    {
        if (! $this->isClassCancelled() || $this->status === ReservationStatus::Released) {
            return null;
        }

        $reason = $this->classSchedule->cancellation_reason;
        $prefix = 'odwołane przez studio'.($reason ? " ({$reason})" : '');
        $credit = $this->kind === ReservationKind::Fixed ? $this->makeupCredit : null;

        return $credit ? $prefix.' — '.$this->creditNote($credit) : $prefix;
    }

    private function creditNote(MakeupCredit $credit): string
    {
        $note = $this->baseCreditNote($credit);

        // zwolnione przed zaksięgowaniem wpłaty — odrobienie zacznie działać po wpłacie
        if (! $credit->used && $note !== 'odrobienie wygasło' && $this->membership && ! $this->membership->isPaid()) {
            return $note.', po zaksięgowaniu wpłaty';
        }

        return $note;
    }

    /**
     * Propozycja zamiany odrobienia na odliczenie (od 2027) — null, gdy nie przysługuje.
     *
     * @return array{credit_id: int, amount: int}|null
     */
    public function deductionOffer(): ?array
    {
        $credit = $this->kind === ReservationKind::Fixed ? $this->makeupCredit : null;

        if ($credit === null || ! app(Deductions::class)->canConvert($credit)) {
            return null;
        }

        return ['credit_id' => $credit->id, 'amount' => (int) $credit->deduction_amount];
    }

    private function baseCreditNote(MakeupCredit $credit): string
    {
        if ($credit->deducted_at !== null) {
            $amount = (int) $credit->deduction_amount;

            return match (true) {
                $credit->refunded_at !== null => "zamienione na odliczenie — studio zwróciło {$amount} zł",
                $credit->deduction_membership_id !== null => "odliczone {$amount} zł od karnetu na ".PolishMonth::nominative($credit->deductionMembership?->start_date),
                default => "zamienione na odliczenie {$amount} zł — odejmiemy je przy najbliższym zapisie",
            };
        }

        if (! $credit->used && $credit->valid_until !== null) {
            return $credit->valid_until->lt(now()->startOfDay())
                ? 'odrobienie wygasło'
                : 'do odrobienia do '.$credit->valid_until->locale('pl')->translatedFormat('j F');
        }

        if (! $credit->used) {
            // wygasłe tylko odrobienie z minionego miesiąca; za zajęcia w kolejnym miesiącu
            // („do odrobienia w grudniu”) jeszcze nie działa, ale nie wygasło
            $expired = $credit->expires_end_of_month
                && $credit->created_at !== null
                && $credit->created_at->lt(now()->startOfMonth());

            return $expired ? 'odrobienie wygasło' : 'do odrobienia '.PolishMonth::in($credit->created_at);
        }

        $consumer = $credit->consumer;
        $where = $consumer?->classSchedule
            ? $consumer->classSchedule->date->translatedFormat('D j.m').', '.CarbonImmutable::parse($consumer->classSchedule->start_time)->format('H:i').' '.$consumer->classSchedule->classGroup->classType->name
            : null;

        if ($consumer?->status === ReservationStatus::Released) {
            return 'odrobienie przepadło'.($where ? " (zwolniłaś odrabianie: {$where})" : '');
        }

        return 'odrobione'.($where ? ": {$where}" : '');
    }

    /**
     * Data i godzina rozpoczęcia zajęć, których dotyczy rezerwacja.
     */
    public function startsAt(): CarbonImmutable
    {
        return $this->classSchedule->startsAtMoment();
    }
}
