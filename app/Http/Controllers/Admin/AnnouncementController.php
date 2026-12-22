<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Club\Models\Announcement;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Komunikaty od studia (spec §27): aktualny + historia, publikacja, poprawka, zakończenie. */
class AnnouncementController extends Controller
{
    public function index(): Response
    {
        $current = Announcement::current();

        return Inertia::render('Admin/Announcements/Index', [
            'current' => $current ? $current->present() + [
                'published_at' => $this->formatAt($current->published_at),
                'dismissed_count' => $current->dismissedBy()->count(),
            ] : null,
            'history' => Announcement::query()
                ->latest('published_at')->latest('id')
                ->limit(100)
                ->get()
                ->map(fn (Announcement $a): array => $a->present() + [
                    'published_at' => $this->formatAt($a->published_at),
                    'shown_until' => $this->shownUntil($a),
                    'state' => $a->stateLabel(),
                    'dismissed_count' => $a->dismissedBy()->count(),
                ]),
            'backgrounds' => collect(Announcement::BACKGROUNDS)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                ->values(),
        ]);
    }

    /** Nowy komunikat — poprzedni aktywny trafia do historii, nowy zobaczą wszystkie. */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        DB::transaction(function () use ($data) {
            Announcement::query()->whereNull('ended_at')->update(['ended_at' => now()]);
            Announcement::create($data + ['published_at' => now()]);
        });

        return back()->with('success', 'Komunikat opublikowany — zobaczą go wszystkie klientki.');
    }

    /** Poprawka aktualnego komunikatu — kto go zamknął, nie zobaczy go ponownie. */
    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        abort_unless($announcement->ended_at === null, 422, 'Ten komunikat jest już zakończony.');

        $announcement->update($this->validated($request));

        return back()->with('success', 'Poprawka zapisana.');
    }

    public function end(Announcement $announcement): RedirectResponse
    {
        if ($announcement->ended_at === null) {
            $announcement->update(['ended_at' => now()]);
        }

        return back()->with('success', 'Komunikat zakończony — klientki już go nie widzą.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $today = CarbonImmutable::now(Announcement::TIMEZONE)->toDateString();

        return $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:2000'],
            'background' => ['required', Rule::in(array_keys(Announcement::BACKGROUNDS))],
            'visible_until' => ['nullable', 'date', 'after_or_equal:'.$today],
        ], [
            'title.required' => 'Wpisz tytuł.',
            'title.max' => 'Tytuł może mieć najwyżej 120 znaków.',
            'body.max' => 'Treść może mieć najwyżej 2000 znaków.',
            'background.*' => 'Wybierz tło.',
            'visible_until.after_or_equal' => 'Data „Pokazuj do” nie może być w przeszłości.',
            'visible_until.date' => 'Nieprawidłowa data.',
        ]);
    }

    private function formatAt($at): string
    {
        return CarbonImmutable::parse($at)->setTimezone(Announcement::TIMEZONE)->format('j.m, H:i');
    }

    private function shownUntil(Announcement $a): string
    {
        $from = CarbonImmutable::parse($a->published_at)->setTimezone(Announcement::TIMEZONE)->format('j.m');

        $to = match (true) {
            $a->ended_at !== null => CarbonImmutable::parse($a->ended_at)->setTimezone(Announcement::TIMEZONE)->format('j.m'),
            $a->visible_until !== null => $a->visible_until->format('j.m'),
            default => '…',
        };

        return "{$from} – {$to}";
    }
}
