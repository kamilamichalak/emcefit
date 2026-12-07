<?php

namespace App\Http\Controllers\Client;

use App\Domain\Reservations\Deductions;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Klientka zamienia odrobienie za odwołane zajęcia na odliczenie (od 2027). */
class DeductionController extends Controller
{
    public function store(Request $request, MakeupCredit $credit, Deductions $deductions): RedirectResponse
    {
        abort_unless($credit->client_id === $request->user()->client?->id, 403);

        if (! $deductions->convert($credit->load('sourceReservation.membership.payments'))) {
            return back()->with('error', 'Tego odrobienia nie można już zamienić na odliczenie.');
        }

        $amount = number_format((float) $credit->deduction_amount, 0, ',', ' ');

        return back()->with('success', "Zamienione na odliczenie {$amount} zł — odejmiemy je od ceny przy Twoim najbliższym zapisie.");
    }
}
