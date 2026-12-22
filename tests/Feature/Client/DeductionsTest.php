<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Deductions;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\MakeupCredit;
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
 * Odliczenia za zajęcia odwołane przez studio (od 2027, plan zaakceptowany przez Majkę 7.12.2026).
 */
class DeductionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        $this->admin = tap(User::factory()->create())->assignRole('admin');
    }

    private function client(): Client
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        return $client->fresh();
    }

    /**
     * Karnet 1x/tydzień (140 zł) na zajęcia w podane dni miesiąca.
     *
     * @param  list<string>  $dates
     * @return array{0: Client, 1: Membership, 2: list<ClassSchedule>}
     */
    private function enrolled(array $dates, bool $paid = true, ?Client $client = null): array
    {
        $client ??= $this->client();
        $start = CarbonImmutable::parse($dates[0])->startOfMonth();
        $type = MembershipType::factory()->create(['sessions_per_week' => 1, 'price' => 140, 'name' => 'Zamknięty 1x/tydzień']);
        $factory = Membership::factory();
        $membership = ($paid ? $factory->paid() : $factory)->create([
            'client_id' => $client->id,
            'membership_type_id' => $type->id,
            'start_date' => $start->toDateString(),
            'end_date' => $start->endOfMonth()->toDateString(),
        ]);
        $group = ClassGroup::factory()->forMonth($start)->create(['start_time' => '19:00']);

        $occurrences = collect($dates)->map(function (string $date) use ($group, $client, $membership, $paid) {
            $occurrence = ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => '19:00']);
            Reservation::factory()->create([
                'client_id' => $client->id,
                'membership_id' => $membership->id,
                'class_schedule_id' => $occurrence->id,
                'status' => $paid ? ReservationStatus::Confirmed : ReservationStatus::PendingPayment,
                'kind' => ReservationKind::Fixed,
            ]);

            return $occurrence;
        })->all();

        return [$client, $membership, $occurrences];
    }

    private function cancel(ClassSchedule $occurrence, bool $holiday = false): void
    {
        $this->actingAs($this->admin)
            ->patch(route('admin.schedule.occurrences.cancel', $occurrence), ['reason' => 'choroba', 'holiday' => $holiday])
            ->assertSessionHas('success');
    }

    private const FEB = ['2027-02-03', '2027-02-10', '2027-02-17', '2027-02-24'];

    public function test_cancellation_below_four_weeks_offers_deduction_and_client_can_choose_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);

        $this->cancel($occ[1]);

        $credit = $client->makeupCredits()->sole();
        $this->assertSame('35.00', $credit->deduction_amount);

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('upcoming.0.deduction', ['credit_id' => $credit->id, 'amount' => 35])
                ->where('pendingDeduction', 0));

        $this->actingAs($client->user)->post(route('client.deductions.store', $credit))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '35 zł'));

        $credit->refresh();
        $this->assertTrue($credit->used);
        $this->assertNotNull($credit->deducted_at);
        $this->assertSame(0, $client->makeupCredits()->available()->count());

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pendingDeduction', 35)
                ->where('upcoming.0.deduction', null)
                ->where('upcoming.0.cancelled_note', fn ($n) => str_contains($n, 'zamienione na odliczenie 35 zł')));

        // drugi klik nic nie zmienia
        $this->actingAs($client->user)->post(route('client.deductions.store', $credit))->assertSessionHas('error');
    }

    public function test_deduction_is_subtracted_from_next_membership_price(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);
        $deductions = app(Deductions::class);
        $this->assertTrue($deductions->convert($client->makeupCredits()->sole()));

        $march = Membership::factory()->create([
            'client_id' => $client->id,
            'membership_type_id' => MembershipType::factory()->create(['sessions_per_week' => 1, 'price' => 140])->id,
            'start_date' => '2027-03-01',
            'end_date' => '2027-03-31',
        ]);

        $this->assertSame(35.0, $deductions->applyTo($march));
        $this->assertSame('105.00', $march->fresh()->price_locked);
        $this->assertSame(140.0, $deductions->basePrice($march->fresh()));
        $this->assertSame($march->id, $client->makeupCredits()->sole()->deduction_membership_id);
        $this->assertSame(0.0, $deductions->pendingTotal($client));
        $this->assertStringContainsString('odliczone 35 zł od karnetu na marzec', $occ[1]->reservations()->sole()->cancelledNote());
    }

    public function test_client_who_released_before_cancellation_gets_only_a_makeup(): void
    {
        // Maja 21.12: kto zwolnił miejsce przed odwołaniem, ma tylko odrobienie, bez wyboru odliczenia
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $own = $occ[2]->reservations()->sole();

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $own))->assertSessionHasNoErrors();
        $this->cancel($occ[2]);

        $credit = $client->makeupCredits()->sole();
        $this->assertSame($own->id, $credit->source_reservation_id);
        $this->assertNull($credit->deduction_amount);
        $this->assertFalse(app(Deductions::class)->canConvert($credit));
    }

    public function test_early_release_does_not_take_the_deduction_slot_of_a_real_cancellation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $occ[1]->reservations()->sole()));
        $this->cancel($occ[1]);
        $this->cancel($occ[3]);

        $own = $occ[1]->reservations()->sole()->makeupCredit;
        $studio = $occ[3]->reservations()->sole()->makeupCredit;
        $this->assertNull($own->deduction_amount);
        $this->assertSame('35.00', $studio->deduction_amount);
    }

    public function test_holiday_cancellation_gives_only_a_makeup(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);

        $this->cancel($occ[1], holiday: true);

        $this->assertTrue($occ[1]->fresh()->holiday);
        $this->assertNull($client->makeupCredits()->sole()->deduction_amount);
    }

    public function test_five_week_month_gives_deduction_only_below_four_classes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-02 10:00'));
        [$client, , $occ] = $this->enrolled(['2027-03-03', '2027-03-10', '2027-03-17', '2027-03-24', '2027-03-31']);

        $this->cancel($occ[1]);
        $this->assertNull($client->makeupCredits()->sole()->deduction_amount, 'zostają 4 zajęcia — pełne tygodnie');

        $this->cancel($occ[2]);
        $amounts = $client->makeupCredits()->get()->sortBy('id')->pluck('deduction_amount')->all();
        // odliczenie tylko za brakujące zajęcia — dostaje je wcześniejsze odwołanie
        $this->assertSame(['35.00', null], array_values($amounts));
    }

    public function test_restoring_class_takes_back_the_deduction_right(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);
        $this->cancel($occ[2]);
        $this->assertSame(2, $client->makeupCredits()->whereNotNull('deduction_amount')->count());

        $this->actingAs($this->admin)->patch(route('admin.schedule.occurrences.restore', $occ[2]))->assertSessionHasNoErrors();

        $this->assertSame(1, $client->makeupCredits()->count());
        $this->assertSame('35.00', $client->makeupCredits()->sole()->deduction_amount);
    }

    public function test_unused_makeup_converts_itself_after_validity(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);
        $this->assertSame('2027-03-12', $client->makeupCredits()->sole()->valid_until->toDateString());

        $this->travelTo(CarbonImmutable::parse('2027-03-12 20:00'));
        $this->actingAs($client->user)->get(route('client.dashboard'));
        $this->assertNull($client->makeupCredits()->sole()->deducted_at, 'ostatni dzień ważności — jeszcze odrobienie');

        $this->travelTo(CarbonImmutable::parse('2027-03-13 09:00'));
        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pendingDeduction', 35));
        $this->assertNotNull($client->makeupCredits()->sole()->deducted_at);
    }

    public function test_unpaid_membership_gives_no_deduction_until_paid(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB, paid: false);
        $this->cancel($occ[1]);
        $credit = $client->makeupCredits()->sole();

        $this->actingAs($client->user)->post(route('client.deductions.store', $credit))->assertSessionHas('error');

        $this->travelTo(CarbonImmutable::parse('2027-03-20 09:00'));
        $this->assertSame(0, app(Deductions::class)->convertExpired($client));
    }

    public function test_refund_list_after_two_months_without_enrollment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);
        $credit = $client->makeupCredits()->sole();
        app(Deductions::class)->convert($credit);

        $this->travelTo(CarbonImmutable::parse('2027-04-30 10:00'));
        $this->assertCount(0, app(Deductions::class)->refundsDue());

        $this->travelTo(CarbonImmutable::parse('2027-05-01 10:00'));
        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('refundsDue', 1)
                ->where('refundsDue.0.amount', 35));

        $this->actingAs($this->admin)->post(route('admin.deductions.refund', $credit))->assertSessionHas('success');
        $this->assertNotNull($credit->fresh()->refunded_at);
        $this->assertCount(0, app(Deductions::class)->refundsDue());
        $this->assertSame(0.0, app(Deductions::class)->pendingTotal($client));
    }

    public function test_december_cancellations_are_untouched(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
        [$client, , $occ] = $this->enrolled(['2026-12-09', '2026-12-16', '2026-12-23', '2026-12-30']);

        $this->cancel($occ[1]);

        $this->assertNull($client->makeupCredits()->sole()->deduction_amount);
    }

    public function test_client_cannot_convert_someone_elses_credit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);

        $this->actingAs($this->client()->user)
            ->post(route('client.deductions.store', $client->makeupCredits()->sole()))
            ->assertForbidden();
    }

    public function test_admin_card_shows_deduction_state(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-08 10:00'));
        [$client, , $occ] = $this->enrolled(self::FEB);
        $this->cancel($occ[1]);

        $this->actingAs($this->admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits.0.state', 'available')
                ->where('makeupCredits.0.deduction_amount', 35));

        app(Deductions::class)->convert(MakeupCredit::sole());

        $this->actingAs($this->admin)->get(route('admin.clients.show', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits.0.state', 'deducted')
                ->where('makeupCredits.0.deduction_note', 'czeka na odjęcie przy zapisie'));
    }
}
