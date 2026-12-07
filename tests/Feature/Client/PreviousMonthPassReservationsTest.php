<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Enums\MembershipMode;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Wejście w grudniu z listopadowego karnetu otwartego (ważnego do 20.12) musi być widoczne
 * na pulpicie i w „Moich zajęciach” — z możliwością zwolnienia (zgłoszenie 7.12.2026).
 */
class PreviousMonthPassReservationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_december_class_booked_from_november_open_pass_is_visible_and_releasable(): void
    {
        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 13:00'));

        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');
        $type = MembershipType::factory()->create(['mode' => MembershipMode::Open, 'sessions_per_week' => null, 'entry_count' => 4]);
        $nov = Membership::factory()->paid()->create(['client_id' => $client->id, 'membership_type_id' => $type->id, 'start_date' => '2026-11-01', 'end_date' => '2026-12-20', 'entries_remaining' => 2]);
        Membership::factory()->paid()->create(['client_id' => $client->id, 'membership_type_id' => $type->id, 'start_date' => '2026-12-01', 'end_date' => null, 'entries_remaining' => 4]);

        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse('2026-12-01'))->create(['start_time' => '19:00']);
        $occurrence = ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => '2026-12-09', 'start_time' => '19:00']);
        $reservation = Reservation::factory()->create([
            'client_id' => $client->id, 'membership_id' => $nov->id, 'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed, 'kind' => ReservationKind::OpenEntry,
        ]);

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('upcoming.0.id', $reservation->id)
                ->where('upcoming.0.cancellable', true));

        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.0.id', $reservation->id)
                ->where('membership.reservations.0.cancellable', true));
    }

    public function test_only_previous_month_pass_still_shows_december_classes(): void
    {
        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 13:00'));

        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');
        $type = MembershipType::factory()->create(['mode' => MembershipMode::Open, 'sessions_per_week' => null, 'entry_count' => 4]);
        $nov = Membership::factory()->paid()->create(['client_id' => $client->id, 'membership_type_id' => $type->id, 'start_date' => '2026-11-01', 'end_date' => '2026-12-21', 'entries_remaining' => 3]);
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse('2026-12-01'))->create(['start_time' => '17:55']);
        $occurrence = ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => '2026-12-10', 'start_time' => '17:55']);
        $reservation = Reservation::factory()->create([
            'client_id' => $client->id, 'membership_id' => $nov->id, 'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed, 'kind' => ReservationKind::OpenEntry,
        ]);
        $novGroup = ClassGroup::factory()->forMonth(CarbonImmutable::parse('2026-11-01'))->create(['start_time' => '17:55']);
        Reservation::factory()->create([
            'client_id' => $client->id, 'membership_id' => $nov->id,
            'class_schedule_id' => ClassSchedule::factory()->create(['class_group_id' => $novGroup->id, 'date' => '2026-11-20', 'start_time' => '17:55'])->id,
            'status' => ReservationStatus::Confirmed, 'kind' => ReservationKind::OpenEntry,
        ]);

        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('membership.reservations', 1)
                ->where('membership.reservations.0.id', $reservation->id)
                ->where('membership.reservations.0.cancellable', true));
    }
}
