<?php

namespace App\Domain\Reservations\Models;

use App\Domain\Clients\Models\Client;
use App\Domain\Payments\Enums\PaymentStatus;
use Carbon\CarbonImmutable;
use Database\Factories\MakeupCreditFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class MakeupCredit extends Model
{
    /** @use HasFactory<MakeupCreditFactory> */
    use HasFactory;

    protected $fillable = [
        'client_id',
        'source_reservation_id',
        'expires_end_of_month',
        'valid_until',
        'used',
        'deduction_amount',
        'deducted_at',
        'deduction_membership_id',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_end_of_month' => 'boolean',
            'valid_until' => 'date',
            'used' => 'boolean',
            'deduction_amount' => 'decimal:2',
            'deducted_at' => 'datetime',
            'refunded_at' => 'datetime',
        ];
    }

    protected static function newFactory(): MakeupCreditFactory
    {
        return MakeupCreditFactory::new();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Rezerwacja, na którą wykorzystano to odrobienie. */
    public function consumer(): HasOne
    {
        return $this->hasOne(Reservation::class, 'makeup_credit_id');
    }

    /** Karnet, w którym odliczenie odjęto od ceny. */
    public function deductionMembership(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Memberships\Models\Membership::class, 'deduction_membership_id');
    }

    public function sourceReservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class, 'source_reservation_id');
    }

    /**
     * Kredyty do wykorzystania: niewykorzystane i
     * - z datą ważności (odwołanie przez studio od 2027) — do tej daty włącznie,
     * - bez niej — bezterminowe albo z bieżącego miesiąca (data utworzenia = miesiąc zajęć).
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->inValidity()->whereDoesntHave('sourceReservation.membership', $this->unpaidMembership(...));
    }

    /**
     * Odrobienia, które czekają na zaksięgowanie wpłaty za karnet zajęć źródłowych
     * (zwolnienie przed wpłatą) — zaczną działać same po zaksięgowaniu.
     */
    public function scopeAwaitingPayment(Builder $query): Builder
    {
        return $query->inValidity()->whereHas('sourceReservation.membership', $this->unpaidMembership(...));
    }

    public function isAwaitingPayment(): bool
    {
        $membership = $this->sourceReservation?->membership;

        return $membership !== null && ! $membership->isPaid();
    }

    private function unpaidMembership(Builder $membership): void
    {
        $membership->whereDoesntHave('payments', fn (Builder $p) => $p->where('status', PaymentStatus::Settled));
    }

    /** Niewykorzystane i w terminie ważności (bez względu na wpłatę). */
    public function scopeInValidity(Builder $query): Builder
    {
        return $query
            ->where('used', false)
            ->where(fn (Builder $inner) => $inner
                ->where(fn (Builder $q) => $q->whereNotNull('valid_until')->whereDate('valid_until', '>=', now()->toDateString()))
                ->orWhere(fn (Builder $q) => $q->whereNull('valid_until')->where(fn (Builder $old) => $old
                    ->where('expires_end_of_month', false)
                    // ważne tylko w swoim miesiącu — odrobienie za grudzień nie działa w listopadzie
                    ->orWhereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()]))));
    }

    /**
     * Czy tym odrobieniem można zająć miejsce na zajęciach o danym terminie.
     * Stara zasada: tylko w bieżącym miesiącu. Nowa (z datą ważności): do daty ważności;
     * zajęcia w innym miesiącu niż odwołane — tylko z karnetem na tamten miesiąc.
     */
    public function covers(CarbonImmutable $startsAt): bool
    {
        if ($this->valid_until === null) {
            return $startsAt->isSameMonth(CarbonImmutable::now());
        }

        if ($startsAt->startOfDay()->gt(CarbonImmutable::parse($this->valid_until->toDateString()))) {
            return false;
        }

        $sourceDate = $this->sourceReservation?->classSchedule?->date;

        if ($sourceDate === null || $startsAt->isSameMonth($sourceDate)) {
            return true;
        }

        return $this->client->hasMembershipOn($startsAt);
    }
}
