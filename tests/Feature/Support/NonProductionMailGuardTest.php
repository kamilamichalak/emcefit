<?php

namespace Tests\Feature\Support;

use App\Providers\AppServiceProvider;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Poza produkcją żaden mail nie może trafić do prawdziwej klientki
 * (lokalna baza bywa kopią produkcji z prawdziwymi adresami).
 */
class NonProductionMailGuardTest extends TestCase
{
    /** @return list<string> */
    private function recipientsIn(string $env): array
    {
        config(['mail.default' => 'array', 'mail.non_production_to' => 'test@przyklad.pl']);
        $this->app->detectEnvironment(fn () => $env);
        Mail::forgetMailers();
        (new AppServiceProvider($this->app))->boot();

        $to = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$to): void {
            $to = array_map(fn ($address) => $address->getAddress(), $event->message->getTo());
        });

        Mail::raw('test', fn ($message) => $message->to('klientka@gmail.com'));

        return $to;
    }

    public function test_lokalnie_kazdy_mail_idzie_tylko_na_adres_testowy(): void
    {
        $this->assertSame(['test@przyklad.pl'], $this->recipientsIn('local'));
    }

    public function test_na_stagingu_tez(): void
    {
        $this->assertSame(['test@przyklad.pl'], $this->recipientsIn('staging'));
    }

    public function test_na_produkcji_mail_idzie_do_klientki_bez_zmian(): void
    {
        $this->assertSame(['klientka@gmail.com'], $this->recipientsIn('production'));
    }
}
