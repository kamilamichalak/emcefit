<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Support\PaymentDeadline;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Klientka sama kupuje wejścia jednorazowe (ustalenia z Kamilą 14.12.2026).
 * „Dziś” = poniedziałek 14.12.2026, 10:00.
 */
class SingleEntrySelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $month;

    private MembershipType $standard;

    private MembershipType $extra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        $this->month = CarbonImmutable::parse('2026-12-01');
        $this->standard = MembershipType::factory()->singleEntry()->create(['name' => 'Wejście jednorazowe', 'price' => 40]);
        $this->extra = MembershipType::factory()->singleEntry()->create(['name' => 'Dodatkowy trening (przy aktywnym abonamencie)', 'price' => 20]);
    }

    private function client(): Client
    {
        $client = Client::factory()->create();
        $client->user->assignRole('client');

        return $client;
    }

    private function occurrence(string $date, string $time = '19:00', int $capacity = 10): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())
            ->create(['start_time' => $time, 'capacity' => $capacity]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    private function closedMembership(Client $client): Membership
    {
        return Membership::factory()->paid()->create([
            'client_id' => $client->id,
            'membership_type_id' => MembershipType::factory()->create()->id,
            'start_date' => $this->month->toDateString(),
            'end_date' => $this->month->endOfMonth()->toDateString(),
        ]);
    }

    private function buy(Client $client, array $occurrences)
    {
        return $this->actingAs($client->user)->post(route('client.single-entry.store'), [
            'month' => '2026-12',
            'occurrence_ids' => array_map(fn (ClassSchedule $o) => $o->id, $occurrences),
        ]);
    }

    public function test_client_without_pass_buys_several_entries_for_40_each(): void
    {
        $client = $this->client();
        $a = $this->occurrence('2026-12-15');
        $b = $this->occurrence('2026-12-18', '17:55');

        $this->buy($client, [$a, $b])->assertRedirect(route('client.classes.index', ['month' => '2026-12']))->assertSessionHas('success');

        $membership = $client->memberships()->sole();
        $this->assertSame($this->standard->id, $membership->membership_type_id);
        $this->assertEquals(80, (float) $membership->price_locked);
        $this->assertSame(2, $membership->entries_remaining);
        $this->assertSame('2026-12-31', $membership->end_date->toDateString());

        $this->assertSame(2, Reservation::where('membership_id', $membership->id)
            ->where('kind', ReservationKind::OpenEntry)->where('status', ReservationStatus::Confirmed)->count());

        // wpłata najpóźniej na pierwszych zajęciach
        $this->assertSame('2026-12-15', PaymentDeadline::for($membership->fresh())->toDateString());
    }

    public function test_client_with_pass_pays_20_for_extra_training_and_can_still_enroll_next_month(): void
    {
        $client = $this->client();
        $this->closedMembership($client);
        $a = $this->occurrence('2026-12-16');

        $this->buy($client, [$a])->assertSessionHas('success');

        $single = $client->memberships()->where('membership_type_id', $this->extra->id)->sole();
        $this->assertEquals(20, (float) $single->price_locked);

        $this->actingAs($client->user)->get(route('client.single-entry.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Client/SingleEntry')->where('price', 20)->where('isExtra', true));
    }

    public function test_single_entry_does_not_count_as_monthly_enrollment(): void
    {
        $client = $this->client();
        $a = $this->occurrence('2026-12-16');
        $this->buy($client, [$a])->assertSessionHas('success');

        $this->actingAs($client->user)->get(route('client.enrollment.create', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('alreadyEnrolled', false));
    }

    public function test_full_cancelled_past_and_already_booked_classes_are_refused(): void
    {
        $client = $this->client();
        $full = $this->occurrence('2026-12-16', '19:00', 1);
        Reservation::factory()->create(['class_schedule_id' => $full->id, 'status' => ReservationStatus::Confirmed]);
        $cancelled = $this->occurrence('2026-12-17');
        $cancelled->update(['status' => ClassOccurrenceStatus::Cancelled]);
        $past = $this->occurrence('2026-12-14', '06:00');
        $ok = $this->occurrence('2026-12-18');

        foreach ([$full, $cancelled, $past] as $bad) {
            $this->buy($client, [$ok, $bad])->assertSessionHas('error');
        }

        // nic nie kupione — wszystko albo nic
        $this->assertSame(0, $client->memberships()->count());

        $this->buy($client, [$ok])->assertSessionHas('success');
        $this->buy($client, [$ok])->assertSessionHas('error');
        $this->assertSame(1, $client->memberships()->count());

        // lista do wyboru: tylko zajęcia z wolnym miejscem, na które jeszcze nie jest zapisana
        $this->actingAs($client->user)->get(route('client.single-entry.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('days', []));
    }

    public function test_early_release_returns_entry_to_rebook_and_late_release_forfeits_it(): void
    {
        $client = $this->client();
        $a = $this->occurrence('2026-12-15');
        $b = $this->occurrence('2026-12-18');
        $this->buy($client, [$a])->assertSessionHas('success');

        $reservation = Reservation::where('client_id', $client->id)->where('class_schedule_id', $a->id)->sole();
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $reservation))->assertSessionHas('success');

        // wejście wróciło — zapis na inny termin w „Wolnych miejscach”
        $this->actingAs($client->user)->post(route('client.free-spots.store', $b))->assertSessionHas('success');
        $moved = Reservation::where('client_id', $client->id)->where('class_schedule_id', $b->id)->sole();
        $this->assertSame(ReservationKind::OpenEntry, $moved->kind);
        $this->assertSame($reservation->membership_id, $moved->membership_id);

        // za późno (30 min przed) — wejście przepada
        $this->travelTo(CarbonImmutable::parse('2026-12-18 18:30'));
        $c = $this->occurrence('2026-12-21');
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $moved), ['acknowledge_late' => true])->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $c))->assertSessionHas('error');
    }

    public function test_entry_is_valid_only_until_end_of_month(): void
    {
        $client = $this->client();
        $a = $this->occurrence('2026-12-15');
        $january = $this->occurrence('2027-01-05');
        $this->buy($client, [$a])->assertSessionHas('success');

        $reservation = Reservation::where('client_id', $client->id)->sole();
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $reservation))->assertSessionHas('success');

        $this->actingAs($client->user)->post(route('client.free-spots.store', $january))->assertSessionHas('error');
    }

    public function test_my_classes_shows_month_with_only_single_entries(): void
    {
        $client = $this->client();
        $this->buy($client, [$this->occurrence('2026-12-15')])->assertSessionHas('success');
        $this->buy($client, [$this->occurrence('2026-12-18')])->assertSessionHas('success');

        $this->actingAs($client->user)->get(route('client.classes.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.type_name', 'Wejścia jednorazowe')
                ->where('membership.price', '80.00')
                ->has('membership.reservations', 2));
    }

    public function test_my_classes_with_pass_also_lists_bought_entries(): void
    {
        $client = $this->client();
        $this->closedMembership($client);
        $this->buy($client, [$this->occurrence('2026-12-16')])->assertSessionHas('success');

        $this->actingAs($client->user)->get(route('client.classes.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->whereNot('membership.type_name', 'Wejścia jednorazowe')
                ->has('membership.reservations', 1));
    }
}
