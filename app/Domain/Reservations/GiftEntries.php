<?php

namespace App\Domain\Reservations;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Payments\Enums\PaymentStatus;
use App\Domain\Payments\Models\Payment;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\GiftOffer;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Wejścia prezentowe (prośba Mai 21.12, ustalone z Kamilą 22.12.2026, spec §28):
 * - Majka ustawia przy konkretnych zajęciach, ile darmowych wejść daje (nie więcej niż wolnych miejsc);
 * - wziąć może tylko klientka z opłaconym karnetem na miesiąc tych zajęć, najwyżej 1 prezent w miesiącu;
 * - zwolnione ≥ 1 h przed — prezent wraca do puli (klientka może wziąć inny); później — przepada;
 * - prezent = karnet „wejście jednorazowe” za 0 zł z zaksięgowaną wpłatą 0 zł (nic nie wisi do zapłaty).
 */
final class GiftEntries
{
    public const NOTE = 'Wejście prezentowe 🎁';

    public function __construct(private FreeSpots $freeSpots, private SingleEntries $singleEntries) {}

    /** Ile prezentów z tej puli jest już zajętych (zapisane albo zwolnione za późno). */
    public function taken(GiftOffer $offer): int
    {
        return Reservation::query()
            ->whereIn('membership_id', $offer->memberships()->select('id'))
            ->where(fn ($q) => $this->countsAsUsed($q))
            ->count();
    }

    /** Ile prezentów można jeszcze wziąć — ograniczone też wolnymi miejscami na zajęciach. */
    public function available(GiftOffer $offer): int
    {
        $occurrence = $offer->occurrence()->with(['classGroup', 'reservations'])->first();

        return min(max(0, $offer->total - $this->taken($offer)), $this->freeSpots->freeSeats($occurrence));
    }

    /** Czy klientka ma opłacony karnet (stały, otwarty, bez limitu) na miesiąc tych zajęć. */
    public function hasPaidMembership(Client $client, CarbonImmutable $month): bool
    {
        $start = $month->startOfMonth()->toDateString();
        $end = $month->endOfMonth()->toDateString();

        return $client->memberships()->regular()
            ->where(fn ($q) => $q
                ->whereDate('start_date', $start)
                ->orWhere(fn ($q) => $q->whereDate('start_date', '<=', $end)->whereNotNull('end_date')->whereDate('end_date', '>=', $start)))
            ->whereHas('payments', fn ($q) => $q->where('status', PaymentStatus::Settled))
            ->exists();
    }

