<?php

namespace App\Domain\Memberships\Actions;

use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * Usunięcie karnetu dodanego przez pomyłkę (Kamila 29.12: „gdy nic nie wykorzystano”).
 *
 * Wolno, gdy klientka nie była jeszcze na żadnych zajęciach z tego karnetu (minione albo
 * trwające zajęcia, z których nie zwolniła miejsca) i nie wykorzystała ani nie zamieniła
 * na odliczenie żadnego odrobienia z niego. Razem z karnetem znikają jego rezerwacje,
 * niewykorzystane odrobienia i wpłaty; odrobienia z innych karnetów użyte do odrabiania
 * na tym karnecie wracają do klientki, a odliczenia zastosowane do jego ceny czekają na kolejny zapis.
 */
final class DeleteMistakenMembership
{
    /**
     * Powód, dla którego karnetu nie można usunąć, albo null, gdy można.
     */
    public function blocker(Membership $membership): ?string
    {
        $reservations = Reservation::query()
            ->where('membership_id', $membership->id)
            ->with('classSchedule')
            ->get();

        $attended = $reservations->contains(fn (Reservation $r): bool => $r->status !== ReservationStatus::Released
            && $r->status !== ReservationStatus::Waitlist
            && $r->classSchedule->startsAtMoment()->isPast());

        if ($attended) {
            return 'Tego karnetu nie można usunąć — klientka była już na zajęciach z tego karnetu.';
        }

        $creditUsed = MakeupCredit::query()
            ->whereIn('source_reservation_id', $reservations->pluck('id'))
            ->where(fn ($q) => $q->where('used', true)->orWhereNotNull('deducted_at'))
            ->exists();

        if ($creditUsed) {
            return 'Tego karnetu nie można usunąć — klientka wykorzystała już odrobienie z tego karnetu.';
        }

        return null;
    }

    public function handle(Membership $membership): void
    {
        DB::transaction(function () use ($membership): void {
            // odrabiania na tym karnecie: odrobienie (z innego karnetu) wraca do klientki
            $creditIds = Reservation::query()
                ->where('membership_id', $membership->id)
                ->where('kind', ReservationKind::Makeup)
                ->whereNotNull('makeup_credit_id')
                ->pluck('makeup_credit_id');

            MakeupCredit::query()->whereIn('id', $creditIds)->update(['used' => false]);

            // rezerwacje, odrobienia z nich i wpłaty usuwają się kaskadowo
            $membership->delete();
        });
    }
}
