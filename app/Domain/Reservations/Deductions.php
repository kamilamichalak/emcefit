<?php

namespace App\Domain\Reservations;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Memberships\Enums\ValidityPeriodType;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Odliczenia za zajęcia odwołane przez studio (od 2027, plan zaakceptowany przez Majkę 7.12.2026).
 *
 * - Odwołanie (nie święto), po którym w karnecie zostaje mniej zajęć niż „pełne tygodnie”
 *   (karnet miesięczny: 4 tygodnie × zajęcia w tygodniu; krótszy: jego tygodnie × zajęcia),
 *   daje przy odrobieniu kwotę odliczenia: cena karnetu : pełne zajęcia, w górę do pełnych zł.
 *   Odliczenie przysługuje najwyżej za tyle odwołań, ile brakuje do pełnych tygodni.
 * - Klientka może sama zamienić odrobienie na odliczenie; niewykorzystane odrobienie zamienia
 *   się samo po terminie ważności (30 dni). Tylko przy opłaconym karnecie.
 * - Odliczenie odejmuje się od ceny najbliższego zapisu; bez zapisu przez 2 kolejne miesiące
 *   trafia na listę „Do zwrotu” u Majki.
 * - Święta, własne nieobecności, karnety otwarte i bez limitu — bez odliczeń.
 */
final class Deductions
{
    /** Ile miesięcy po zamianie czekamy na zapis, zanim odliczenie trafi na listę „Do zwrotu”. */
    public const REFUND_AFTER_MONTHS = 2;

    /** Liczba zajęć w „pełnych tygodniach” karnetu — null, gdy karnet nie daje odliczeń. */
    public function fullClasses(Membership $membership): ?int
    {
        $type = $membership->membershipType;

        if ($type->mode !== MembershipMode::Closed || ! $type->sessions_per_week) {
            return null;
        }

        $weeks = $type->validity_period_type === ValidityPeriodType::WeeksFromFirstEntry
            ? (int) $type->validity_period_value
            : 4;

        return $weeks * (int) $type->sessions_per_week;
    }

    /** Kwota odliczenia za jedne zajęcia (w górę do pełnych zł) — null, gdy karnet nie daje odliczeń. */
    public function amountPerClass(Membership $membership): ?float
    {
        $full = $this->fullClasses($membership);

        return $full ? (float) ceil($this->basePrice($membership) / $full) : null;
    }

    /** Cena karnetu przed odjęciem odliczeń z wcześniejszych miesięcy. */
    public function basePrice(Membership $membership): float
    {
        return (float) $membership->price_locked
            + (float) MakeupCredit::query()->where('deduction_membership_id', $membership->id)->sum('deduction_amount');
    }

    /**
     * Przelicza, które odrobienia za odwołania w tym karnecie dają prawo do odliczenia.
     * Wywoływane po odwołaniu/przywróceniu zajęć i po zapisie. Nie rusza odliczeń już zamienionych.
     */
    public function assign(Membership $membership): void
    {
        $membership->loadMissing(['membershipType', 'reservations.classSchedule', 'reservations.makeupCredit']);

        if (! MakeupRules::appliesTo(CarbonImmutable::parse($membership->start_date))) {
            return;
        }

        $full = $this->fullClasses($membership);
        $fixed = $membership->reservations->where('kind', ReservationKind::Fixed);

        $studioCredits = $fixed
            ->filter(fn (Reservation $r) => $r->classSchedule->status === ClassOccurrenceStatus::Cancelled
                && ! $r->classSchedule->holiday
                && $r->makeupCredit !== null
                // tylko odrobienie dane przez studio (z datą ważności 30 dni); kto zwolnił miejsce
                // przed odwołaniem, ma swoje zwykłe odrobienie — bez prawa do odliczenia (Maja 21.12)
                && $r->makeupCredit->valid_until !== null)
            ->sortBy(fn (Reservation $r) => $r->classSchedule->date->toDateString().$r->classSchedule->start_time)
            ->map(fn (Reservation $r) => $r->makeupCredit)
            ->values();

        if ($full === null) {
            $studioCredits->each(fn (MakeupCredit $c) => $c->deducted_at ? null : $c->update(['deduction_amount' => null]));

            return;
        }

        $held = $fixed->filter(fn (Reservation $r) => $r->classSchedule->status !== ClassOccurrenceStatus::Cancelled)->count();
        $deficit = max(0, $full - $held);
        $amount = $this->amountPerClass($membership);

        // zamienione wcześniej zajmują swoje miejsce w limicie
        $slots = $deficit - $studioCredits->whereNotNull('deducted_at')->count();

        foreach ($studioCredits->whereNull('deducted_at') as $credit) {
            $eligible = $slots > 0 && ! $credit->used;
            $credit->update(['deduction_amount' => $eligible ? $amount : null]);
            $slots -= $eligible ? 1 : 0;
        }
    }

