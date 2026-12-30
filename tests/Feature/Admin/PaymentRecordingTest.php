<?php

namespace Tests\Feature\Admin;

use App\Domain\Memberships\Models\Membership;
use App\Domain\Payments\Enums\PaymentStatus;
use App\Domain\Payments\Models\Payment;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Models\ClassSchedule;
use Carbon\CarbonImmutable;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PaymentRecordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_form_suggests_the_transfer_title_for_the_membership_month(): void
    {
        $membership = Membership::factory()->create(['start_date' => '2026-11-01']);

        $this->actingAs($this->admin())
            ->get(route('admin.memberships.payments.create', $membership))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Payments/Create')
                ->where('membership.suggested_title', 'zajęcia fitness, '.$membership->client->user->name.', listopad 2026'));
    }

    public function test_non_admin_cannot_register_payment(): void
    {
        $membership = Membership::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('admin.memberships.payments.store', $membership), [
                'amount' => 100,
            ])
            ->assertForbidden();
    }

    public function test_admin_registers_a_pending_payment(): void
    {
        $membership = Membership::factory()->create();

        $this->actingAs($this->admin())
            ->post(route('admin.memberships.payments.store', $membership), [
                'amount' => 160,
                'reported_date' => '2026-09-01',
                'mark_settled' => false,
                'transfer_title' => 'Karnet wrzesień',
            ])
            ->assertRedirect(route('admin.clients.show', $membership->client_id));

        $payment = Payment::sole();

        $this->assertSame($membership->id, $payment->membership_id);
        $this->assertSame($membership->client_id, $payment->client_id);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertNull($payment->settled_date);
        $this->assertSame('160.00', $payment->amount);
    }

    public function test_admin_can_register_a_payment_already_settled(): void
    {
        $membership = Membership::factory()->create();

        $this->actingAs($this->admin())
            ->post(route('admin.memberships.payments.store', $membership), [
                'amount' => 160,
                'mark_settled' => true,
            ])
            ->assertRedirect();

        $payment = Payment::sole();

        $this->assertSame(PaymentStatus::Settled, $payment->status);
        $this->assertNotNull($payment->settled_date);
    }

    public function test_admin_marks_pending_payment_as_settled(): void
    {
        $payment = Payment::factory()->create();

        $this->actingAs($this->admin())
            ->patch(route('admin.payments.status', $payment), ['status' => PaymentStatus::Settled->value])
            ->assertRedirect();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Settled, $payment->status);
        $this->assertNotNull($payment->settled_date);
    }

    public function test_admin_reverts_settled_payment_to_pending(): void
    {
        $payment = Payment::factory()->settled()->create();

        $this->actingAs($this->admin())
            ->patch(route('admin.payments.status', $payment), ['status' => PaymentStatus::Pending->value])
            ->assertRedirect();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertNull($payment->settled_date);
    }

    public function test_payment_status_value_is_validated(): void
    {
        $payment = Payment::factory()->create();

        $this->actingAs($this->admin())
            ->patch(route('admin.payments.status', $payment), ['status' => 'nieznany'])
            ->assertSessionHasErrors('status');
    }

    private function deleteMembership(Membership $membership)
    {
        return $this->actingAs($this->admin())->delete(route('admin.memberships.destroy', $membership));
    }

    private function reservationOn(Membership $membership, string $date, array $attrs = []): Reservation
    {
        return Reservation::factory()->create(array_merge([
            'membership_id' => $membership->id,
            'class_schedule_id' => ClassSchedule::factory()->create(['date' => $date, 'start_time' => '18:00'])->id,
            'status' => ReservationStatus::Confirmed,
        ], $attrs));
    }

    public function test_membership_with_attended_class_cannot_be_deleted(): void
    {
        $membership = Membership::factory()->create();
        $reservation = $this->reservationOn($membership, CarbonImmutable::today()->subDays(3)->toDateString());

        $this->deleteMembership($membership)->assertRedirect()->assertSessionHas('error');

        $this->assertDatabaseHas('memberships', ['id' => $membership->id]);
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id]);
    }

    public function test_membership_whose_credit_was_used_cannot_be_deleted(): void
    {
        $membership = Membership::factory()->create();
        $released = $this->reservationOn($membership, CarbonImmutable::today()->subDays(3)->toDateString(), ['status' => ReservationStatus::Released]);
        MakeupCredit::factory()->used()->create(['source_reservation_id' => $released->id, 'client_id' => $membership->client_id]);

        $this->deleteMembership($membership)->assertSessionHas('error');

        $this->assertDatabaseHas('memberships', ['id' => $membership->id]);
    }

    // Natalia Sz. 28.12: grudzień kliknięty przez pomyłkę — jedyne zajęcia odwołane przez studio (nieużyte odrobienie), wpłata zaksięgowana
    public function test_paid_mistaken_membership_with_only_cancelled_class_can_be_deleted(): void
    {
        $membership = Membership::factory()->create();
        Payment::factory()->settled()->create(['membership_id' => $membership->id, 'client_id' => $membership->client_id]);
        $released = $this->reservationOn($membership, CarbonImmutable::today()->addDays(2)->toDateString(), ['status' => ReservationStatus::Released]);
        $credit = MakeupCredit::factory()->create(['source_reservation_id' => $released->id, 'client_id' => $membership->client_id]);

        $this->deleteMembership($membership)->assertRedirect(route('admin.clients.show', $membership->client_id))->assertSessionHas('success');

        $this->assertDatabaseMissing('memberships', ['id' => $membership->id]);
        $this->assertDatabaseMissing('reservations', ['id' => $released->id]);
        $this->assertDatabaseMissing('makeup_credits', ['id' => $credit->id]);
        $this->assertSame(0, Payment::where('membership_id', $membership->id)->count());
    }

    // Zuza G. 24.12: karnet na przyszły miesiąc z samymi przyszłymi zapisami
    public function test_next_month_membership_with_future_reservations_can_be_deleted_and_makeup_credit_returns(): void
    {
        $membership = Membership::factory()->create();
        $future = $this->reservationOn($membership, CarbonImmutable::today()->addDays(10)->toDateString());
        $otherCredit = MakeupCredit::factory()->used()->create(['client_id' => $membership->client_id]);
        $makeup = $this->reservationOn($membership, CarbonImmutable::today()->addDays(5)->toDateString(), [
            'kind' => ReservationKind::Makeup, 'makeup_credit_id' => $otherCredit->id,
        ]);
        $other = Membership::factory()->create(['client_id' => $membership->client_id]);
        $kept = $this->reservationOn($other, CarbonImmutable::today()->subDays(1)->toDateString());

        $this->deleteMembership($membership)->assertSessionHas('success');

        $this->assertDatabaseMissing('reservations', ['id' => $future->id]);
        $this->assertDatabaseMissing('reservations', ['id' => $makeup->id]);
        $this->assertFalse($otherCredit->fresh()->used);
        $this->assertDatabaseHas('reservations', ['id' => $kept->id]);
        $this->assertDatabaseHas('memberships', ['id' => $other->id]);
    }

    public function test_membership_without_reservations_can_be_deleted(): void
    {
        $membership = Membership::factory()->create();

        $this->deleteMembership($membership)->assertRedirect(route('admin.clients.show', $membership->client_id));

        $this->assertDatabaseMissing('memberships', ['id' => $membership->id]);
    }

    public function test_client_card_offers_delete_only_when_nothing_was_used(): void
    {
        $fresh = Membership::factory()->create(['start_date' => CarbonImmutable::today()->addMonthNoOverflow()->startOfMonth()]);
        Payment::factory()->settled()->create(['membership_id' => $fresh->id, 'client_id' => $fresh->client_id, 'amount' => 120]);
        $this->reservationOn($fresh, CarbonImmutable::today()->addDays(20)->toDateString());
        $used = Membership::factory()->create(['client_id' => $fresh->client_id, 'start_date' => CarbonImmutable::today()->startOfMonth()]);
        $this->reservationOn($used, CarbonImmutable::today()->subDays(1)->toDateString());

        $this->actingAs($this->admin())
            ->get(route('admin.clients.show', $fresh->client_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memberships', fn ($ms) => collect($ms)->firstWhere('id', $fresh->id)['can_delete'] === true
                    && (float) collect($ms)->firstWhere('id', $fresh->id)['paid_total'] === 120.0
                    && collect($ms)->firstWhere('id', $used->id)['can_delete'] === false));
    }

    public function test_client_card_shows_top_up_only_when_settled_payments_do_not_cover_the_price(): void
    {
        $membership = Membership::factory()->create(['price_locked' => 220]);
        $admin = $this->admin();

        // bez wpłaty → zwykłe „Dodaj płatność”
        $this->actingAs($admin)->get(route('admin.clients.show', $membership->client_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memberships.0.is_paid', false)
                ->where('memberships.0.amount_due', 220));

        // zapłacone 170 (np. przed zmianą na droższy karnet) → dopłata 50 i taka podpowiedź kwoty
        Payment::factory()->create(['membership_id' => $membership->id, 'client_id' => $membership->client_id, 'amount' => 170, 'status' => PaymentStatus::Settled]);
        $this->actingAs($admin)->get(route('admin.clients.show', $membership->client_id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memberships.0.is_paid', true)
                ->where('memberships.0.amount_due', 50));
        $this->actingAs($admin)->get(route('admin.memberships.payments.create', $membership))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('membership.suggested_amount', 50));

        // dopłacone → nic do zrobienia
        Payment::factory()->create(['membership_id' => $membership->id, 'client_id' => $membership->client_id, 'amount' => 50, 'status' => PaymentStatus::Settled]);
        $this->actingAs($admin)->get(route('admin.clients.show', $membership->client_id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memberships.0.amount_due', 0));
    }
}
