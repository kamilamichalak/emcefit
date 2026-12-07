<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Clients\Models\Client;
use App\Domain\Reservations\Actions\BookFreeSpot;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;

/**
 * Majka zapisuje klientkę na wolne miejsce z karty klientki — wejście jednorazowe,
 * karnet otwarty albo odrobienie (także klientki bez konta). Bez maila do klientki.
 */
class ClientBookingController extends Controller
{
    public function store(Client $client, ClassSchedule $occurrence, BookFreeSpot $bookFreeSpot): RedirectResponse
    {
        try {
            $reservation = $bookFreeSpot->handle($client, $occurrence);
        } catch (DomainException $e) {
            return back()->with('error', str_replace(['Jesteś', 'Nie masz'], ['Klientka jest', 'Klientka nie ma'], $e->getMessage()));
        }

        $when = Str::ucfirst($occurrence->date->translatedFormat('l, j F')).', '.CarbonImmutable::parse($occurrence->start_time)->format('H:i');

        return back()->with('success', match (true) {
            $reservation->status === ReservationStatus::Waitlist => "Brak miejsc — klientka jest na liście oczekujących: {$when}.",
            $reservation->kind === ReservationKind::Makeup => "Zapisane: {$when} (odrabianie).",
            default => "Zapisane: {$when} — wykorzystano 1 wejście z karnetu.",
        });
    }
}
