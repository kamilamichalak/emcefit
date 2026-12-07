<?php

namespace App\Domain\Reservations\Actions;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Deductions;
use App\Domain\Reservations\MakeupRules;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SubmitEnrollment
{
    /**
     * Zgłoszenie chęci udziału na miesiąc kalendarzowy (abonament zamknięty):
     * membership + wpisy membership_class_groups + rezerwacja na każde wystąpienie
     * wybranych zajęć. Wystąpienie odwołane przez klub LUB oznaczone przez klienta
     * jako nieobecność => rezerwacja `zwolnione` + `makeup_credit`.
     *
     * Płatności NIE dotykamy — admin ręcznie księguje wpłatę (Faza 1).
     *
     * Dla krótszego wariantu (Prompt 10e) `firstEntryDate`/`endDate` zawężają okres
     * karnetu do [pierwsze "będę" .. ostatnie "będę"]; rezerwacje powstają tylko dla
     * wystąpień w tym oknie (pominięte skrajne tygodnie nie dają ani rezerwacji, ani
     * makeup_credit). Dla wariantu miesięcznego oba są null → całe okno miesiąca.
     *
     * @param  list<int>  $classGroupIds
     * @param  list<int>  $absentScheduleIds  wystąpienia (class_schedule.id) z planowaną nieobecnością
     * @param  int|null  $registeredById  admin/trener zapisujący klienta (Prompt 17); null = samozapis
     */
    public function handle(
        Client $client,
        MembershipType $type,
        CarbonImmutable $month,
        array $classGroupIds,
        array $absentScheduleIds,
        ?CarbonImmutable $firstEntryDate = null,
        ?CarbonImmutable $endDate = null,
        ?int $registeredById = null,
    ): Membership {
        return DB::transaction(function () use ($client, $type, $month, $classGroupIds, $absentScheduleIds, $firstEntryDate, $endDate, $registeredById): Membership {
            $windowStart = ($firstEntryDate ?? $month->startOfMonth())->toDateString();
            $windowEnd = ($endDate ?? $month->endOfMonth())->toDateString();

            $membership = $client->memberships()->create([
                'membership_type_id' => $type->id,
                // migawka ceny na moment zapisu (Prompt 11a) — uwzględnia krótszy wariant z 10e
                'price_locked' => $type->price,
                'registered_by_id' => $registeredById,
                'start_date' => $month->startOfMonth()->toDateString(),
                'first_entry_date' => $firstEntryDate?->toDateString(),
                'end_date' => $windowEnd,
            ]);

            $membership->classGroups()->attach($classGroupIds);

            // Prompt 10h: minione wystąpienia nie tworzą rezerwacji (klient nie mógł ich wybrać)
            $windowStart = max($windowStart, CarbonImmutable::today()->toDateString());

            $occurrences = ClassSchedule::query()
                ->whereIn('class_group_id', $classGroupIds)
                ->whereBetween('date', [$windowStart, $windowEnd])
                ->get();

            $absent = array_flip($absentScheduleIds);
            $now = now();

            // tygodnie, w których klientka będzie choć raz — przy tańszym karnecie (krótszy wariant)
            // nieobecność w tygodniu bez żadnej obecności nie daje odrobienia (zasady od 2027)
            $attendedWeeks = $occurrences
                ->reject(fn (ClassSchedule $o) => $o->status === ClassOccurrenceStatus::Cancelled || isset($absent[$o->id]))
                ->map(fn (ClassSchedule $o) => CarbonImmutable::parse($o->date->toDateString())->startOfWeek()->toDateString())
                ->unique()->flip();
            $shortened = $firstEntryDate !== null;

            foreach ($occurrences as $occurrence) {
                $clubCancelled = $occurrence->status === ClassOccurrenceStatus::Cancelled;
                $skipped = $clubCancelled || isset($absent[$occurrence->id]);

                $reservation = Reservation::create([
                    'client_id' => $client->id,
                    'class_schedule_id' => $occurrence->id,
                    'membership_id' => $membership->id,
                    'status' => $skipped ? ReservationStatus::Released : ReservationStatus::PendingPayment,
                    'reported_at' => $now,
                ]);

                $weekPaidLess = $shortened
                    && ! $clubCancelled
                    && MakeupRules::appliesTo($occurrence->date)
                    && ! isset($attendedWeeks[CarbonImmutable::parse($occurrence->date->toDateString())->startOfWeek()->toDateString()]);

                if ($skipped && ! $weekPaidLess) {
                    $credit = new MakeupCredit([
                        'client_id' => $client->id,
                        'source_reservation_id' => $reservation->id,
                        'used' => false,
                        ...($clubCancelled
                            ? MakeupRules::studioCancellation($occurrence->date)
                            : ['expires_end_of_month' => true, 'valid_until' => null]),
                    ]);
                    // odrobienie ważne w miesiącu zajęć, nie w miesiącu, w którym się zapisała
                    $credit->created_at = CarbonImmutable::now()->max(CarbonImmutable::parse($occurrence->date->toDateString())->startOfMonth());
                    $credit->save();
                }
            }

            // odliczenia (od 2027): prawo do odliczenia za odwołania w tym karnecie + odjęcie
            // czekających odliczeń z poprzednich miesięcy od ceny
            $deductions = app(Deductions::class);
            $deductions->assign($membership);
            $deductions->applyTo($membership);

            return $membership->load(['membershipType', 'classGroups.classType', 'reservations']);
        });
    }
}
