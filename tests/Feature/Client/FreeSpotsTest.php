<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\MakeupCredit;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Odrabianie i zapisy z karnetu otwartego na wolne miejsca (ustalenia z 17.11.2026).
 * „Dziś” = wtorek 10.11.2026, 10:00.
 */
class FreeSpotsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $month;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00'));
        $this->month = CarbonImmutable::parse('2026-11-01');
    }

    private function client(): Client
    {
        $client = Client::factory()->create();
        $client->user->assignRole('client');

        return $client;
    }

    private function occurrence(string $date, string $time = '19:00', int $capacity = 20): ClassSchedule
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

    private function openMembership(Client $client, int $entries = 4): Membership
    {
        return Membership::factory()->paid()->create([
            'client_id' => $client->id,
            'membership_type_id' => MembershipType::factory()->open($entries)->create()->id,
            'start_date' => $this->month->toDateString(),
            'end_date' => null,
        ]);
    }

    private function fixedReservation(Client $client, Membership $membership, ClassSchedule $occurrence): Reservation
    {
        return Reservation::factory()->create([
            'client_id' => $client->id,
            'membership_id' => $membership->id,
            'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed,
        ]);
    }

    private function fill(ClassSchedule $occurrence, int $count, ReservationStatus $status = ReservationStatus::Confirmed): void
    {
        foreach (range(1, $count) as $i) {
            Reservation::factory()->create(['class_schedule_id' => $occurrence->id, 'status' => $status]);
        }
    }

    private function page(User $user): AssertableInertia
    {
        $assert = null;
        $this->actingAs($user)->get(route('client.free-spots.index'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$assert) {
                $assert = $page->component('Client/FreeSpots');
            });

        return $assert;
    }

    public function test_releasing_next_month_class_gives_credit_only_for_that_month(): void
    {
        // 1.12: zwolnienie 9.12 zrobione 26.11 dawało odrobienie ważne w listopadzie (odrobione 30.11) — regulamin pkt 15
        $client = $this->client();
        $membership = $this->closedMembership($client);
        $dec = $this->fixedReservation($client, $membership, $this->occurrence('2026-12-09'));
        $novFree = $this->occurrence('2026-11-12', '18:00');

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $dec))->assertSessionHas('success');

        $credit = $client->makeupCredits()->first();
        $this->assertSame('2026-12-01', $credit->created_at->toDateString());
        $this->assertSame(0, $client->makeupCredits()->available()->count(), 'w listopadzie nie wolno odrabiać za grudzień');
        $this->assertFalse($this->page($client->user)->toArray()['props']['days'] !== [], 'w listopadzie lista wolnych miejsc pusta');

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00'));
        $this->assertSame(1, $client->makeupCredits()->available()->count(), 'w grudniu odrobienie działa');
    }

    public function test_credit_for_next_month_class_reads_as_to_make_up_next_month_not_expired(): void
    {
        // zgłoszenie z Pomocy 26.11: nieobecność 1.12 zaznaczona przy zapisie pokazywała „odrobienie wygasło”
        $client = $this->client();
        $membership = $this->closedMembership($client);
        $note = function (string $classDate, string $creditDate) use ($client, $membership): ?string {
            $r = Reservation::factory()->create([
                'client_id' => $client->id, 'membership_id' => $membership->id,
                'class_schedule_id' => $this->occurrence($classDate)->id, 'status' => ReservationStatus::Released,
            ]);
            $credit = new MakeupCredit(['client_id' => $client->id, 'source_reservation_id' => $r->id, 'expires_end_of_month' => true, 'used' => false]);
            $credit->created_at = CarbonImmutable::parse($creditDate);
            $credit->save();

            return $r->fresh()->releaseNote();
        };

        $this->assertSame('do odrobienia w grudniu', $note('2026-12-01', '2026-12-01'));
        $this->assertSame('do odrobienia w listopadzie', $note('2026-11-20', '2026-11-10'));
        $this->assertSame('odrobienie wygasło', $note('2026-10-20', '2026-10-15'));
    }

    public function test_released_class_gives_credit_and_client_can_book_any_free_class(): void
    {
        $client = $this->client();
        $membership = $this->closedMembership($client);
        $own = $this->fixedReservation($client, $membership, $this->occurrence('2026-11-11'));
        $other = $this->occurrence('2026-11-12', '18:00'); // inne zajęcia, inny rodzaj

        // zwalnia swoje zajęcia ponad godzinę przed → odrobienie
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $own))->assertSessionHas('success');
        $this->assertSame(1, $client->makeupCredits()->available()->count());
        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('membership.reservations.0.release_note', 'do odrobienia w listopadzie'));

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits', 1)
                ->where('days.0.items.0.id', $own->class_schedule_id) // własne zwolnione też można odrobić
                ->where('days.1.items.0.id', $other->id)
                ->where('days.1.items.0.kind', 'odrobienie'));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $other))
            ->assertRedirect(route('client.free-spots.index'))
            ->assertSessionHas('success');

        $booked = Reservation::where('client_id', $client->id)->where('class_schedule_id', $other->id)->sole();
        $this->assertSame(ReservationStatus::Confirmed, $booked->status);
        $this->assertSame(ReservationKind::Makeup, $booked->kind);
        $this->assertSame($membership->id, $booked->membership_id);
        $this->assertTrue(MakeupCredit::find($booked->makeup_credit_id)->used);
        $this->assertSame(0, $client->makeupCredits()->available()->count());

        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.0.release_note', 'odrobione: czw 12.11, 18:00 '.$other->classGroup->classType->name));

        // klientka i studio widzą, za co odrabia
        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.1.makeup_for', 'śr 11.11, 19:00 '.$own->classSchedule->classGroup->classType->name));

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin)->get(route('admin.schedule.index', ['month' => '2026-11']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('occurrences.1.reservations.0.kind_label', 'odrabia za: śr 11.11, 19:00 '.$own->classSchedule->classGroup->classType->name));
    }

    public function test_full_cancelled_started_and_next_month_classes_are_not_offered_for_makeup(): void
    {
        $client = $this->client();
        $membership = $this->closedMembership($client);
        MakeupCredit::factory()->for($client)->create([
            'source_reservation_id' => Reservation::factory()->released()->create([
                'client_id' => $client->id,
                'membership_id' => $membership->id,
                'class_schedule_id' => $this->occurrence('2026-11-03')->id, // minione
            ])->id,
        ]);

        $full = $this->occurrence('2026-11-12', '18:00', capacity: 3);
        $this->fill($full, 2);
        $this->fill($full, 1, ReservationStatus::PendingPayment); // czekający na płatność też zajmują miejsce

        $cancelled = $this->occurrence('2026-11-13');
        $cancelled->update(['status' => ClassOccurrenceStatus::Cancelled]);

        $this->occurrence('2026-11-10', '09:00');   // już się odbyły
        $this->occurrence('2026-12-02');            // kolejny miesiąc — odrobienie tylko w bieżącym
        $mine = $this->occurrence('2026-11-17');
        $this->fixedReservation($client, $membership, $mine); // już zapisana

        $ok = $this->occurrence('2026-11-10', '10:30', capacity: 3); // dziś, jeszcze przed startem
        $this->fill($ok, 2);

        // pełne zajęcia są na liście (do zapisu na listę oczekujących), reszta nie
        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('days', 2)
                ->where('days.0.items.0.id', $ok->id)
                ->where('days.0.items.0.free', 1)
                ->where('days.1.items.0.id', $full->id)
                ->where('days.1.items.0.free', 0)
                ->has('days.1.items', 1));
        $this->actingAs($client->user)->post(route('client.free-spots.store', $cancelled))
            ->assertSessionHas('error', 'Te zajęcia zostały odwołane.');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $mine))
            ->assertSessionHas('error', 'Jesteś już zapisana na te zajęcia.');
    }

    public function test_november_and_december_open_passes_each_cover_their_own_dates(): void
    {
        $client = $this->client();
        $nov = $this->openMembership($client);
        $nov->update(['end_date' => '2026-11-30']);
        $dec = Membership::factory()->paid()->create([
            'client_id' => $client->id,
            'membership_type_id' => $nov->membership_type_id,
            'start_date' => '2026-12-01',
            'end_date' => null,
        ]);
        $novClass = $this->occurrence('2026-11-20');
        $decClass = $this->occurrence('2026-12-03');

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('opens', 2)
                ->where('opens.1.starts_later', true)
                ->has('days', 2));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $novClass))->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $decClass))->assertSessionHas('success');

        $this->assertSame($nov->id, Reservation::where('class_schedule_id', $novClass->id)->value('membership_id'));
        $this->assertSame($dec->id, Reservation::where('class_schedule_id', $decClass->id)->value('membership_id'));
    }

    public function test_without_credits_or_open_membership_nothing_can_be_booked(): void
    {
        $client = $this->client();
        $occurrence = $this->occurrence('2026-11-12');

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('makeupCredits', 0)
                ->has('opens', 0)
                ->has('days', 0));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $occurrence))
            ->assertSessionHas('error');
        $this->assertSame(0, Reservation::where('client_id', $client->id)->count());
    }

    public function test_makeup_class_released_early_returns_the_makeup_and_late_forfeits_it(): void
    {
        $client = $this->client();
        $membership = $this->closedMembership($client);
        $own = $this->fixedReservation($client, $membership, $this->occurrence('2026-11-11'));
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $own));

        // odrabia w czwartek, zwalnia z wyprzedzeniem → odrobienie wraca
        $thursday = $this->occurrence('2026-11-12');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $thursday));
        $makeup = Reservation::where('class_schedule_id', $thursday->id)->sole();

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $makeup))
            ->assertSessionHas('success', 'Miejsce zwolnione, odrobienie wróciło — możesz wybrać inny termin w „Wolnych miejscach”.');
        $this->assertSame(1, $client->makeupCredits()->available()->count());
        $this->assertNull($makeup->fresh()->makeup_credit_id);

        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.0.release_note', 'do odrobienia w listopadzie')
                ->where('membership.reservations.1.release_note', 'odrobienie wróciło — możesz wybrać inny termin'));

        // ponownie odrabia — dziś za 30 minut — i zwalnia za późno → przepada
        $late = $this->occurrence('2026-11-10', '10:30');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $late));
        $lateRes = Reservation::where('class_schedule_id', $late->id)->sole();

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $lateRes))
            ->assertSessionHasErrors(['reservation' => 'Do zajęć odrabianych została mniej niż godzina — po zwolnieniu miejsca odrobienie przepada.']);
        $this->assertSame(ReservationStatus::Confirmed, $lateRes->fresh()->status);

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $lateRes), ['acknowledge_late' => true])
            ->assertSessionHas('success', 'Miejsce zwolnione. Odrobienie przepadło — do startu zostało mniej niż godzina.');

        $this->assertSame(0, $client->makeupCredits()->available()->count());
        $this->actingAs($client->user)->get(route('client.classes.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('membership.reservations.0.release_note', 'odrobienie za śr 11.11 przepadło (zwolnione później niż godzinę przed)')
                ->where('membership.reservations.1.release_note', 'odrobienie przepadło (zwolniłaś odrabianie: wt 10.11, 10:30 '.$late->classGroup->classType->name.')'));
    }

    public function test_open_membership_books_until_entries_run_out_even_before_payment(): void
    {
        $client = $this->client();
        $this->openMembership($client, entries: 2); // bez żadnej płatności

        $a = $this->occurrence('2026-11-11');
        $b = $this->occurrence('2026-11-12');
        $c = $this->occurrence('2026-11-13');

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('opens.0.remaining', 2)
                ->where('days.0.items.0.kind', 'otwarty'));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $a))->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $b))->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $c))
            ->assertSessionHas('error', 'Nie masz już zajęć do odrobienia ani wejść do wykorzystania na ten termin.');

        $this->assertSame(2, Reservation::where('client_id', $client->id)->where('kind', ReservationKind::OpenEntry)->count());
    }

    public function test_open_membership_pool_can_be_reduced_for_entries_used_before_the_system(): void
    {
        $client = $this->client();
        // 4 wejścia, z czego 2 wykorzystane poza systemem → pula 2, ważny do konkretnej daty
        $m = $this->openMembership($client, entries: 4);
        $m->update(['entries_remaining' => 2, 'end_date' => '2026-11-21']);

        $a = $this->occurrence('2026-11-11');
        $b = $this->occurrence('2026-11-12');
        $c = $this->occurrence('2026-11-13');

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('opens.0.remaining', 2));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $a))->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $b))->assertSessionHas('success');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $c))->assertSessionHas('error');
    }

    public function test_open_membership_is_valid_five_weeks_from_first_entry(): void
    {
        $client = $this->client();
        $this->openMembership($client, entries: 8);

        $first = $this->occurrence('2026-11-12');
        $inside = $this->occurrence('2026-12-16');  // 12.11 + 5 tyg. - 1 dzień = 16.12
        $outside = $this->occurrence('2026-12-17');

        $this->actingAs($client->user)->post(route('client.free-spots.store', $first))->assertSessionHas('success');

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('opens.0.valid_to', '16 grudnia')
                ->where('days.0.items.0.id', $inside->id)
                ->has('days', 1));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $outside))->assertSessionHas('error');
        $this->actingAs($client->user)->post(route('client.free-spots.store', $inside))->assertSessionHas('success');
    }

    public function test_open_entry_returns_when_released_early_and_is_lost_when_late(): void
    {
        $client = $this->client();
        $this->openMembership($client, entries: 2);

        $early = $this->occurrence('2026-11-12');
        $late = $this->occurrence('2026-11-10', '10:30'); // za 30 minut

        $this->actingAs($client->user)->post(route('client.free-spots.store', $early));
        $this->actingAs($client->user)->post(route('client.free-spots.store', $late));

        $earlyRes = Reservation::where('class_schedule_id', $early->id)->sole();
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $earlyRes))
            ->assertSessionHas('success', 'Miejsce zwolnione, wejście wróciło na Twój karnet.');

        $lateRes = Reservation::where('class_schedule_id', $late->id)->sole();
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $lateRes))
            ->assertSessionHasErrors('reservation');
        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $lateRes), ['acknowledge_late' => true])
            ->assertSessionHas('success', 'Miejsce zwolnione. Wejście przepadło — do startu zostało mniej niż godzina.');

        $this->assertTrue($lateRes->fresh()->late_release);
        $this->assertSame(0, $client->makeupCredits()->count()); // karnet otwarty nie daje odrobień

        $this->actingAs($client->user)->get(route('client.free-spots.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('opens.0.remaining', 1));
    }

    public function test_client_can_take_back_a_spot_she_released_earlier(): void
    {
        $client = $this->client();
        $membership = $this->closedMembership($client);
        $occurrence = $this->occurrence('2026-11-11');
        $own = $this->fixedReservation($client, $membership, $occurrence);

        $this->actingAs($client->user)->patch(route('client.reservations.cancel', $own));
        $this->actingAs($client->user)->post(route('client.free-spots.store', $occurrence))->assertSessionHas('success');

        $row = Reservation::where('client_id', $client->id)->where('class_schedule_id', $occurrence->id)->sole();
        $this->assertSame(ReservationStatus::Confirmed, $row->status);
        $this->assertSame(ReservationKind::Makeup, $row->kind);
    }

    public function test_dashboard_links_to_free_spots_and_admin_schedule_marks_the_kind(): void
    {
        $client = $this->client();
        $this->openMembership($client, entries: 4);
        $occurrence = $this->occurrence('2026-11-12');

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('openRemaining', 4));

        $this->actingAs($client->user)->post(route('client.free-spots.store', $occurrence));

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('admin.schedule.index', ['month' => '2026-11']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('occurrences.0.reservations.0.kind_label', 'karnet otwarty'));
    }

    public function test_guest_and_admin_cannot_use_free_spots(): void
    {
        $this->get(route('client.free-spots.index'))->assertRedirect(route('login'));

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $this->actingAs($admin)->get(route('client.free-spots.index'))->assertForbidden();
    }
}
