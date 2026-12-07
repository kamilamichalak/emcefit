<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\FreeSpots;
use App\Domain\Reservations\Models\EnrollmentWindow;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Actions\GenerateMonthlySchedule;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ClassTypeSeeder;
use Database\Seeders\MembershipTypeSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Przypadki brzegowe zasad odrabiania od 2027 i zgodność wstecz (grudzień 2026 bez zmian).
 */
class MakeupRules2027EdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    private function client(): Client
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        return $client->fresh();
    }

    private function occurrence(string $date, string $time = '19:00', int $capacity = 20): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())
            ->create(['start_time' => $time, 'capacity' => $capacity]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    private function membership(Client $client, string $month): Membership
    {
        $start = CarbonImmutable::parse($month);

        return Membership::factory()->paid()->create([
            'client_id' => $client->id,
            'membership_type_id' => MembershipType::factory()->create()->id,
            'start_date' => $start->toDateString(),
            'end_date' => $start->endOfMonth()->toDateString(),
        ]);
    }

    private function fixed(Client $client, Membership $membership, ClassSchedule $occurrence): Reservation
    {
        return Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => $membership->id,
            'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed,
            'kind' => ReservationKind::Fixed,
        ]);
    }

    private function cancel(ClassSchedule $occurrence): void
    {
        $this->actingAs($this->admin())
            ->patch(route('admin.schedule.occurrences.cancel', $occurrence), ['reason' => 'choroba'])
            ->assertSessionHas('success');
    }

    private function legacyCredit(Client $client, string $classDate, string $createdAt, bool $endOfMonth = true): MakeupCredit
    {
        $r = Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => Membership::factory()->paid()->create(['client_id' => $client->id])->id,
            'class_schedule_id' => $this->occurrence($classDate)->id,
            'status' => ReservationStatus::Released,
        ]);
        $credit = new MakeupCredit(['client_id' => $client->id, 'source_reservation_id' => $r->id, 'expires_end_of_month' => $endOfMonth, 'used' => false]);
        $credit->created_at = CarbonImmutable::parse($createdAt);
        $credit->save();

        return $credit;
    }

    public function test_december_credits_without_valid_until_work_exactly_as_before(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
        $client = $this->client();
        $older = $this->legacyCredit($client, '2026-12-02', '2026-12-01 09:00');
        $newer = $this->legacyCredit($client, '2026-12-03', '2026-12-02 09:00');
        $this->legacyCredit($client, '2026-11-20', '2026-11-15 09:00'); // listopadowe — wygasło

        $freeSpots = app(FreeSpots::class);
        $this->assertSame(2, $client->makeupCredits()->available()->count());
        // najstarsze najpierw, tylko w grudniu
        $this->assertSame($older->id, $freeSpots->makeupCreditFor($client, CarbonImmutable::parse('2026-12-20 18:00'))->id);
        $this->assertNull($freeSpots->makeupCreditFor($client, CarbonImmutable::parse('2027-01-05 18:00')));
        $this->assertSame('31 grudnia', $freeSpots->makeupUntil($client));

        // lista wolnych miejsc: tylko grudzień, nawet z karnetem na styczeń
        $this->membership($client, '2027-01-01');
        $dec = $this->occurrence('2026-12-20', '18:00');
        $jan = $this->occurrence('2027-01-05', '18:00');
        $ids = $freeSpots->available($client->fresh())->pluck('occurrence.id');
        $this->assertTrue($ids->contains($dec->id));
        $this->assertFalse($ids->contains($jan->id));

        // 1 stycznia grudniowe przepadają
        $this->travelTo(CarbonImmutable::parse('2027-01-01 08:00'));
        $this->assertSame(0, $client->makeupCredits()->available()->count());
        $this->assertNull($freeSpots->makeupUntil($client));
        $this->assertSame(1, $newer->fresh()->used ? 0 : 1, 'nic nie oznaczyło ich jako wykorzystane');
    }

    public function test_own_release_in_january_2027_stays_monthly(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00'));
        $client = $this->client();
        $res = $this->fixed($client, $this->membership($client, '2027-01-01'), $this->occurrence('2027-01-20'));

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $res))->assertSessionHas('success');

        $credit = $client->makeupCredits()->sole();
        $this->assertTrue($credit->expires_end_of_month);
        $this->assertNull($credit->valid_until);
        $this->membership($client, '2027-02-01');
        $this->assertNull(app(FreeSpots::class)->makeupCreditFor($client->fresh(), CarbonImmutable::parse('2027-02-03 18:00')), 'własna nieobecność — tylko w styczniu');
    }

    public function test_monthly_credit_is_used_before_the_30_day_one_and_30_day_one_covers_february(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
        $client = $this->client();
        $jan = $this->membership($client, '2027-01-01');
        $this->membership($client, '2027-02-01');

        $own = $this->fixed($client, $jan, $this->occurrence('2027-01-22'));
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $own));
        $cancelled = $this->occurrence('2027-01-27');
        $this->fixed($client, $jan, $cancelled);
        $this->cancel($cancelled);

        $monthly = $client->makeupCredits()->whereNull('valid_until')->sole();
        $studio = $client->makeupCredits()->whereNotNull('valid_until')->sole();
        $this->assertSame('2027-02-26', $studio->valid_until->toDateString());

        $freeSpots = app(FreeSpots::class);
        $this->assertSame($monthly->id, $freeSpots->makeupCreditFor($client, CarbonImmutable::parse('2027-01-25 18:00'))->id);
        $this->assertSame($studio->id, $freeSpots->makeupCreditFor($client, CarbonImmutable::parse('2027-02-10 18:00'))->id);
        $this->assertSame('31 stycznia', $freeSpots->makeupUntil($client));

        // lista wolnych miejsc pokazuje też luty (do 26.02), ale nie później
        $febOk = $this->occurrence('2027-02-26', '18:00');
        $febLate = $this->occurrence('2027-02-27', '18:00');
        $ids = $freeSpots->available($client->fresh())->pluck('occurrence.id');
        $this->assertTrue($ids->contains($febOk->id));
        $this->assertFalse($ids->contains($febLate->id));

        // zapis na styczeń zużywa miesięczne, na luty — 30-dniowe
        $janClass = $this->occurrence('2027-01-25', '18:00');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $janClass))->assertSessionHas('success');
        $this->assertTrue($monthly->fresh()->used);
        $this->assertFalse($studio->fresh()->used);
        $this->actingAs($client->user)->post(route('client.free-spots.store', $febOk))->assertSessionHas('success');
        $this->assertTrue($studio->fresh()->used);
    }

    public function test_free_spots_list_hides_february_without_february_membership(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-25 10:00'));
        $client = $this->client();
        $cancelled = $this->occurrence('2027-01-27');
        $this->fixed($client, $this->membership($client, '2027-01-01'), $cancelled);
        $this->cancel($cancelled);
        $jan = $this->occurrence('2027-01-29', '18:00');
        $feb = $this->occurrence('2027-02-03', '18:00');

        $ids = app(FreeSpots::class)->available($client)->pluck('occurrence.id');
        $this->assertTrue($ids->contains($jan->id));
        $this->assertFalse($ids->contains($feb->id));

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('makeupUntil', '26 lutego'));
        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('makeupUntil', '26 lutego'));
    }

    public function test_releasing_a_makeup_booked_with_30_day_credit_returns_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00'));
        $client = $this->client();
        $cancelled = $this->occurrence('2027-01-20');
        $this->fixed($client, $this->membership($client, '2027-01-01'), $cancelled);
        $this->cancel($cancelled);

        $other = $this->occurrence('2027-01-14', '18:00');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $other))->assertSessionHas('success');
        $makeup = Reservation::where('class_schedule_id', $other->id)->sole();
        $this->assertSame(0, $client->makeupCredits()->available()->count());

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $makeup))->assertSessionHas('success');
        $credit = $client->makeupCredits()->sole();
        $this->assertFalse($credit->used);
        $this->assertSame('2027-02-19', $credit->valid_until->toDateString());
    }

    public function test_restoring_a_2027_cancelled_class_removes_unused_credit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00'));
        $client = $this->client();
        $occurrence = $this->occurrence('2027-01-20');
        $res = $this->fixed($client, $this->membership($client, '2027-01-01'), $occurrence);
        $this->cancel($occurrence);
        $this->assertSame(1, $client->makeupCredits()->count());

        $this->actingAs($this->admin())->patch(route('admin.schedule.occurrences.restore', $occurrence));

        $this->assertSame(0, $client->makeupCredits()->count());
        $this->assertSame(ReservationStatus::Confirmed, $res->fresh()->status);
    }

    public function test_waitlist_promotion_skips_client_whose_30_day_credit_does_not_cover_february(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-25 10:00'));
        $feb = $this->occurrence('2027-02-03', '18:00', capacity: 1);

        $holder = $this->client();
        $holderRes = $this->fixed($holder, $this->membership($holder, '2027-02-01'), $feb);

        // czeka na luty z 30-dniowym odrobieniem, ale bez karnetu na luty (np. wpis z ręki)
        $waiting = $this->client();
        $cancelled = $this->occurrence('2027-01-27');
        $this->fixed($waiting, $this->membership($waiting, '2027-01-01'), $cancelled);
        $this->cancel($cancelled);
        $waitRes = Reservation::factory()->create([
            'client_id' => $waiting->id,
            'class_schedule_id' => $feb->id,
            'status' => ReservationStatus::Waitlist,
            'kind' => ReservationKind::Makeup,
        ]);

        $this->actingAs($holder->user)->patch(route('client.reservations.cancel', $holderRes))->assertSessionHas('success');

        $this->assertNotSame(ReservationStatus::Confirmed, $waitRes->fresh()->status);
        $this->assertFalse($waiting->makeupCredits()->sole()->used);
    }

    public function test_class_note_shows_valid_until_and_expired(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00'));
        $client = $this->client();
        $occurrence = $this->occurrence('2027-01-20');
        $this->fixed($client, $this->membership($client, '2027-01-01'), $occurrence);
        $this->cancel($occurrence);

        $this->actingAs($client->user)->get(route('client.classes.index', ['month' => '2027-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.0.release_note', 'odwołane przez studio (choroba) — do odrobienia do 19 lutego'));

        $this->travelTo(CarbonImmutable::parse('2027-02-20 10:00'));
        $reservation = Reservation::where('client_id', $client->id)->sole();
        $this->assertStringEndsWith('odrobienie wygasło', $reservation->releaseNote() ?? $reservation->cancelledNote());
    }

    public function test_admin_client_card_shows_valid_until(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00'));
        $client = $this->client();
        $occurrence = $this->occurrence('2027-01-20');
        $this->fixed($client, $this->membership($client, '2027-01-01'), $occurrence);
        $this->cancel($occurrence);

        $this->actingAs($this->admin())->get(route('admin.clients.show', $client))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits.0.valid_until', '19.02.2027')
                ->where('makeupCredits.0.state', 'available'));
    }

    public function test_shortened_variant_still_gives_30_day_credit_for_studio_cancellation_in_skipped_week(): void
    {
        $this->seed(ClassTypeSeeder::class);
        $this->seed(MembershipTypeSeeder::class);
        CarbonImmutable::setTestNow('2027-03-01 08:00');

        try {
            $month = CarbonImmutable::parse('2027-03-01');
            $groups = collect(range(0, 2))->map(
                fn (int $i) => ClassGroup::factory()->forMonth($month)->create(['weekday' => 1, 'start_time' => "1{$i}:00"]),
            );
            app(GenerateMonthlySchedule::class)->handle($month);
            EnrollmentWindow::factory()->forMonth($month)->open()->create();

            // studio odwołuje z góry jedną z grup 15.03; klientka i tak pomija tygodnie 8 i 15 marca
            $cancelledId = ClassSchedule::query()->where('date', '2027-03-15')->where('class_group_id', $groups[0]->id)->value('id');
            ClassSchedule::whereKey($cancelledId)->update(['status' => ClassOccurrenceStatus::Cancelled]);

            $client = $this->client();
            $absent = ClassSchedule::query()->whereIn('date', ['2027-03-08', '2027-03-15'])->whereKeyNot($cancelledId)->pluck('id')->all();

            $this->actingAs($client->user)->post(route('client.enrollment.store'), [
                'month' => '2027-03',
                'class_group_ids' => $groups->pluck('id')->all(),
                'absences' => $absent,
            ])->assertRedirect();

            $this->assertNotNull($client->memberships()->sole()->first_entry_date, 'krótszy wariant');
            $credit = $client->makeupCredits()->sole();
            $this->assertSame($cancelledId, $credit->sourceReservation->class_schedule_id);
            $this->assertFalse($credit->expires_end_of_month);
            $this->assertSame('2027-04-14', $credit->valid_until->toDateString());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_monthly_variant_in_2027_keeps_makeups_for_every_absence(): void
    {
        $this->seed(ClassTypeSeeder::class);
        $this->seed(MembershipTypeSeeder::class);
        CarbonImmutable::setTestNow('2027-03-01 08:00');

        try {
            $month = CarbonImmutable::parse('2027-03-01');
            $group = ClassGroup::factory()->forMonth($month)->create(['weekday' => 1, 'start_time' => '10:00']);
            app(GenerateMonthlySchedule::class)->handle($month);
            EnrollmentWindow::factory()->forMonth($month)->open()->create();

            $client = $this->client();
            // 1x/tydzień nie ma krótszego wariantu w cenniku — opuszczony tydzień nadal daje odrobienie
            $absent = ClassSchedule::query()->where('date', '2027-03-15')->pluck('id')->all();

            $this->actingAs($client->user)->post(route('client.enrollment.store'), [
                'month' => '2027-03',
                'class_group_ids' => [$group->id],
                'absences' => $absent,
            ])->assertRedirect();

            $this->assertNull($client->memberships()->sole()->first_entry_date, 'pełny karnet miesięczny');
            $this->assertSame(1, $client->makeupCredits()->count(), 'nieobecność daje odrobienie');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
