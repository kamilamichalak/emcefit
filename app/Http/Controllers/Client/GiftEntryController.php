<?php

namespace App\Http\Controllers\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Reservations\GiftEntries;
use App\Domain\Reservations\Models\GiftOffer;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Klientka bierze wejście prezentowe (spec §28). */
class GiftEntryController extends Controller
{
    public function store(Request $request, GiftOffer $offer, GiftEntries $gifts): RedirectResponse
    {
        $client = $request->user()->client;
        abort_unless($client, 403);

        try {
            $reservation = $gifts->claim($client, $offer);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $occurrence = $reservation->classSchedule;

        return back()->with('success', '🎁 Prezent jest Twój! Zapisałyśmy Cię na '
            .$occurrence->classGroup->classType->name.' — '
            .$occurrence->date->translatedFormat('l, j F').', '.$occurrence->startsAt().'.');
    }

    /**
     * Prezenty do pokazania klientce na Start i w „Wolnych miejscach”.
     *
     * @return list<array<string, mixed>>
     */
    public static function present(?Client $client): array
    {
        if (! $client) {
            return [];
        }

        return app(GiftEntries::class)->offersFor($client)
            ->map(fn (array $row): array => [
                'id' => $row['offer']->id,
                'date' => Str::ucfirst($row['occurrence']->date->translatedFormat('l, j F')),
                'is_today' => $row['occurrence']->date->isSameDay(CarbonImmutable::now(config('app.class_timezone', 'Europe/Warsaw'))),
                'start_time' => $row['occurrence']->startsAt(),
                'type_name' => $row['occurrence']->classGroup->classType->name,
                'type_color' => $row['occurrence']->classGroup->classType->color,
                'type_icon' => $row['occurrence']->classGroup->classType->icon,
                'variant' => $row['occurrence']->variant?->name,
                'available' => $row['available'],
            ])
            ->all();
    }
}
