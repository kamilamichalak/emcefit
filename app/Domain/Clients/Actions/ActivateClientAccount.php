<?php

namespace App\Domain\Clients\Actions;

use App\Domain\Clients\Enums\ClientStatus;
use App\Domain\Clients\Models\Client;
use Illuminate\Support\Facades\DB;

final class ActivateClientAccount
{
    /**
     * Aktywacja konta klienta z linku jednorazowego: ustawia haslo, znaczniki zgody,
     * `invitation_used_at` (link staje sie nieaktywny) oraz `status = aktywny`
     * (klient sam sie aktywowal — to jedyne miejsce poza recznym przelacznikiem
     * admina, ktore rusza status).
     */
    public function handle(Client $client, string $password, ?string $email = null): Client
    {
        return DB::transaction(function () use ($client, $password, $email): Client {
            // plain — cast 'hashed' na modelu User zahaszuje przy zapisie;
            // $email — prawdziwy adres zamiast zastępczego z importu (podany przy aktywacji)
            $client->user->update(array_filter([
                'password' => $password,
                'email' => $email,
            ], fn ($v) => $v !== null));

            $now = now();
            $client->update([
                'terms_accepted_at' => $client->terms_accepted_at ?? $now,
                'health_declaration_at' => $client->health_declaration_at ?? $now,
                'invitation_used_at' => $now,
                'status' => ClientStatus::Active,
            ]);

            return $client->fresh('user');
        });
    }
}
