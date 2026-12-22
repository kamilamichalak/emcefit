<?php

namespace App\Domain\Memberships\Models;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Payments\Enums\PaymentStatus;
use App\Domain\Payments\Models\Payment;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Models\User;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected $fillable = [
        'client_id',
        'membership_type_id',
        'price_locked',
        'registered_by_id',
        'modified_by_id',
        'modified_at',
        'admin_note',
        'first_entry_date',
        'start_date',
        'end_date',
        'entries_remaining',
        'gift_offer_id',
        'continuation_confirmed',
    ];

    protected function casts(): array
    {
        return [
            'price_locked' => 'decimal:2',
            'modified_at' => 'datetime',
            'first_entry_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'entries_remaining' => 'integer',
            'continuation_confirmed' => 'boolean',
        ];
    }

    protected static function newFactory(): MembershipFactory
    {
        return MembershipFactory::new();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function membershipType(): BelongsTo
    {
        return $this->belongsTo(MembershipType::class);
    }

    /**
     * Admin/trener, który zapisał klienta w jego imieniu (Prompt 17); null = samozapis.
     */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_id');
    }

    /**
     * Admin, który ręcznie zmienił typ/cenę karnetu po jego utworzeniu (Prompt 16e).
     */
    public function modifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'modified_by_id');
    }

    /**
     * Zajecia cykliczne wybrane w ramach tego karnetu (tryb zamkniety) —
     * relacja wiele-do-wielu przez membership_class_groups.
     */
    public function classGroups(): BelongsToMany
    {
        return $this->belongsToMany(ClassGroup::class, 'membership_class_groups');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    /**
     * Karnety „na miesiąc” (stały, otwarty, bez limitu) — bez wejść jednorazowych.
     * Wejścia jednorazowe kupowane przez klientkę mają start = 1. dzień miesiąca, ale nie są
     * „zgłoszeniem na miesiąc”: nie blokują zapisu na karnet ani nie trzymają miejsc (14.12.2026).
     */
    public function scopeRegular(Builder $query): void
    {
        $query->whereHas('membershipType', fn ($q) => $q->where('mode', '!=', MembershipMode::SingleEntry));
    }

    public function isSingleEntry(): bool
    {
        return $this->membershipType?->mode === MembershipMode::SingleEntry;
    }

    /**
     * Karnet uznajemy za oplacony, gdy ma co najmniej jedna zaksiegowana platnosc.
     * Wymaga zaladowanej relacji `payments`.
     */
    public function isPaid(): bool
    {
        return $this->payments->contains(
            fn (Payment $payment): bool => $payment->status === PaymentStatus::Settled,
        );
    }

    /** Ile brakuje do ceny karnetu (cena minus zaksięgowane wpłaty), nie mniej niż 0. */
    public function amountDue(): float
    {
        $settled = $this->payments
            ->filter(fn (Payment $payment): bool => $payment->status === PaymentStatus::Settled)
            ->sum(fn (Payment $payment): float => (float) $payment->amount);

        return max(0.0, round((float) $this->price_locked - $settled, 2));
    }

    public function hasPendingPayment(): bool
    {
        return $this->payments->contains(
            fn (Payment $payment): bool => $payment->status === PaymentStatus::Pending,
        );
    }

    /** Wejście prezentowe (spec §28) — darmowe, na jedne konkretne zajęcia. */
    public function isGift(): bool
    {
        return $this->gift_offer_id !== null;
    }
}
