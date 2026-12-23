<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Reservations\Actions\NotifyEnrollmentOpened;
use App\Domain\Reservations\Actions\SetEnrollmentWindow;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\EnrollmentWindow;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Actions\CancelClassOccurrence;
use App\Domain\Scheduling\Actions\GenerateMonthlySchedule;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Http\Controllers\Concerns\ResolvesMonth;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CancelClassOccurrenceRequest;
use App\Http\Requests\Admin\GenerateMonthlyScheduleRequest;
use App\Http\Requests\Admin\SetEnrollmentWindowRequest;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ScheduleController extends Controller
{
    private const MONTHS_LOCATIVE = ['styczniu', 'lutym', 'marcu', 'kwietniu', 'maju', 'czerwcu', 'lipcu', 'sierpniu', 'wrześniu', 'październiku', 'listopadzie', 'grudniu'];

    use ResolvesMonth;

    public function index(Request $request): Response
    {
        $month = $this->resolveMonth($request->query('month'));

        $occurrences = ClassSchedule::query()
            ->whereBetween('date', [
                $month->startOfMonth()->toDateString(),
                $month->endOfMonth()->toDateString(),
            ])
            ->with([
                'classGroup.classType:id,name,color,icon,has_variants',
                'classGroup.trainer.user:id,name',
                'variant:id,name',
                'reservations.client.user:id,name',
                'reservations.membership:id,gift_offer_id',
                'giftOffer',
                'reservations.consumedCredit.sourceReservation.classSchedule.classGroup.classType',
            ])
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->map(function (ClassSchedule $occurrence): array {
                $start = Carbon::parse($occurrence->start_time);

                $reservations = $this->presentReservations($occurrence->reservations);

                return [
                    'id' => $occurrence->id,
                    'date' => $occurrence->date->toDateString(),
                    'start_time' => $start->format('H:i'),
                    'end_time' => $start->copy()->addMinutes($occurrence->classGroup->duration_minutes)->format('H:i'),
                    'status' => $occurrence->status->value,
                    'type_name' => $occurrence->classGroup->classType->name,
                    'type_color' => $occurrence->classGroup->classType->color,
                    'type_icon' => $occurrence->classGroup->classType->icon,
                    'trainer_name' => $occurrence->classGroup->trainer?->user?->name,
                    'capacity' => $occurrence->classGroup->capacity,
                    'cancellation_reason' => $occurrence->cancellation_reason,
                    'holiday' => $occurrence->holiday,
                    // warianty (np. TBC: „Duże piłki”) — tylko dla typów z biblioteką wariantów
                    'has_variants' => (bool) $occurrence->classGroup->classType->has_variants,
                    'variant_id' => $occurrence->class_variant_id,
                    'variant_name' => $occurrence->variant?->name,
                    // od 2027 przy odwołaniu pytamy, czy to święto (bez odliczeń); podpowiedź dla dni wolnych
                    'asks_holiday' => \App\Domain\Reservations\MakeupRules::appliesTo($occurrence->date),
                    'public_holiday' => \App\Support\PolishHolidays::is($occurrence->date),
                    'reservations' => $reservations,
                    'confirmed_count' => $reservations->where('status', ReservationStatus::Confirmed->value)->count(),
                    'waitlist_count' => $reservations->where('status', ReservationStatus::Waitlist->value)->count(),
                    // wejścia prezentowe (spec §28): ile Majka dała i ile wzięto
                    'gift_total' => $occurrence->giftOffer?->total ?? 0,
                    'gift_taken' => $occurrence->giftOffer ? app(\App\Domain\Reservations\GiftEntries::class)->taken($occurrence->giftOffer) : 0,
                    'free_seats' => app(\App\Domain\Reservations\FreeSpots::class)->freeSeats($occurrence),
                    'starts_in_future' => $occurrence->startsAtMoment()->isFuture(),
                ];
            });

        $withVariants = $occurrences->filter(fn (array $o) => $o['has_variants'] && $o['status'] !== \App\Domain\Scheduling\Enums\ClassOccurrenceStatus::Cancelled->value);
        $today = now(config('app.class_timezone', 'Europe/Warsaw'))->toDateString();
        $upcomingVariants = $withVariants->filter(fn (array $o) => $o['date'] >= $today);

        return Inertia::render('Admin/Schedule/Index', [
            'variants' => \App\Domain\Scheduling\Models\ClassVariant::query()->visible()->orderBy('name')->get(['id', 'name']),
            // zachęta „TBC w grudniu: 9 z 16 bez wariantu” — tylko gdy czegoś brakuje i miesiąc trwa
            // liczymy od dziś (czas polski) — brak wariantu przy minionych zajęciach już nie ma znaczenia
            'variantsMissing' => [
                'missing' => $upcomingVariants->whereNull('variant_id')->count(),
                'total' => $upcomingVariants->count(),
                'from' => $today,
                'month_locative' => self::MONTHS_LOCATIVE[$month->month - 1].' '.$month->year,
                'type_names' => $withVariants->pluck('type_name')->unique()->values(),
            ],
            'month' => $this->presentMonth($month),
            'occurrences' => $occurrences,
            'generated' => $occurrences->isNotEmpty(),
            // Kamila 23.12: gdy w miesiącu są już zapisy/karnety, nie ma przycisku „Regeneruj”
            'hasEnrollments' => self::monthHasEnrollments($month),
            'patternCount' => ClassGroup::query()->activeForMonth($month)->count(),
            'enrollmentOpen' => EnrollmentWindow::isOpenFor($month),
            'notification' => $this->notificationState($month),
            // miesiąc minął — zapisów nie da się już otworzyć, więc nie pokazujemy przełącznika
            'monthEnded' => $month->endOfMonth()->isPast(),
        ]);
    }

    /**
     * Lista zapisanych na dane wystąpienie: potwierdzeni najpierw, potem lista
     * oczekujących (obie grupy wg daty potwierdzenia rosnąco — kto pierwszy zapłacił),
     * na końcu wciąż oczekujący na płatność. Spec sekcja 16 / Prompt 13a.
     *
     * @param  Collection<int, Reservation>  $reservations
     * @return Collection<int, array<string, mixed>>
     */
    private function presentReservations($reservations)
    {
        $rank = [
            ReservationStatus::Confirmed->value => 0,
            ReservationStatus::Waitlist->value => 1,
            ReservationStatus::PendingPayment->value => 2,
            ReservationStatus::MadeUp->value => 3,
            ReservationStatus::Released->value => 4,
        ];

        return $reservations
            ->sortBy(fn (Reservation $reservation): string => sprintf(
                '%d-%s-%s',
                $rank[$reservation->status->value] ?? 9,
                $reservation->confirmed_at?->format('Y-m-d H:i:s') ?? '9999-99-99',
                $reservation->reported_at?->format('Y-m-d H:i:s') ?? '9999-99-99',
            ))
            ->map(fn (Reservation $reservation): array => [
                'client_id' => $reservation->client_id,
                'client_name' => $reservation->client->user->name,
                'status' => $reservation->status->value,
                'status_label' => $reservation->status->label(),
                'kind_label' => $reservation->membership?->gift_offer_id
                    ? '🎁 prezent'
                    : ($reservation->makeupSourceLabel()
                        ? 'odrabia za: '.$reservation->makeupSourceLabel()
                        : $reservation->kind->label()),
                'reported_at' => $reservation->reported_at?->toDateString(),
                'confirmed_at' => $reservation->confirmed_at?->toDateString(),
            ])
            ->values();
    }

    public function setEnrollmentOpen(SetEnrollmentWindowRequest $request, SetEnrollmentWindow $setEnrollmentWindow): RedirectResponse
    {
        $month = $this->resolveMonth($request->input('month'));

        if ($month->endOfMonth()->isPast()) {
            return back()->with('error', 'Ten miesiąc już się zakończył — zapisów nie można zmieniać.');
        }

        $window = $setEnrollmentWindow->handle($month, $request->boolean('open'));
        $label = $month->translatedFormat('F Y');

        return back()->with('success', $window->open
            ? "Zapisy na {$label} są teraz otwarte dla klientów."
            : "Zapisy na {$label} zostały zamknięte.");
    }

    public function notifyEnrollment(Request $request, NotifyEnrollmentOpened $notify): RedirectResponse
    {
        $month = $this->resolveMonth($request->input('month'));

        try {
            $sent = $notify->handle($month);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Wysłano powiadomienie o zapisach na {$month->translatedFormat('F')} do {$sent} klientek.");
    }

    public function generate(GenerateMonthlyScheduleRequest $request, GenerateMonthlySchedule $generateMonthlySchedule): RedirectResponse
    {
        $month = $this->resolveMonth($request->input('month'));
        $regenerate = $request->boolean('regenerate');

        if (ClassGroup::query()->activeForMonth($month)->doesntExist()) {
            return back()->with('error', 'Brak wzorca tygodniowego dla tego miesiąca — najpierw ułóż grafik.');
        }

        if ($regenerate && self::monthHasEnrollments($month)) {
            return back()->with('error', 'W tym miesiącu są już zapisy klientek — harmonogramu nie można przebudować. Pojedyncze zajęcia możesz odwołać albo zmienić.');
        }

        $result = $generateMonthlySchedule->handle($month, $regenerate);

        if ($result->status === 'exists') {
            return back()->with('warning', 'Harmonogram na ten miesiąc już istnieje ('.$result->existing.' zajęć). Użyj „Regeneruj z wzorca", aby zbudować go od nowa.');
        }

        $message = $regenerate
            ? "Harmonogram zregenerowany: {$result->created} nowych zajęć, {$result->removed} usuniętych."
            : "Harmonogram wygenerowany: {$result->created} zajęć.";

        return back()->with('success', $message);
    }

    public function cancelOccurrence(CancelClassOccurrenceRequest $request, ClassSchedule $occurrence, CancelClassOccurrence $cancelClassOccurrence): RedirectResponse
    {
        $cancelClassOccurrence->cancel($occurrence, $request->reason(), $request->notify(), $request->holiday());

        return back()->with('success', $request->notify()
            ? 'Zajęcia odwołane. Zapisane klientki dostały maila i odrobienie.'
            : 'Zajęcia odwołane. Zapisane klientki dostały odrobienie (bez maila).');
    }

    public function restoreOccurrence(ClassSchedule $occurrence, CancelClassOccurrence $cancelClassOccurrence): RedirectResponse
    {
        $cancelClassOccurrence->restore($occurrence);

        return back()->with('success', 'Zajęcia przywrócone jako planowane.');
    }

    /**
     * @return array{sent_at: ?string, sent_count: ?int, recipients: int}
     */
    private function notificationState($month): array
    {
        $window = EnrollmentWindow::query()->where('year', $month->year)->where('month', $month->month)->first();

        return [
            'sent_at' => $window?->notified_at?->format('Y-m-d H:i'),
            'sent_count' => $window?->notified_count,
            'recipients' => $window?->notified_at ? 0 : app(NotifyEnrollmentOpened::class)->recipients()->count(),
        ];
    }

    /** Majka ustawia liczbę wejść prezentowych na zajęciach (spec §28). */
    public function setGifts(Request $request, ClassSchedule $occurrence, \App\Domain\Reservations\GiftEntries $gifts): RedirectResponse
    {
        $total = (int) $request->validate(['total' => ['required', 'integer', 'min:0', 'max:50']], [
            'total.*' => 'Wpisz liczbę od 0 do 50.',
        ])['total'];

        try {
            $offer = $gifts->setOffer($occurrence, $total);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $offer
            ? "🎁 Wejścia prezentowe: {$offer->total}. Klientki z opłaconym karnetem zobaczą je na stronie Start."
            : 'Wejścia prezentowe wyłączone.');
    }

    /** Czy w miesiącu są już karnety albo zapisy klientek (wtedy bez regeneracji harmonogramu). */
    private static function monthHasEnrollments(\Carbon\CarbonImmutable $month): bool
    {
        return \App\Domain\Memberships\Models\Membership::query()
            ->whereBetween('start_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->exists()
            || \App\Domain\Reservations\Models\Reservation::query()
                ->whereHas('classSchedule', fn ($q) => $q->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]))
                ->exists();
    }
}
