<?php

namespace App\Domain\Reservations;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Memberships\Enums\ValidityPeriodType;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Zajmowanie wolnych miejsc: co klientce przysługuje (odrobienia, wejścia z karnetu
 * otwartego) i na jakie zajęcia może się jeszcze zapisać.
 *
 * Zasady (ustalone z Kamilą 17.11.2026):
 * - odrobienie: dowolne zajęcia z wolnym miejscem w bieżącym miesiącu, do startu zajęć;
 * - karnet otwarty: to samo, w okresie ważności karnetu, do wyczerpania wejść, także przed wpłatą;
 * - „wolne miejsce” = pojemność minus potwierdzeni minus czekający na płatność
 *   (ci drudzy mają pierwszeństwo — zapisali się na cały miesiąc).
 */
final class FreeSpots
{
    /** Statusy, które zajmują miejsce albo blokują ponowny zapis tej samej osoby. */
    private const ACTIVE = [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::Waitlist];

    /**
     * Odrobienie, którym można zająć miejsce na zajęciach o danym terminie — to, które
     * najwcześniej wygasa (najpierw miesięczne, potem z datą ważności).
     */
    public function makeupCreditFor(Client $client, CarbonImmutable $startsAt): ?MakeupCredit
    {
        return $client->makeupCredits()->available()
            ->with(['sourceReservation.classSchedule', 'client'])
            ->orderByRaw('valid_until is not null')->orderBy('valid_until')
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->first(fn (MakeupCredit $credit) => $credit->covers($startsAt));
    }

    /**
     * Do kiedy najwcześniej trzeba wykorzystać odrobienie (np. „31 grudnia”) — null, gdy brak.
     * Odrobienie miesięczne: koniec bieżącego miesiąca; za odwołanie przez studio (od 2027): data ważności.
     */
    public function makeupUntil(Client $client): ?string
    {
        $dates = $client->makeupCredits()->available()->get()
            ->map(fn (MakeupCredit $c) => $c->valid_until
                ? CarbonImmutable::parse($c->valid_until->toDateString())
                : CarbonImmutable::now()->endOfMonth()->startOfDay());

        return $dates->isEmpty() ? null : $dates->min()->locale('pl')->translatedFormat('j F');
    }

    /** Odrobienia czekające na zaksięgowanie wpłaty za karnet (zwolnienie przed wpłatą). */
    public function makeupAwaitingCount(Client $client): int
    {
        return $client->makeupCredits()->awaitingPayment()->count();
    }

    public function makeupCreditsCount(Client $client): int
    {
        return $client->makeupCredits()->available()->count();
    }

    /**
     * Pierwszy (najwcześniejszy) karnet otwarty, z którego klientka może teraz korzystać —
     * do wyświetlania „zostało N wejść”.
     *
     * @return array{membership: Membership, remaining: int, from: CarbonImmutable, to: CarbonImmutable}|null
     */
    public function openEntitlement(Client $client): ?array
    {
        return $this->openEntitlements($client)->first();
    }

    /**
     * Karnet otwarty obejmujący zajęcia w danym terminie (np. listopadowy na listopad,
     * grudniowy na grudzień — klientka może mieć oba naraz pod koniec miesiąca).
     *
     * @return array{membership: Membership, remaining: int, from: CarbonImmutable, to: CarbonImmutable}|null
     */
    public function openEntitlementFor(Client $client, CarbonImmutable $startsAt): ?array
    {
        return $this->openEntitlements($client)
            ->first(fn (array $open) => $startsAt->betweenIncluded($open['from'], $open['to']));
    }

