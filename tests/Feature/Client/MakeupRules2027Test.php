<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\FreeSpots;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Actions\GenerateMonthlySchedule;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Domain\Reservations\Models\EnrollmentWindow;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\ClassTypeSeeder;
use Database\Seeders\MembershipTypeSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Zasady odrabiania od 1.01.2027 (ustalenia z Majką, 6.12.2026):
 * odwołanie przez studio → odrobienie ważne od ogłoszenia do 30 dni po zajęciach,
 * w innym miesiącu tylko z karnetem na ten miesiąc; tańszy karnet za cały opuszczony
 * tydzień → za ten tydzień bez odrobień.
 */
class MakeupRules2027Test extends TestCase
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

    private function occurrence(string $date, string $time = '19:00'): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())
            ->create(['start_time' => $time, 'capacity' => 20]);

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

    private function cancelledWithFixedClient(string $date): Client
    {
        $client = $this->client();
        $occurrence = $this->occurrence($date);
        Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => $this->membership($client, CarbonImmutable::parse($date)->startOfMonth()->toDateString())->id,
            'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed,
            'kind' => ReservationKind::Fixed,
        ]);

        $this->actingAs($this->admin())
            ->patch(route('admin.schedule.occurrences.cancel', $occurrence), ['reason' => 'choroba'])
            ->assertSessionHas('success');

        return $client;
    }

    public function test_studio_cancellation_in_2027_is_valid_30_days_and_next_month_only_with_membership(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00'));
        $client = $this->cancelledWithFixedClient('2027-01-20');

        $credit = $client->makeupCredits()->sole();
        $this->assertFalse($credit->expires_end_of_month);
        $this->assertSame('2027-02-19', $credit->valid_until->toDateString());

        $freeSpots = app(FreeSpots::class);
        $at = fn (string $d) => CarbonImmutable::parse("$d 18:00");

        // od ogłoszenia — także przed odwołanymi zajęciami
        $this->assertNotNull($freeSpots->makeupCreditFor($client, $at('2027-01-15')));
        // luty — tylko z karnetem na luty
        $this->assertNull($freeSpots->makeupCreditFor($client, $at('2027-02-10')));
        $this->membership($client, '2027-02-01');
        $this->assertNotNull($freeSpots->makeupCreditFor($client->fresh(), $at('2027-02-10')));
        // po 30 dniach — nie
        $this->assertNull($freeSpots->makeupCreditFor($client->fresh(), $at('2027-02-22')));

        $this->assertSame('19 lutego', $freeSpots->makeupUntil($client));

        // w lutym (z karnetem) nadal dostępne, po 19.02 wygasa
        $this->travelTo(CarbonImmutable::parse('2027-02-05 10:00'));
        $this->assertSame(1, $client->makeupCredits()->available()->count());
        $this->travelTo(CarbonImmutable::parse('2027-02-20 10:00'));
        $this->assertSame(0, $client->makeupCredits()->available()->count());
    }

    public function test_client_books_next_month_class_with_studio_cancellation_credit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-25 10:00'));
        $client = $this->cancelledWithFixedClient('2027-01-27');
        $feb = $this->occurrence('2027-02-03', '18:00');

        $this->actingAs($client->user)->post(route('client.free-spots.store', $feb))->assertSessionHas('error');

        $this->membership($client, '2027-02-01');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $feb))->assertSessionHas('success');
        $this->assertTrue($client->makeupCredits()->sole()->used);
    }

    public function test_december_cancellation_already_gives_30_days(): void
    {
        // wyjątek 22.12.2026: 30 dni za odwołanie przez studio już od grudnia
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
        $client = $this->cancelledWithFixedClient('2026-12-16');

        $credit = $client->makeupCredits()->sole();
        $this->assertFalse($credit->expires_end_of_month);
        $this->assertSame('2027-01-15', $credit->valid_until->toDateString());
    }

    public function test_november_cancellation_keeps_the_monthly_rule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-07 10:00'));
        $client = $this->cancelledWithFixedClient('2026-11-16');

        $credit = $client->makeupCredits()->sole();
        $this->assertTrue($credit->expires_end_of_month);
        $this->assertNull($credit->valid_until);
    }

    public function test_shortened_variant_gives_no_makeups_for_weeks_paid_less_in_2027(): void
    {
        $this->seed(ClassTypeSeeder::class);
        $this->seed(MembershipTypeSeeder::class);
        // marzec 2027: 5 poniedziałków (1, 8, 15, 22, 29)
        CarbonImmutable::setTestNow('2027-03-01 08:00');

        try {
            $month = CarbonImmutable::parse('2027-03-01');
            $groups = collect(range(0, 2))->map(
                fn (int $i) => ClassGroup::factory()->forMonth($month)->create(['weekday' => 1, 'start_time' => "1{$i}:00"]),
            );
            app(GenerateMonthlySchedule::class)->handle($month);
            EnrollmentWindow::factory()->forMonth($month)->open()->create();

            $client = $this->client();

            // całe tygodnie 8 i 15 marca + jedna grupa 22 marca
            $absent = ClassSchedule::query()->whereIn('date', ['2027-03-08', '2027-03-15'])->pluck('id')
                ->push(ClassSchedule::query()->where('date', '2027-03-22')->where('class_group_id', $groups[0]->id)->value('id'))
                ->all();

            $this->actingAs($client->user)->post(route('client.enrollment.store'), [
                'month' => '2027-03',
                'class_group_ids' => $groups->pluck('id')->all(),
                'absences' => $absent,
            ])->assertRedirect();

            $membership = $client->memberships()->sole();
            $this->assertNotNull($membership->first_entry_date, 'krótszy wariant');
            $this->assertSame(7, $membership->reservations()->where('status', 'zwolnione')->count());
            // tylko pojedyncza nieobecność 22.03 daje odrobienie (ważne w marcu)
            $credit = $client->makeupCredits()->sole();
            $this->assertTrue($credit->expires_end_of_month);
            $this->assertSame('2027-03-22', $credit->sourceReservation->classSchedule->date->toDateString());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
