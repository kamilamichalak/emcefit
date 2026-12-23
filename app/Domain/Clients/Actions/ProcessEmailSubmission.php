<?php

namespace App\Domain\Clients\Actions;

use App\Domain\Clients\Data\ClientData;
use App\Domain\Clients\Models\Client;
use App\Domain\Clients\Models\EmailSubmission;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Wpis ze strony „Dołącz” (/dolacz, dawniej /dane) → konto + zaproszenie (Kamila 24.11 i 23.12.2026).
 *
 * - adres jest już na koncie → nic nie robimy (strona odsyła do logowania);
 * - konto z listy Majki bez maila o tym imieniu i nazwisku → do zatwierdzenia przez studio (ochrona przed przejęciem konta);
 * - podobne nazwisko u klientki z listy bez maila (literówka) → do decyzji, żeby nie dublować konta;
 * - poza tym (także nowe osoby o popularnych nazwiskach) → zakładamy nowe konto.
 * Potem wysyłamy zaproszenie; gdy się nie uda (np. dzienny limit maili), zostaje do ponownej wysyłki.
 */
final class ProcessEmailSubmission
{
    /** Ochrona publicznego formularza: tyle nowych kont dziennie zakładamy sami, resztę zatwierdza studio. */
    public const MAX_NEW_ACCOUNTS_PER_DAY = 40;

    public function __construct(
        private CreateClient $createClient,
        private SendClientInvitation $sendInvitation,
    ) {}

    /** @return string co się stało: existing|created|manual */
    public function handle(EmailSubmission $submission): string
    {
        $email = strtolower(trim($submission->email));
        $name = trim($submission->full_name);

        if (stripos($name, 'testtest') !== false || User::where('email', $email)->exists()) {
            return 'existing';
        }

        $clients = Client::with('user')->get();
        $placeholders = $clients->filter(fn (Client $c) => SendClientInvitation::isPlaceholderEmail($c->user->email));
        $target = self::normalize($name);
        $words = explode(' ', $target);

        $exact = $placeholders->filter(fn (Client $c) => self::normalize($c->user->name) === $target);

        // Konto z listy Majki: NIE przypinamy adresu z publicznego formularza automatycznie —
        // ktoś znający imię i nazwisko klientki mógłby przejąć jej konto. Decyduje studio.
        if ($exact->count() === 1) {
            Log::info('Strona „Dołącz”: dopasowanie do istniejącego konta — do zatwierdzenia', [
                'submission_id' => $submission->id,
                'candidate_client_id' => $exact->first()->id,
            ]);

            return 'manual';
        }

        // podobieństwo sprawdzamy tylko z kontami bez maila — klientki z mailem już mają konto i się logują,
        // a nowe osoby o popularnym nazwisku nie powinny czekać na decyzję
        if ($exact->isEmpty() && count($words) >= 2 && ! $this->hasLookalike($placeholders, $words)
            && Client::whereDate('created_at', today())->count() < self::MAX_NEW_ACCOUNTS_PER_DAY) {
            $client = $this->createClient->handle(new ClientData($name, $email, $submission->phone, null));
            $this->invite($client);

            return 'created';
        }

        Log::info('Strona „Dołącz”: wpis do ręcznej decyzji', ['submission_id' => $submission->id]);

        return 'manual';
    }

    /**
     * Ktoś w systemie ma to samo albo bardzo podobne nazwisko (literówka, inna forma imienia) —
     * lepiej, żeby zdecydował człowiek, niż założyć klientce drugie konto.
     *
     * @param  Collection<int, Client>  $clients
     * @param  list<string>  $words
     */
    private function hasLookalike(Collection $clients, array $words): bool
    {
        $surname = end($words);

        return $clients->contains(function (Client $c) use ($surname, $words) {
            $other = explode(' ', self::normalize($c->user->name));

            foreach ($other as $part) {
                if (strlen($part) >= 4 && levenshtein($part, $surname) <= 2) {
                    return true;
                }
            }

            return count($other) >= 2 && $other[0] === $words[0] && levenshtein(end($other), $surname) <= 3;
        });
    }

    private function invite(Client $client): void
    {
        try {
            $this->sendInvitation->handle($client->fresh('user'));
        } catch (Throwable $e) {
            Log::warning('Strona „Dołącz”: zaproszenie nie wyszło — do ponownej wysyłki', [
                'client_id' => $client->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function normalize(string $name): string
    {
        $name = str_replace(['ł', 'Ł', 'е', '-'], ['l', 'L', 'e', ' '], $name);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name;

        return trim(preg_replace('/[^a-z]+/', ' ', strtolower($ascii)));
    }
}