    /** Czy klientka może teraz zamienić to odrobienie na odliczenie. */
    public function canConvert(MakeupCredit $credit): bool
    {
        return $credit->deduction_amount !== null
            && ! $credit->used
            && $credit->deducted_at === null
            && ! $credit->isAwaitingPayment();
    }

    /** Zamiana odrobienia na odliczenie (klik klientki albo po terminie ważności). */
    public function convert(MakeupCredit $credit): bool
    {
        if (! $this->canConvert($credit)) {
            return false;
        }

        $credit->update(['used' => true, 'deducted_at' => now()]);

        return true;
    }

    /**
     * Niewykorzystane odrobienia z prawem do odliczenia, którym minęła ważność → odliczenie.
     * Bez crona: wywoływane przy wejściu na strony klientki, panelu i przy zapisie.
     */
    public function convertExpired(?Client $client = null): int
    {
        $query = MakeupCredit::query()
            ->whereNotNull('deduction_amount')
            ->where('used', false)
            ->whereNull('deducted_at')
            ->whereDate('valid_until', '<', now()->toDateString())
            ->with('sourceReservation.membership.payments');

        if ($client) {
            $query->where('client_id', $client->id);
        }

        return $query->get()->filter(fn (MakeupCredit $c) => $this->convert($c))->count();
    }

    /**
     * Odliczenia czekające na odjęcie przy zapisie (zamienione, nieodjęte, niezwrócone).
     *
     * @return Collection<int, MakeupCredit>
     */
    public function pending(Client $client): Collection
    {
        return $client->makeupCredits()
            ->whereNotNull('deducted_at')
            ->whereNull('deduction_membership_id')
            ->whereNull('refunded_at')
            ->orderBy('deducted_at')
            ->get();
    }

    public function pendingTotal(Client $client): float
    {
        return (float) $this->pending($client)->sum('deduction_amount');
    }

    /**
     * Odejmuje czekające odliczenia od ceny nowego karnetu. Cena nie spada do zera —
     * odliczenie, które by ją wyzerowało, czeka na kolejny zapis.
     *
     * @return float odjęta kwota
     */
    public function applyTo(Membership $membership): float
    {
        $client = $membership->client;
        $this->convertExpired($client);

        $price = (float) $membership->price_locked;
        $applied = 0.0;

        foreach ($this->pending($client) as $credit) {
            $amount = (float) $credit->deduction_amount;

            if ($price - $applied - $amount <= 0) {
                break;
            }

            $credit->update(['deduction_membership_id' => $membership->id]);
            $applied += $amount;
        }

        if ($applied > 0) {
            $membership->update(['price_locked' => $price - $applied]);
        }

        return $applied;
    }

    /**
     * Odliczenia do zwrotu: klientka nie zapisała się przez REFUND_AFTER_MONTHS miesiące po zamianie.
     *
     * @return Collection<int, MakeupCredit>
     */
    public function refundsDue(): Collection
    {
        $this->convertExpired();

        return MakeupCredit::query()
            ->whereNotNull('deducted_at')
            ->whereNull('deduction_membership_id')
            ->whereNull('refunded_at')
            ->with(['client.user', 'sourceReservation.classSchedule.classGroup.classType'])
            ->get()
            ->filter(fn (MakeupCredit $c) => CarbonImmutable::parse($c->deducted_at)
                ->addMonthsNoOverflow(self::REFUND_AFTER_MONTHS)->endOfMonth()->isPast())
            ->values();
    }
}
