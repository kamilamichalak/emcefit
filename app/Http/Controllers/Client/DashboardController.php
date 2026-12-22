<?php

namespace App\Http\Controllers\Client;

use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\FreeSpots;
use App\Domain\Reservations\Models\EnrollmentWindow;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Support\PaymentDeadline;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pierwszy ekran klientki: najbliższe zajęcia, karnet na ten miesiąc i jasne „co dalej”.
 */
class DashboardController extends Controller
{
    private const UPCOMING_LIMIT = 3;

    public function index(Request $request, FreeSpots $freeSpots): Response
    {
        $client = $request->user()->client;
        if ($client) {
            app(\App\Domain\Reservations\Deductions::class)->convertExpired($client);
        }
        $thisMonth = CarbonImmutable::today()->startOfMonth();
        $nextMonth = $thisMonth->addMonthNoOverflow();

        $memberships = $client
            ? $client->memberships()
                // + starsze karnety wciąż ważne (np. listopadowy otwarty z wejściami do 20.12)
                ->where(fn ($q) => $q->whereIn('start_date', [$thisMonth->toDateString(), $nextMonth->toDateString()])
                    ->orWhereDate('end_date', '>=', $thisMonth->toDateString()))
                ->with(['membershipType:id,name', 'payments', 'reservations.classSchedule.classGroup.classType:id,name,color,icon', 'reservations.classSchedule.variant:id,name', 'reservations.consumedCredit.sourceReservation.classSchedule.classGroup.classType', 'reservations.makeupCredit.consumer.classSchedule.classGroup.classType'])
                ->get()
            : collect();

        $next = $memberships->first(fn (Membership $m) => $m->start_date->equalTo($nextMonth));

        $upcoming = $memberships
            ->flatMap(fn (Membership $m) => $m->reservations)
            ->filter(fn (Reservation $r) => in_array($r->status, [
                ReservationStatus::Confirmed,
                ReservationStatus::PendingPayment,
                ReservationStatus::Waitlist,
            ], true) && $r->startsAt()->isFuture())
            ->sortBy(fn (Reservation $r) => $r->startsAt()->getTimestamp())
            ->take(self::UPCOMING_LIMIT)
            ->map(fn (Reservation $r): array => [
                'id' => $r->id,
                'date' => Str::ucfirst($r->classSchedule->date->translatedFormat('l, j F')),
                'start_time' => $r->classSchedule->startsAt(),
                'end_time' => CarbonImmutable::parse($r->classSchedule->start_time)
                    ->addMinutes($r->classSchedule->classGroup->duration_minutes)->format('H:i'),
                'type_name' => $r->classSchedule->classGroup->classType->name,
                'variant' => $r->classSchedule->variant?->name,
                'type_color' => $r->classSchedule->classGroup->classType->color,
                'type_icon' => $r->classSchedule->classGroup->classType->icon,
                'status' => $r->status->value,
                'status_label' => $r->status->label(),
                'makeup_for' => $r->makeupSourceLabel(),
                'starts_at' => $r->startsAt()->toIso8601String(),
                'kind' => $r->kind->value,
                'gift' => (bool) $r->membership?->isGift(),
                'class_cancelled' => $r->isClassCancelled(),
                'cancelled_note' => $r->cancelledNote(),
                'deduction' => $r->deductionOffer(),
                'cancellable' => $r->isReleasableByClient() && ! $r->isClassCancelled(),
                'leavable' => $r->status === ReservationStatus::Waitlist && $r->kind !== ReservationKind::Fixed && ! $r->isClassCancelled(),
            ])
            ->values();

        return Inertia::render('Client/Dashboard', [
            'firstName' => Str::before($request->user()->name, ' '),
            'announcement' => self::announcementFor($request->user()),
            'gifts' => \App\Http\Controllers\Client\GiftEntryController::present($client),
            'upcoming' => $upcoming,
            'next' => [
                'value' => $nextMonth->format('Y-m'),
                'label' => $nextMonth->translatedFormat('F'),
                'enrollment_open' => EnrollmentWindow::isOpenFor($nextMonth),
                'membership' => $next ? self::presentMembership($next, $nextMonth) : null,
            ],
            'pendingDeduction' => $client ? (int) app(\App\Domain\Reservations\Deductions::class)->pendingTotal($client) : 0,
            'makeupAwaiting' => $client ? app(\App\Domain\Reservations\FreeSpots::class)->makeupAwaitingCount($client) : 0,
            'makeupUntil' => $client ? app(\App\Domain\Reservations\FreeSpots::class)->makeupUntil($client) : null,
            'makeupCredits' => $client
                ? $client->makeupCredits()->available()->count()
                : 0,
            'openRemaining' => $client ? ($freeSpots->openEntitlement($client)['remaining'] ?? 0) : 0,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function presentMembership(Membership $membership, CarbonImmutable $month): array
    {
        return [
            'month_label' => $month->translatedFormat('F'),
            'type_name' => $membership->membershipType->name,
            'paid' => $membership->isPaid(),
            'payment_label' => $membership->isPaid()
                ? 'opłacony'
                : ($membership->hasPendingPayment() ? 'czeka na wpłatę' : 'do zapłaty'),
            'amount_due' => $membership->amountDue(),
            'deadline' => $membership->amountDue() > 0 ? PaymentDeadline::label($membership) : null,
        ];
    }

    /** Aktualny komunikat od studia, o ile klientka go nie zamknęła (spec §27). */
    public static function announcementFor(\App\Models\User $user): ?array
    {
        $announcement = \App\Domain\Club\Models\Announcement::current();

        if (! $announcement || $announcement->dismissedBy()->whereKey($user->id)->exists()) {
            return null;
        }

        return $announcement->present();
    }
}
