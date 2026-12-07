<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Payments\Models\Payment;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Zwalnianie przed zaksięgowaniem wpłaty (Kamila 7.12.2026): klientka zawsze może zgłosić
 * nieobecność, a odrobienie zacznie działać dopiero po zaksięgowaniu wpłaty za karnet.
 */
class ReleaseBeforePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
    }

    private function client(): Client
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        return $client->fresh();
    }

    private function occurrence(string $date, string $time = '19:00'): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())->create(['start_time' => $time, 'capacity' => 20]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    private function pending(Client $client, Membership $membership, ClassSchedule $occurrence): Reservation
    {
        return Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => $membership->id,
            'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::PendingPayment,
            'kind' => ReservationKind::Fixed,
        ]);
    }

    private function unpaidMembership(Client $client): Membership
    {
        return Membership::factory()->create(['client_id' => $client->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
    }

    public function test_dashboard_offers_release_for_unpaid_class_and_shows_waiting_credit(): void
    {
        $client = $this->client();
        $membership = $this->unpaidMembership($client);
        $res = $this->pending($client, $membership, $this->occurrence('2026-12-10'));
        $this->pending($client, $membership, $this->occurrence('2026-12-17'));

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('upcoming.0.cancellable', true)
                ->where('makeupAwaiting', 0));

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $res))->assertSessionHas('success');

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits', 0)
                ->where('makeupAwaiting', 1)
                ->where('makeupUntil', null));

        // bez wpłaty nie odrobi
        $free = $this->occurrence('2026-12-12', '10:00');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $free))->assertSessionHas('error');

        // Majka księguje wpłatę → odrobienie działa
        Payment::factory()->settled()->create(['membership_id' => $membership->id]);
        $this->actingAs($client->user)->post(route('client.free-spots.store', $free))->assertSessionHas('success');
        $this->assertTrue($client->makeupCredits()->sole()->used);
    }

    public function test_paying_does_not_bring_back_a_released_place(): void
    {
        $client = $this->client();
        $membership = $this->unpaidMembership($client);
        $released = $this->pending($client, $membership, $this->occurrence('2026-12-10'));
        $kept = $this->pending($client, $membership, $this->occurrence('2026-12-17'));
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $released));

        // Majka księguje wpłatę z pulpitu („Wpłaty za grudzień”)
        $this->actingAs(tap(User::factory()->create())->assignRole('admin'))
            ->post(route('admin.memberships.settle', $membership))
            ->assertSessionHasNoErrors();

        $this->assertSame(ReservationStatus::Released, $released->fresh()->status);
        $this->assertSame(ReservationStatus::Confirmed, $kept->fresh()->status);
    }

    public function test_studio_cancellation_credit_of_unpaid_client_waits_for_payment(): void
    {
        $client = $this->client();
        $membership = $this->unpaidMembership($client);
        $occurrence = $this->occurrence('2026-12-16');
        $this->pending($client, $membership, $occurrence);

        $admin = tap(User::factory()->create())->assignRole('admin');
        $this->actingAs($admin)->patch(route('admin.schedule.occurrences.cancel', $occurrence), ['reason' => 'choroba']);

        $this->assertSame(0, $client->makeupCredits()->available()->count());
        $this->assertSame(1, $client->makeupCredits()->awaitingPayment()->count());

        $this->actingAs($admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('makeupCredits.0.state', 'awaiting_payment'));

        Payment::factory()->settled()->create(['membership_id' => $membership->id]);
        $this->assertSame(1, $client->makeupCredits()->available()->count());
        $this->actingAs($admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('makeupCredits.0.state', 'available'));
    }

    public function test_late_release_of_unpaid_class_gives_nothing(): void
    {
        $client = $this->client();
        $res = $this->pending($client, $this->unpaidMembership($client), $this->occurrence('2026-12-07', '10:30'));

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $res))->assertSessionHasErrors('reservation');
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $res), ['acknowledge_late' => true])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Bez prawa do odrobienia'));

        $this->assertSame(0, $client->makeupCredits()->count());
    }
}
