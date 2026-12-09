<?php

namespace App\Http\Controllers;

use App\Domain\Clients\Actions\ProcessEmailSubmission;
use App\Domain\Clients\Models\EmailSubmission;
use App\Http\Requests\StoreEmailSubmissionRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Publiczny formularz zbierania prawdziwych e-maili klientek (bez logowania).
 * Od 9.12.2026 na górze „Masz już konto? Zaloguj się”, formularz schowany niżej —
 * zostaje dla klientek bez maila (podpowiedź w panelu Majki), ale nie myli tych, które konto już mają.
 * Strona nigdy nie pokazuje innych wpisów.
 */
class EmailSubmissionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('EmailSubmission', [
            'hasAccount' => (bool) session('has_account'),
        ]);
    }

    public function store(StoreEmailSubmissionRequest $request, ProcessEmailSubmission $process): RedirectResponse
    {
        $submission = EmailSubmission::create([
            'full_name' => trim($request->string('full_name')->toString()),
            'email' => strtolower(trim($request->string('email')->toString())),
            'consent_at' => now(),
        ]);

        // konto + zaproszenie od razu (wątpliwe przypadki zostają do decyzji studia);
        // formularz ma zawsze zadziałać — błąd tutaj tylko logujemy
        $result = null;
        try {
            $result = $process->handle($submission);
        } catch (\Throwable $e) {
            report($e);
        }

        // adres jest już na koncie — zamiast „dziękujemy” odsyłamy do logowania (zgłoszenie 9.12.2026)
        if ($result === 'existing') {
            return redirect()->route('email-submission.create')->with('has_account', true);
        }

        return redirect()->route('email-submission.create')->with('success', 'Dziękujemy! Twoje dane zostały zapisane.');
    }
}
