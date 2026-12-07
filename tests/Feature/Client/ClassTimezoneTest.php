<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Godziny zajęć są czasem polskim, aplikacja liczy w UTC. Zwolnienie 48 min przed
 * zajęciami (18:12 na 19:00) nie może dawać odrobienia (zgłoszenie 7.12.2026).
 */
class ClassTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.class_timezone' => 'Europe/Warsaw']);
        $this->seed(RoleSeeder::class);
        Mail::fake();
    }

    private function fixedReservation(): Reservation
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse('2026-12-01'))->create(['start_time' => '19:00']);
        $occurrence = ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => '2026-12-07', 'start_time' => '19:00']);

        return Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => Membership::factory()->paid()->create(['client_id' => $client->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31'])->id,
            'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed,
            'kind' => ReservationKind::Fixed,
        ]);
    }

    public function test_class_start_is_polish_time(): void
    {
        $this->assertSame('2026-12-07 18:00', $this->fixedReservation()->startsAt()->utc()->format('Y-m-d H:i'));
    }

    public function test_release_48_minutes_before_polish_start_is_late(): void
    {
        $reservation = $this->fixedReservation();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 18:12', 'Europe/Warsaw')->utc());

        $this->actingAs($reservation->client->user)
            ->patch(route('client.reservations.cancel', $reservation))
            ->assertSessionHasErrors('reservation');
        $this->assertSame(0, $reservation->client->makeupCredits()->count());
    }

    public function test_release_70_minutes_before_gives_makeup(): void
    {
        $reservation = $this->fixedReservation();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 17:50', 'Europe/Warsaw')->utc());

        $this->actingAs($reservation->client->user)
            ->patch(route('client.reservations.cancel', $reservation))
            ->assertSessionHas('success');
        $this->assertSame(1, $reservation->client->makeupCredits()->count());
    }

    public function test_cannot_book_after_polish_start(): void
    {
        $reservation = $this->fixedReservation();
        $other = Client::factory()->create(['invitation_used_at' => now()]);
        $other->user->assignRole('client');
        $this->travelTo(CarbonImmutable::parse('2026-12-07 19:20', 'Europe/Warsaw')->utc());

        $this->actingAs($other->user)
            ->post(route('client.free-spots.store', $reservation->classSchedule))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'już się zaczęły'));
    }
}
