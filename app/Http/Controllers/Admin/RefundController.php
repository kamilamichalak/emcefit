<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Reservations\Models\MakeupCredit;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/** Majka oznacza odliczenie jako zwrócone (klientka nie zapisała się przez 2 miesiące). */
class RefundController extends Controller
{
    public function store(MakeupCredit $credit): RedirectResponse
    {
        abort_if($credit->deducted_at === null || $credit->deduction_membership_id !== null, 422);

        $credit->update(['refunded_at' => now()]);

        return back()->with('success', 'Oznaczone jako zwrócone.');
    }
}