    /**
     * Wszystkie karnety otwarte, z których klientka może teraz korzystać (z wolnymi
     * wejściami i niewygasłe), od najwcześniejszego.
     *
     * @return Collection<int, array{membership: Membership, remaining: int, from: CarbonImmutable, to: CarbonImmutable}>
     */
    public function openEntitlements(Client $client): Collection
    {
        $today = CarbonImmutable::today();

        return $client->memberships()
            // karnet otwarty i wejście jednorazowe (ważne w dniu zakupu: start = koniec)
            ->whereHas('membershipType', fn ($q) => $q->whereIn('mode', [MembershipMode::Open, MembershipMode::SingleEntry]))
            // prezent jest na jedne konkretne zajęcia — zwolniony nie wraca do klientki, tylko do puli prezentów
            ->whereNull('gift_offer_id')
            ->with(['membershipType', 'reservations.classSchedule'])
            ->orderBy('start_date')
            ->get()
            ->map(function (Membership $membership) use ($today): ?array {
                $used = $membership->reservations->filter(fn (Reservation $r) => $this->countsAsEntry($r));
                // pula wejść: z karnetu (pole „wejścia pozostałe”, np. gdy część wejść była przed systemem),
                // a gdy puste — z typu karnetu
                $pool = $membership->entries_remaining ?? (int) $membership->membershipType->entry_count;
                $remaining = $pool - $used->count();

                if ($remaining <= 0) {
                    return null;
                }

                [$from, $to] = $this->openWindow($membership, $used);

                return $to->lt($today) ? null : ['membership' => $membership, 'remaining' => $remaining, 'from' => $from, 'to' => $to];
            })
            ->filter()
            ->values();
    }

    /**
     * Wejście zużyte: zajęte miejsce albo zwolnione za późno (mniej niż 1 h przed).
     * Lista oczekujących nie zużywa wejścia — dopiero wskoczenie na zajęcia.
     */
    private function countsAsEntry(Reservation $reservation): bool
    {
        return $reservation->kind === ReservationKind::OpenEntry
            && (in_array($reservation->status, [ReservationStatus::Confirmed, ReservationStatus::PendingPayment, ReservationStatus::MadeUp], true)
                || ($reservation->status === ReservationStatus::Released && $reservation->late_release));
    }

    /**
     * Okres ważności karnetu otwartego. „X tygodni od pierwszego wejścia”: liczone od daty
     * pierwszych zajęć, na które się zapisała; dopóki nie ma żadnych — od dziś.
     *
     * @param  Collection<int, Reservation>  $used
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function openWindow(Membership $membership, Collection $used): array
    {
        $type = $membership->membershipType;
        $start = CarbonImmutable::parse($membership->start_date)->startOfDay();
        $from = $start->max(CarbonImmutable::today());

        if ($membership->end_date) {
            return [$from, CarbonImmutable::parse($membership->end_date)->endOfDay()];
        }

        // wejście jednorazowe bez daty końca — ważne tylko w dniu rozpoczęcia
        if ($type->mode === MembershipMode::SingleEntry) {
            return [$from, $start->endOfDay()];
        }

        if ($type->validity_period_type === ValidityPeriodType::WeeksFromFirstEntry) {
            $first = $used->map(fn (Reservation $r) => CarbonImmutable::parse($r->classSchedule->date))->min();
            $base = $first ?? $from;

            return [$from, $base->addWeeks((int) $type->validity_period_value)->subDay()->endOfDay()];
        }

        // miesiąc kalendarzowy (domyślnie)
        return [$from, $start->endOfMonth()];
    }

    /**
     * Zajęcia, na które klientka może teraz zająć miejsce, z informacją, z czego skorzysta.
     *
     * Pełne zajęcia też są na liście (`free` = 0) — można dopisać się do listy oczekujących.
     *
     * @return Collection<int, array{occurrence: ClassSchedule, free: int, waiting: int, kind: ReservationKind}>
     */
    public function available(Client $client): Collection
    {
        $now = CarbonImmutable::now();
        $credits = $this->makeupCreditsCount($client);
        $opens = $this->openEntitlements($client);

        if ($credits === 0 && $opens->isEmpty()) {
            return collect();
        }

        $creditList = $credits > 0
            ? $client->makeupCredits()->available()->with(['sourceReservation.classSchedule', 'client'])->get()
            : collect();

        $from = CarbonImmutable::today();
        $to = collect([$creditList->contains(fn (MakeupCredit $c) => $c->valid_until === null) ? $now->endOfMonth() : null])
            ->merge($creditList->pluck('valid_until')->filter()->map(fn ($d) => CarbonImmutable::parse($d->toDateString())->endOfDay()))
            ->merge($opens->pluck('to'))
            ->filter()->max();

        $occurrences = ClassSchedule::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->where('status', '!=', ClassOccurrenceStatus::Cancelled)
            ->with(['classGroup.classType', 'variant:id,name', 'reservations'])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get();

        return $occurrences
            ->map(function (ClassSchedule $occurrence) use ($client, $creditList, $opens, $now): ?array {
                $startsAt = $occurrence->startsAtMoment();

                if (! $startsAt->isAfter($now)) {
                    return null;
                }

                if ($occurrence->reservations->contains(fn (Reservation $r) => $r->client_id === $client->id && in_array($r->status, self::ACTIVE, true))) {
                    return null;
                }

                $free = $this->freeSeats($occurrence);
                $open = $opens->first(fn (array $o) => $startsAt->betweenIncluded($o['from'], $o['to']));
                $credit = $creditList->first(fn (MakeupCredit $c) => $c->covers($startsAt));
                $kind = $this->kindFor($startsAt, $credit, $open);

                if ($kind === null) {
                    return null;
                }

                $waiting = $occurrence->reservations->where('status', ReservationStatus::Waitlist)->count();

                return ['occurrence' => $occurrence, 'free' => $free, 'waiting' => $waiting, 'kind' => $kind];
            })
            ->filter()
            ->values();
    }

