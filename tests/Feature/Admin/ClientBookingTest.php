<?php

namespace Tests\Feature\Admin;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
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
 * Majka zapisuje klientkę na zajęcia z karty klientki (wejście jednorazowe, karnet otwarty) — Kamila 7.12.2026.
 */
class ClientBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
        $this->admin = tap(User::factory()->create())->assignRole('admin');
    }

    private function occurrence(string $date, string $time, int $capacity = 20): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())->create(['start_time' => $time, 'capacity' => $capacity]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    private function singleEntryClient(): Client
    {
        $client = Client::factory()->create();
        $type = MembershipType::factory()->create([
            'name' => 'Wejście jednorazowe', 'mode' => MembershipMode::SingleEntry, 'sessions_per_week' => null,
            'entry_count' => 1, 'validity_period_type' => null, 'validity_period_value' => null, 'price' => 40,
        ]);
        Membership::factory()->create([
            'client_id' => $client->id, 'membership_type_id' => $type->id,
            'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'entries_remaining' => 1,
        ]);

        return $client;
    }

    public function test_admin_books_single_entry_on_purchase_day(): void
    {
        $client = $this->singleEntryClient();
        $today = $this->occurrence('2026-12-07', '20:05');
        $tomorrow = $this->occurrence('2026-12-08', '18:00');

        $this->actingAs($this->admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('bookable', 1)
                ->where('bookable.0.id', $today->id));

        $this->actingAs($this->admin)->post(route('admin.clients.book', [$client, $today]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'wykorzystano 1 wejście'));

        $reservation = $client->reservations()->sole();
        $this->assertSame(ReservationKind::OpenEntry, $reservation->kind);
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);

        // wejście wykorzystane — drugiego zapisu nie ma, a dzień później i tak nie obowiązuje
        $this->actingAs($this->admin)->post(route('admin.clients.book', [$client, $tomorrow]))
            ->assertSessionHas('error', fn ($m) => str_starts_with($m, 'Klientka nie ma'));
        $this->actingAs($this->admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('bookable', 0));

        Mail::assertNothingSent();
    }

    public function test_single_entry_without_end_date_is_valid_only_on_start_day(): void
    {
        $client = $this->singleEntryClient();
        $client->memberships()->update(['end_date' => null]);
        $today = $this->occurrence('2026-12-07', '20:05');
        $this->occurrence('2026-12-09', '18:00');

        $this->actingAs($this->admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('bookable', 1)->where('bookable.0.id', $today->id));
    }

    public function test_unpaid_single_entry_shows_on_dashboard_payments_list(): void
    {
        $client = $this->singleEntryClient();

        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paymentsCurrent.unpaid.0.id', $client->id)
                ->where('paymentsCurrent.unpaid.0.amount_due', 40));
    }

    public function test_full_class_puts_client_on_waitlist(): void
    {
        $client = $this->singleEntryClient();
        $full = $this->occurrence('2026-12-07', '20:05', capacity: 0);

        $this->actingAs($this->admin)->post(route('admin.clients.book', [$client, $full]))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'liście oczekujących'));
        $this->assertSame(ReservationStatus::Waitlist, $client->reservations()->sole()->status);
    }

    public function test_client_cannot_use_admin_booking(): void
    {
        $client = $this->singleEntryClient();
        $other = Client::factory()->create(['invitation_used_at' => now()]);
        $other->user->assignRole('client');

        $this->actingAs($other->user)
            ->post(route('admin.clients.book', [$client, $this->occurrence('2026-12-07', '20:05')]))
            ->assertForbidden();
        $this->assertSame(0, $client->reservations()->count());
    }
}