    /** Czy klientka wzięła już prezent w tym miesiącu (zwolniony ≥ 1 h przed się nie liczy). */
    public function usedInMonth(Client $client, CarbonImmutable $month): bool
    {
        return Reservation::query()
            ->where('client_id', $client->id)
            ->whereHas('membership', fn ($q) => $q->whereNotNull('gift_offer_id'))
            ->whereHas('classSchedule', fn ($q) => $q->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]))
            ->where(fn ($q) => $this->countsAsUsed($q))
            ->exists();
    }

    /**
     * Prezenty, które klientka może teraz wziąć (nadchodzące, nieodwołane, z wolnym miejscem,
     * nie jest na nie zapisana; miesiąc z opłaconym karnetem i bez wziętego prezentu).
     *
     * @return Collection<int, array{offer: GiftOffer, occurrence: ClassSchedule, available: int}>
     */
    public function offersFor(Client $client): Collection
    {
        $now = CarbonImmutable::now();
        $eligible = [];

        return GiftOffer::query()
            ->whereHas('occurrence', fn ($q) => $q->whereDate('date', '>=', CarbonImmutable::today()->toDateString())
                ->where('status', '!=', ClassOccurrenceStatus::Cancelled))
            ->with(['occurrence.classGroup.classType', 'occurrence.variant:id,name', 'occurrence.reservations'])
            ->get()
            ->map(function (GiftOffer $offer) use ($client, $now, &$eligible): ?array {
                $occurrence = $offer->occurrence;
                $month = CarbonImmutable::parse($occurrence->date->toDateString())->startOfMonth();
                $key = $month->format('Y-m');
                $eligible[$key] ??= $this->hasPaidMembership($client, $month) && ! $this->usedInMonth($client, $month);

                if (! $eligible[$key] || ! $occurrence->startsAtMoment()->isAfter($now) || $this->isBooked($occurrence, $client)) {
                    return null;
                }

                $available = $this->available($offer);

                return $available > 0 ? ['offer' => $offer, 'occurrence' => $occurrence, 'available' => $available] : null;
            })
            ->filter()
            ->sortBy(fn (array $row) => $row['occurrence']->startsAtMoment()->getTimestamp())
            ->values();
    }

    /**
     * Klientka bierze prezent.
     *
     * @throws DomainException z komunikatem dla klientki
     */
    public function claim(Client $client, GiftOffer $offer): Reservation
    {
        return DB::transaction(function () use ($client, $offer): Reservation {
            // blokada zajęć — dwie osoby nie wezmą ostatniego prezentu / miejsca naraz
            $occurrence = ClassSchedule::query()->whereKey($offer->class_schedule_id)->lockForUpdate()
                ->with(['classGroup', 'reservations'])->firstOrFail();
            $month = CarbonImmutable::parse($occurrence->date->toDateString())->startOfMonth();

            if ($occurrence->status === ClassOccurrenceStatus::Cancelled) {
                throw new DomainException('Te zajęcia zostały odwołane.');
            }
            if (! $occurrence->startsAtMoment()->isFuture()) {
                throw new DomainException('Te zajęcia już się zaczęły.');
            }
            if ($this->isBooked($occurrence, $client)) {
                throw new DomainException('Jesteś już zapisana na te zajęcia.');
            }
            if (! $this->hasPaidMembership($client, $month)) {
                throw new DomainException('Prezenty są dla dziewczyn z opłaconym karnetem na ten miesiąc.');
            }
            if ($this->usedInMonth($client, $month)) {
                throw new DomainException('W tym miesiącu wzięłaś już wejście prezentowe.');
            }
            if ($this->available($offer->fresh()) <= 0) {
                throw new DomainException('Ups, prezenty na te zajęcia już się skończyły.');
            }

            $type = $this->singleEntries->extraType() ?? throw new DomainException('Prezenty są teraz niedostępne — napisz do studia przez „Pomoc”.');

            $membership = $client->memberships()->create([
                'membership_type_id' => $type->id,
                'price_locked' => 0,
                'start_date' => $month->toDateString(),
                'end_date' => $month->endOfMonth()->toDateString(),
                'entries_remaining' => 1,
                'gift_offer_id' => $offer->id,
                'admin_note' => self::NOTE,
            ]);

            Payment::create([
                'client_id' => $client->id,
                'membership_id' => $membership->id,
                'amount' => 0,
                'reported_date' => now()->toDateString(),
                'settled_date' => now()->toDateString(),
                'status' => PaymentStatus::Settled,
                'transfer_title' => self::NOTE,
                'method' => null,
            ]);

            $attributes = [
                'client_id' => $client->id,
                'class_schedule_id' => $occurrence->id,
                'membership_id' => $membership->id,
                'status' => ReservationStatus::Confirmed,
                'kind' => ReservationKind::OpenEntry,
                'late_release' => false,
                'makeup_credit_id' => null,
                'reported_at' => now(),
                'confirmed_at' => now(),
            ];

            // unikalność (klientka, zajęcia): wcześniej zwolniony wiersz na tym terminie — używamy ponownie
            $existing = $occurrence->reservations->firstWhere('client_id', $client->id);
            $existing ? $existing->update($attributes) : $existing = Reservation::create($attributes);

            return $existing;
        });
    }

    /**
     * Majka ustawia liczbę prezentów na zajęciach (0 = wyłącza).
     *
     * @throws DomainException z komunikatem dla Majki
     */
    public function setOffer(ClassSchedule $occurrence, int $total): ?GiftOffer
    {
        $occurrence->loadMissing(['classGroup', 'reservations']);
        $offer = GiftOffer::query()->firstWhere('class_schedule_id', $occurrence->id);
        $taken = $offer ? $this->taken($offer) : 0;

        if ($occurrence->status === ClassOccurrenceStatus::Cancelled) {
            throw new DomainException('Zajęcia są odwołane.');
        }
        if (! $occurrence->startsAtMoment()->isFuture()) {
            throw new DomainException('Te zajęcia już się zaczęły.');
        }
        if ($total < $taken) {
            throw new DomainException("Prezenty wzięło już {$taken} ".($taken === 1 ? 'osoba' : 'osób').' — nie można ustawić mniej.');
        }

        $free = $this->freeSpots->freeSeats($occurrence);
        if ($total - $taken > $free) {
            throw new DomainException("Na tych zajęciach jest tylko {$free} ".($free === 1 ? 'wolne miejsce' : 'wolnych miejsc').' — można dać najwyżej '.($taken + $free).'.');
        }

        if ($total === 0) {
            if ($offer && $taken === 0) {
                $offer->delete();

                return null;
            }

            return $offer;
        }

        return GiftOffer::query()->updateOrCreate(['class_schedule_id' => $occurrence->id], ['total' => $total]);
    }

    /** Zapis „zużywa” prezent: zajęte miejsce albo zwolnione za późno. */
    private function countsAsUsed($query): void
    {
        $query->whereIn('status', [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::MadeUp])
            ->orWhere(fn ($q) => $q->where('status', ReservationStatus::Released)->where('late_release', true));
    }

    private function isBooked(ClassSchedule $occurrence, Client $client): bool
    {
        return $occurrence->reservations->contains(fn (Reservation $r) => $r->client_id === $client->id
            && in_array($r->status, [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::Waitlist, ReservationStatus::MadeUp], true));
    }
}
