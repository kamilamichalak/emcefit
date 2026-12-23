<?php

namespace App\Http\Controllers;

use App\Domain\Clients\Actions\ProcessEmailSubmission;
use App\Domain\Clients\Models\EmailSubmission;
use App\Http\Requests\StoreEmailSubmissionRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Publiczna strona „Dołącz do Studia eMCeFit” (/dolacz, dawniej /dane): nowa osoba podaje imię, e-mail
 * i telefon, a system sam zakłada konto i wysyła link aktywacyjny (Kamila 23.12.2026).
 * Wątpliwe przypadki (np. imię i nazwisko z listy studia bez maila) zostają do decyzji studia.
 * Strona nigdy nie pokazuje innych wpisów.
 */
class EmailSubmissionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Join', [
            'result' => session('join_result'),
        ]);
    }

    public function store(StoreEmailSubmissionRequest $request, ProcessEmailSubmission $process): RedirectResponse
    {
        // pułapka na boty: pole niewidoczne dla ludzi — udajemy sukces, nic nie zapisujemy
        if (filled($request->input('website'))) {
            return redirect()->route('join')->with('join_result', 'created');
        }

        $submission = EmailSubmission::create([
            'full_name' => preg_replace('/\s+/', ' ', trim($request->string('full_name')->toString())),
            'email' => strtolower(trim($request->string('email')->toString())),
            'phone' => $request->filled('phone') ? trim($request->string('phone')->toString()) : null,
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

        // existing → „masz już konto, zaloguj się”; created → „sprawdź skrzynkę”; manual/błąd → „odezwiemy się”
        return redirect()->route('join')->with('join_result', in_array($result, ['existing', 'created'], true) ? $result : 'manual');
    }
}