    /**
     * Z czego skorzysta zapis na zajęcia w danym terminie: najpierw odrobienie (wygasa
     * najwcześniej), potem wejście z karnetu otwartego.
     *
     * @param  array{membership: Membership, remaining: int, from: CarbonImmutable, to: CarbonImmutable}|null  $open
     */
    public function kindFor(CarbonImmutable $startsAt, ?MakeupCredit $credit, ?array $open): ?ReservationKind
    {
        if ($credit !== null && $credit->covers($startsAt)) {
            return ReservationKind::Makeup;
        }

        if ($open !== null && $startsAt->betweenIncluded($open['from'], $open['to'])) {
            return ReservationKind::OpenEntry;
        }

        return null;
    }

    public function freeSeats(ClassSchedule $occurrence): int
    {
        $taken = $occurrence->reservations
            ->whereIn('status', [ReservationStatus::Confirmed, ReservationStatus::PendingPayment])
            ->count();

        // przed startem miesiąca trzymamy miejsca stałych uczestniczek z poprzedniego miesiąca
        $held = app(SeatHolds::class)->count($occurrence->classGroup, CarbonImmutable::parse($occurrence->date->toDateString()));

        return max(0, $occurrence->classGroup->capacity - $taken - $held);
    }

    /**
     * Gdy klientce skończyły się odrobienia albo wejścia, zdejmuje ją z list oczekujących,
     * na które dopisała się w ich ramach (i tak nie mogłaby wskoczyć).
     */
    public function dropStaleWaitlists(Client $client): void
    {
        $kinds = [];

        if ($this->makeupCreditsCount($client) === 0) {
            $kinds[] = ReservationKind::Makeup;
        }

        if ($this->openEntitlement($client) === null) {
            $kinds[] = ReservationKind::OpenEntry;
        }

        if ($kinds === []) {
            return;
        }

        Reservation::query()
            ->where('client_id', $client->id)
            ->where('status', ReservationStatus::Waitlist)
            ->whereIn('kind', $kinds)
            ->update(['status' => ReservationStatus::Released]);
    }
}
