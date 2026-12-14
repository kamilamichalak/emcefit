<?php

namespace App\Domain\Reservations;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Wejścia jednorazowe kupowane przez klientkę (ustalone z Kamilą 14.12.2026):
 * - dowolne zajęcia z wolnym miejscem w danym miesiącu, kilka naraz;
 * - 40 zł, a 20 zł („dodatkowy trening”), gdy klientka ma karnet na ten miesiąc;
 * - wpłata najpóźniej na zajęciach (przelew albo gotówka);
 * - ważne do końca miesiąca: zwolnione ≥ 1 h przed zajęciami wraca i można wybrać inny
 *   termin w „Wolnych miejscach”, zwolnione później przepada (jak wejście z karnetu otwartego).
 *
 * Jeden zakup = jeden karnet typu „wejście jednorazowe” (pula = liczba wejść, cena = suma),
 * żeby Majka księgowała wpłatę za cały zakup naraz.
 */
final class SingleEntries
{
    public function __construct(private FreeSpots $freeSpots) {}

    /** Zwykłe wejście jednorazowe (droższy typ). */
    public function standardType(): ?MembershipType
    {
        return MembershipType::query()->where('mode', MembershipMode::SingleEntry)->orderByDesc('price')->first();
    }

    /** Dodatkowy trening przy karnecie (tańszy typ; gdy jest tylko jeden typ — ten sam). */
    public function extraType(): ?MembershipType
    {
        return MembershipType::query()->where('mode', MembershipMode::SingleEntry)->orderBy('price')->first();
    }

    /** Czy klientka ma w tym miesiącu karnet (stały, otwarty, bez limitu) — wtedy cena „dodatkowego treningu”. */
    public function hasRegularMembership(Client $client, CarbonImmutable $month): bool
    {
        $start = $month->startOfMonth()->toDateString();
        $end = $month->endOfMonth()->toDateString();

        return $client->memberships()->regular()
            ->where(fn ($q) => $q
                ->whereDate('start_date', $start)
                ->orWhere(fn ($q) => $q->whereDate('start_date', '<=', $end)->whereNotNull('end_date')->whereDate('end_date', '>=', $start)))
            ->exists();
    }

    public function typeFor(Client $client, CarbonImmutable $month): ?MembershipType
    {
        return $this->hasRegularMembership($client, $month) ? $this->extraType() : $this->standardType();
    }

    /**
     * Zajęcia w miesiącu, które klientka może kupić: jeszcze się nie zaczęły, nie są odwołane,
     * jest wolne miejsce i klientka nie jest już na nie zapisana.
     *
     * @return Collection<int, array{occurrence: ClassSchedule, free: int}>
     */
    public function available(Client $client, CarbonImmutable $month): Collection
    {
        $now = CarbonImmutable::now();
        $from = $month->startOfMonth()->max(CarbonImmutable::today());

        return ClassSchedule::query()
            ->whereBetween('date', [$from->toDateString(), $month->endOfMonth()->toDateString()])
            ->where('status', '!=', ClassOccurrenceStatus::Cancelled)
            ->with(['classGroup.classType', 'variant:id,name', 'reservations'])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->map(function (ClassSchedule $occurrence) use ($client, $now): ?array {
                if (! $occurrence->startsAtMoment()->isAfter($now) || $this->isBooked($occurrence, $client)) {
                    return null;
                }

                $free = $this->freeSpots->freeSeats($occurrence);

                return $free > 0 ? ['occurrence' => $occurrence, 'free' => $free] : null;
            })
            ->filter()
            ->values();
    }

    /**
     * Kupno wejść na wybrane zajęcia (jeden miesiąc). Wszystko albo nic.
     *
     * @param  list<int>  $occurrenceIds
     *
     * @throws DomainException z komunikatem dla klientki
     */
    public function purchase(Client $client, CarbonImmutable $month, array $occurrenceIds): Membership
    {
        $occurrenceIds = array_values(array_unique(array_map('intval', $occurrenceIds)));

        if ($occurrenceIds === []) {
            throw new DomainException('Wybierz co najmniej jedne zajęcia.');
        }

        $type = $this->typeFor($client, $month);

        if ($type === null) {
            throw new DomainException('Wejścia jednorazowe są teraz niedostępne — napisz do studia przez „Pomoc”.');
        }

        return DB::transaction(function () use ($client, $month, $occurrenceIds, $type): Membership {
            // blokada wierszy zajęć — dwie osoby nie zajmą ostatniego miejsca naraz
            $occurrences = ClassSchedule::query()
                ->whereIn('id', $occurrenceIds)
                ->lockForUpdate()
                ->with(['classGroup', 'reservations'])
                ->get();

            if ($occurrences->count() !== count($occurrenceIds)) {
                throw new DomainException('Nie znaleziono wybranych zajęć — odśwież stronę.');
            }

            foreach ($occurrences as $occurrence) {
                $when = $occurrence->date->translatedFormat('j F').', '.$occurrence->startsAt();

                if (! $occurrence->date->isSameMonth($month)) {
                    throw new DomainException("Zajęcia {$when} są w innym miesiącu.");
                }

                if ($occurrence->status === ClassOccurrenceStatus::Cancelled) {
                    throw new DomainException("Zajęcia {$when} zostały odwołane.");
                }

                if (! $occurrence->startsAtMoment()->isFuture()) {
                    throw new DomainException("Zajęcia {$when} już się zaczęły.");
                }

                if ($this->isBooked($occurrence, $client)) {
                    throw new DomainException("Jesteś już zapisana na zajęcia {$when}.");
                }

                if ($this->freeSpots->freeSeats($occurrence) <= 0) {
                    throw new DomainException("Na zajęciach {$when} nie ma już wolnego miejsca — odśwież stronę i wybierz inne.");
                }
            }

            $count = $occurrences->count();

            $membership = $client->memberships()->create([
                'membership_type_id' => $type->id,
                'price_locked' => round((float) $type->price * $count, 2),
                'start_date' => $month->startOfMonth()->toDateString(),
                'end_date' => $month->endOfMonth()->toDateString(),
                'entries_remaining' => $count,
            ]);

            foreach ($occurrences as $occurrence) {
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
                $existing ? $existing->update($attributes) : Reservation::create($attributes);
            }

            return $membership;
        });
    }

    /**
     * Do kiedy zapłacić za wejścia jednorazowe: najpóźniej na pierwszych zajęciach z tego zakupu.
     */
    public static function paymentDeadline(Membership $membership): CarbonImmutable
    {
        $first = $membership->reservations()
            ->where('reservations.kind', ReservationKind::OpenEntry)
            ->whereIn('reservations.status', [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::MadeUp])
            ->join('class_schedule', 'class_schedule.id', '=', 'reservations.class_schedule_id')
            ->min('class_schedule.date');

        return CarbonImmutable::parse($first ?? $membership->end_date ?? $membership->start_date);
    }

    private function isBooked(ClassSchedule $occurrence, Client $client): bool
    {
        return $occurrence->reservations->contains(fn (Reservation $r) => $r->client_id === $client->id
            && in_array($r->status, [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::Waitlist], true));
    }
}
