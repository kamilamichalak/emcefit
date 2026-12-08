<?php

namespace App\Http\Controllers\Client;

use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\FreeSpots;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Http\Controllers\Concerns\ResolvesMonth;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MyClassesController extends Controller
{
    use ResolvesMonth;

    public function index(Request $request, FreeSpots $freeSpots): Response
    {
        $client = $request->user()->client;
        if ($client) {
            app(\App\Domain\Reservations\Deductions::class)->convertExpired($client);
        }
        $month = $this->targetMonth($request->query('month'));

        $membership = $client?->memberships()
            ->whereDate('start_date', $month->startOfMonth()->toDateString())
            ->with([
                'membershipType:id,name,price',
                'classGroups.classType:id,name,color,icon',
                'payments',
                'reservations.classSchedule.classGroup.classType:id,name,color,icon',
                'reservations.classSchedule.variant:id,name',
                'reservations.consumedCredit.sourceReservation.classSchedule.classGroup.classType',
                'reservations.makeupCredit.consumer.classSchedule.classGroup.classType',
            ])
            ->first()
            // brak karnetu na ten miesiąc, ale starszy (np. listopadowy otwarty) jest jeszcze ważny
            ?? $client?->memberships()
                ->whereDate('start_date', '<', $month->startOfMonth()->toDateString())
                ->whereDate('end_date', '>=', $month->startOfMonth()->toDateString())
                ->with([
                    'membershipType:id,name,price',
                    'classGroups.classType:id,name,color,icon',
                    'payments',
                    'reservations.classSchedule.classGroup.classType:id,name,color,icon',
                'reservations.classSchedule.variant:id,name',
                    'reservations.consumedCredit.sourceReservation.classSchedule.classGroup.classType',
                    'reservations.makeupCredit.consumer.classSchedule.classGroup.classType',
                ])
                ->latest('start_date')
                ->first();

        return Inertia::render('Client/MyClasses', [
            'month' => ['value' => $month->format('Y-m'), 'label' => $month->translatedFormat('F Y')],
            'monthOptions' => $this->monthOptions(),
            'pendingDeduction' => $client ? (int) app(\App\Domain\Reservations\Deductions::class)->pendingTotal($client) : 0,
            'makeupAwaiting' => $client ? app(\App\Domain\Reservations\FreeSpots::class)->makeupAwaitingCount($client) : 0,
            'makeupUntil' => $client ? app(\App\Domain\Reservations\FreeSpots::class)->makeupUntil($client) : null,
            'makeupCredits' => $client
                ? $client->makeupCredits()->available()->count()
                : 0,
            'openRemaining' => $client ? ($freeSpots->openEntitlement($client)['remaining'] ?? 0) : 0,
            'membership' => $membership ? $this->presentMembership(
                $membership,
                $this->otherMonthReservations($client, $membership, $month),
                $membership->start_date->lt($month->startOfMonth()) ? $month : null,
            ) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Zajęcia w tym miesiącu zapisane z innego karnetu — np. wejście z listopadowego
     * karnetu otwartego, ważnego jeszcze w grudniu (zgłoszenie 7.12.2026).
     *
     * @return \Illuminate\Support\Collection<int, Reservation>
     */
    private function otherMonthReservations(\App\Domain\Clients\Models\Client $client, Membership $membership, CarbonImmutable $month): \Illuminate\Support\Collection
    {
        return Reservation::query()
            ->where('client_id', $client->id)
            ->where('membership_id', '!=', $membership->id)
            ->whereHas('classSchedule', fn ($q) => $q->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]))
            ->with([
                'membership.payments',
                'classSchedule.classGroup.classType:id,name,color,icon',
                'classSchedule.variant:id,name',
                'consumedCredit.sourceReservation.classSchedule.classGroup.classType',
                'makeupCredit.consumer.classSchedule.classGroup.classType',
            ])
            ->get();
    }

    private function presentMembership(Membership $membership, ?\Illuminate\Support\Collection $extra = null, ?CarbonImmutable $inMonth = null): array
    {
        return [
            'type_name' => $membership->membershipType->name,
            'price' => $membership->price_locked,
            'start_date' => $membership->start_date->toDateString(),
            'end_date' => $membership->end_date?->toDateString(),
            'payment_status' => $membership->isPaid()
                ? 'zaksiegowana'
                : ($membership->hasPendingPayment() ? 'oczekuje' : 'brak'),
            'payment_status_label' => $membership->isPaid()
                ? 'Zaksięgowana'
                : ($membership->hasPendingPayment() ? 'Oczekuje na zaksięgowanie' : 'Brak zarejestrowanej płatności'),
            'classes' => $membership->classGroups
                // Prompt 16d: kolejność dni tygodnia od poniedziałku
                ->sortBy(fn (ClassGroup $group): string => sprintf('%d %s', $group->weekday->value, $group->start_time))
                ->map(fn (ClassGroup $group): array => [
                    'weekday_label' => $group->weekday->shortLabel(),
                    'start_time' => $group->startsAt(),
                    'end_time' => $group->endsAt(),
                    'type_name' => $group->classType->name,
                    'type_color' => $group->classType->color,
                    'type_icon' => $group->classType->icon,
                ])->values(),
            'reservations' => $membership->reservations
                // karnet z poprzedniego miesiąca — tylko zajęcia z oglądanego miesiąca
                ->when($inMonth !== null, fn ($rs) => $rs->filter(fn (Reservation $r) => $r->classSchedule->date->isSameMonth($inMonth)))
                ->concat($extra ?? [])
                ->sortBy(fn (Reservation $reservation) => $reservation->classSchedule->date->toDateString().$reservation->classSchedule->start_time)
                ->map(function (Reservation $reservation): array {
                    $startsAt = $reservation->startsAt();

                    return [
                        'id' => $reservation->id,
                        'date' => Str::ucfirst($reservation->classSchedule->date->translatedFormat('D, j F')),
                        'start_time' => $reservation->classSchedule->startsAt(),
                        'starts_at' => $startsAt->toIso8601String(),
                        'is_past' => $startsAt->isPast(),
                        'type_name' => $reservation->classSchedule->classGroup->classType->name,
                        'variant' => $reservation->classSchedule->variant?->name,
                        'type_color' => $reservation->classSchedule->classGroup->classType->color,
                        'type_icon' => $reservation->classSchedule->classGroup->classType->icon,
                        'status' => $reservation->status->value,
                        'status_label' => $reservation->status->label(),
                        'kind' => $reservation->kind->value,
                        'makeup_for' => $reservation->makeupSourceLabel(),
                        'release_note' => $reservation->releaseNote() ?? $reservation->cancelledNote(),
                        'deduction' => $reservation->deductionOffer(),
                        'class_cancelled' => $reservation->isClassCancelled() && $reservation->status !== ReservationStatus::Released,
                        'cancellable' => $reservation->isReleasableByClient()
                            && ! $reservation->isClassCancelled()
                            && $startsAt->isFuture(),
                        'leavable' => $reservation->status === ReservationStatus::Waitlist
                            && $reservation->kind !== ReservationKind::Fixed
                            && ! $reservation->isClassCancelled()
                            && $startsAt->isFuture(),
                    ];
                })->values(),
        ];
    }

    private function targetMonth(mixed $input): CarbonImmutable
    {
        $thisMonth = CarbonImmutable::today()->startOfMonth();
        $nextMonth = $thisMonth->addMonthNoOverflow();

        return $this->resolveMonth($input)->equalTo($nextMonth) ? $nextMonth : $thisMonth;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function monthOptions(): array
    {
        $thisMonth = CarbonImmutable::today()->startOfMonth();
        $nextMonth = $thisMonth->addMonthNoOverflow();

        return [
            ['value' => $thisMonth->format('Y-m'), 'label' => $thisMonth->translatedFormat('F Y')],
            ['value' => $nextMonth->format('Y-m'), 'label' => $nextMonth->translatedFormat('F Y')],
        ];
    }
}
