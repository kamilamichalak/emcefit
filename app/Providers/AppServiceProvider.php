<?php

namespace App\Providers;

use App\Domain\Reservations\SeatHolds;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // rezerwacje miejsc liczone raz na żądanie, nie dla każdych zajęć osobno
        $this->app->scoped(SeatHolds::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        $this->guardNonProductionMail();
    }

    /**
     * Poza produkcją żaden mail nie może trafić do prawdziwej klientki: wszystko
     * przekierowujemy na jeden adres testowy (niezależnie od ustawień w .env).
     * Testy automatyczne (env „testing”) używają Mail::fake i sprawdzają adresatów, więc je pomijamy.
     */
    private function guardNonProductionMail(): void
    {
        if ($this->app->environment('production', 'testing')) {
            return;
        }

        Mail::alwaysTo(config('mail.non_production_to'));
    }
}
