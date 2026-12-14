<?php

namespace App\Http\Controllers\Client;

use App\Domain\Reservations\SingleEntries;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Http\Controllers\Concerns\ResolvesMonth;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Klientka sama kupuje wejścia jednorazowe (14.12.2026) — zajęcia z wolnym miejscem w miesiącu.
 */
class SingleEntryController extends Controller
{
    use ResolvesMonth;

    public function index(Request $request, SingleEntries $singleEntries): Response
    {
        $client = $request->user()->client;
        abort_if($client === null, 403);

        $months = $this->months();
        $month = $this->pickMonth($request->query('month'), $months);
        $type = $singleEntries->typeFor($client, $month);

        return Inertia::render('Client/SingleEntry', [
            'month' => ['value' => $month->format('Y-m'), 'label' => $month->translatedFormat('F Y')],
            'monthOptions' => $months->map(fn (CarbonImmutable $m) => ['value' => $m->format('Y-m'), 'label' => Str::ucfirst($m->translatedFormat('F Y'))])->values(),
            'price' => $type ? (float) $type->price : null,
            'isExtra' => $singleEntries->hasRegularMembership($client, $month),
            'bankAccount' => config('club.bank_account'),
            'days' => $singleEntries->available($client, $month)
                ->groupBy(fn (array $row) => $row['occurrence']->date->toDateString())
                ->map(fn ($rows, $date) => [
                    'label' => Str::ucfirst(CarbonImmutable::parse($date)->translatedFormat('l, j F')),
                    'items' => $rows->map(function (array $row): array {
                        $occurrence = $row['occurrence'];
                        $start = CarbonImmutable::parse($occurrence->start_time);

                        return [
                            'id' => $occurrence->id,
                            'start_time' => $start->format('H:i'),
                            'end_time' => $start->addMinutes($occurrence->classGroup->duration_minutes)->format('H:i'),
                            'type_name' => $occurrence->classGroup->classType->name,
                            'variant' => $occurrence->variant?->name,
                            'type_color' => $occurrence->classGroup->classType->color,
                            'type_icon' => $occurrence->classGroup->classType->icon,
                            'free' => $row['free'],
                        ];
                    })->values()->all(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SingleEntries $singleEntries): RedirectResponse
    {
        $client = $request->user()->client;
        abort_if($client === null, 403);

        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'occurrence_ids' => ['required', 'array', 'min:1', 'max:40'],
            'occurrence_ids.*' => ['integer'],
        ], [
            'occurrence_ids.required' => 'Wybierz co najmniej jedne zajęcia.',
        ]);

        $month = $this->pickMonth($data['month'], $this->months());

        try {
            $membership = $singleEntries->purchase($client, $month, $data['occurrence_ids']);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $count = (int) $membership->entries_remaining;
        $entries = $count === 1 ? '1 wejście' : ($count < 5 ? "{$count} wejścia" : "{$count} wejść");
        $price = rtrim(rtrim(number_format((float) $membership->price_locked, 2, ',', ''), '0'), ',');

        return redirect()->route('client.classes.index', ['month' => $month->format('Y-m')])
            ->with('success', "Zapisane! {$entries} jednorazowe, razem {$price} zł — zapłać przelewem albo gotówką najpóźniej na zajęciach.");
    }

    /**
     * Miesiące do wyboru: bieżący i następny, jeśli ma już grafik.
     *
     * @return Collection<int, CarbonImmutable>
     */
    private function months(): Collection
    {
        $thisMonth = CarbonImmutable::today()->startOfMonth();
        $nextMonth = $thisMonth->addMonthNoOverflow();

        $nextHasSchedule = ClassSchedule::query()
            ->whereBetween('date', [$nextMonth->toDateString(), $nextMonth->endOfMonth()->toDateString()])
            ->exists();

        return collect([$thisMonth])->when($nextHasSchedule, fn ($c) => $c->push($nextMonth));
    }

    /**
     * @param  Collection<int, CarbonImmutable>  $months
     */
    private function pickMonth(mixed $input, Collection $months): CarbonImmutable
    {
        $wanted = $this->resolveMonth($input);

        return $months->first(fn (CarbonImmutable $m) => $m->equalTo($wanted)) ?? $months->first();
    }
}
