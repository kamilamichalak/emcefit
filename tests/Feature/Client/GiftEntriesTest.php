<?php

namespace Tests\Feature\Client;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\FreeSpots;
use App\Domain\Reservations\GiftEntries;
use App\Domain\Reservations\Models\GiftOffer;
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
 * Wejścia prezentowe (spec §28, ustalenia z Kamilą 22.12.2026).
 * „Dziś” = poniedziałek 14.12.2026, 10:00 UTC.
 */
class GiftEntriesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00'));
        $this->admin = tap(User::factory()->create())->assignRole('admin');
        MembershipType::factory()->singleEntry()->create(['name' => 'Wejście jednorazowe', 'price' => 40]);
        MembershipType::factory()->singleEntry()->create(['name' => 'Dodatkowy trening', 'price' => 20]);
    }

    private function client(bool $paidPass = true, bool $pass = true): Client
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        if ($pass) {
            $factory = Membership::factory();
            ($paidPass ? $factory->paid() : $factory)->create([
                'client_id' => $client->id,
                'membership_type_id' => MembershipType::factory()->create()->id,
                'start_date' => '2026-12-01',
                'end_date' => '2026-12-31',
            ]);
        }

        return $client->fresh();
    }

    private function occurrence(string $date, string $time = '19:00', int $capacity = 10): ClassSchedule
    {
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())
            ->create(['start_time' => $time, 'capacity' => $capacity]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    private function setGifts(ClassSchedule $occurrence, int $total)
    {
        return $this->actingAs($this->admin)->patch(route('admin.schedule.occurrences.gifts', $occurrence), ['total' => $total]);
    }

    private function take(Client $client, GiftOffer $offer)
    {
        return $this->actingAs($client->user)->post(route('client.gifts.store', $offer));
    }

    private function giftsOnStart(Client $client): array
    {
        $gifts = [];
        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(function (AssertableInertia $page) use (&$gifts) {
                $gifts = $page->toArray()['props']['gifts'];
            });

        return $gifts;
    }

    public function test_nothing_is_visible_until_studio_sets_gifts(): void
    {
        $client = $this->client();
        $this->occurrence('2026-12-15');

        $this->assertSame([], $this->giftsOnStart($client));
    }

    public function test_client_with_paid_pass_takes_a_free_entry_and_counter_goes_down(): void
    {
        $occ = $this->occurrence('2026-12-15');
        $this->setGifts($occ, 2)->assertSessionHas('success');
        $offer = GiftOffer::sole();

        $anna = $this->client();
        $gifts = $this->giftsOnStart($anna);
        $this->assertCount(1, $gifts);
        $this->assertSame(2, $gifts[0]['available']);

        $this->take($anna, $offer)->assertSessionHas('success');

        $reservation = Reservation::query()->where('client_id', $anna->id)->where('class_schedule_id', $occ->id)->sole();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->status);
        $this->assertSame(ReservationKind::OpenEntry, $reservation->kind);
        $membership = $reservation->membership;
        $this->assertTrue($membership->isGift());
        $this->assertEquals(0, (float) $membership->price_locked);
        $this->assertTrue($membership->isPaid());
        $this->assertEquals(0.0, $membership->amountDue());

        // wzięła — już nie widzi; inna widzi „zostało 1”
        $this->assertSame([], $this->giftsOnStart($anna));
        $this->assertSame(1, $this->giftsOnStart($this->client())[0]['available']);
        // prezent nie daje „wolnego wejścia” do wykorzystania gdzie indziej
        $this->assertTrue(app(FreeSpots::class)->openEntitlements($anna)->isEmpty());
    }

    public function test_only_clients_with_paid_pass_for_that_month(): void
    {
        $offer = tap($this->occurrence('2026-12-15'), fn ($o) => $this->setGifts($o, 3))->giftOffer;

        $noPass = $this->client(pass: false);
        $unpaid = $this->client(paidPass: false);

        $this->assertSame([], $this->giftsOnStart($noPass));
        $this->assertSame([], $this->giftsOnStart($unpaid));
        $this->take($noPass, $offer)->assertSessionHas('error', fn ($m) => str_contains($m, 'opłaconym karnetem'));
        $this->take($unpaid, $offer)->assertSessionHas('error');
        $this->assertSame(0, app(GiftEntries::class)->taken($offer));

        // styczniowe zajęcia — grudniowy karnet nie wystarczy
        $jan = tap($this->occurrence('2027-01-05'), fn ($o) => $this->setGifts($o, 2))->giftOffer;
        $this->take($this->client(), $jan)->assertSessionHas('error');
    }

    public function test_one_gift_per_month_and_early_release_returns_it_to_the_pool(): void
    {
        $a = tap($this->occurrence('2026-12-15'), fn ($o) => $this->setGifts($o, 1))->giftOffer;
        $b = tap($this->occurrence('2026-12-17'), fn ($o) => $this->setGifts($o, 1))->giftOffer;
        $anna = $this->client();
        $ola = $this->client();

        $this->take($anna, $a)->assertSessionHas('success');
        $this->take($anna, $b)->assertSessionHas('error', fn ($m) => str_contains($m, 'tym miesiącu'));
        $this->take($ola, $a)->assertSessionHas('error', fn ($m) => str_contains($m, 'skończyły'));

        // Anna zwalnia ≥ 1 h przed — prezent wraca do puli, ona może wziąć inny
        $reservation = Reservation::query()->where('client_id', $anna->id)->sole();
        $this->actingAs($anna->user)->patch(route('client.reservations.cancel', $reservation))->assertSessionHasNoErrors();
        $this->assertSame(0, app(GiftEntries::class)->taken($a));
        $this->assertTrue(app(FreeSpots::class)->openEntitlements($anna->fresh())->isEmpty());

        $this->take($ola, $a)->assertSessionHas('success');
        $this->take($anna, $b)->assertSessionHas('success');
    }

    public function test_late_release_uses_up_the_gift(): void
    {
        $occ = $this->occurrence('2026-12-14', '10:30'); // za 30 minut
        $this->setGifts($occ, 1);
        $anna = $this->client();
        $this->take($anna, $occ->giftOffer)->assertSessionHas('success');

        $reservation = Reservation::query()->where('client_id', $anna->id)->sole();
        $this->actingAs($anna->user)->patch(route('client.reservations.cancel', $reservation), ['acknowledge_late' => true]);

        $this->assertSame(ReservationStatus::Released, $reservation->fresh()->status);
        $this->assertSame(1, app(GiftEntries::class)->taken($occ->giftOffer));
        $this->assertTrue(app(GiftEntries::class)->usedInMonth($anna, CarbonImmutable::parse('2026-12-01')));
    }

    public function test_admin_cannot_give_more_than_free_seats_or_less_than_taken(): void
    {
        $occ = $this->occurrence('2026-12-15', capacity: 2);
        $this->setGifts($occ, 3)->assertSessionHas('error', fn ($m) => str_contains($m, 'najwyżej 2'));
        $this->assertSame(0, GiftOffer::count());

        $this->setGifts($occ, 2)->assertSessionHas('success');
        $this->take($this->client(), $occ->giftOffer)->assertSessionHas('success');
        $this->setGifts($occ, 0)->assertSessionHas('error', fn ($m) => str_contains($m, 'wzięło już 1'));
        $this->setGifts($occ, 1)->assertSessionHas('success');

        $this->actingAs($this->admin)->get(route('admin.schedule.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('occurrences.0.gift_total', 1)
                ->where('occurrences.0.gift_taken', 1)
                ->where('occurrences.0.reservations.0.kind_label', '🎁 prezent'));

        $free = $this->occurrence('2026-12-16');
        $this->setGifts($free, 2);
        $this->setGifts($free, 0)->assertSessionHas('success', fn ($m) => str_contains($m, 'wyłączone'));
        $this->assertNull($free->fresh()->giftOffer);
    }

    public function test_past_and_cancelled_classes_offer_nothing(): void
    {
        $past = $this->occurrence('2026-12-14', '09:00');
        $this->setGifts($past, 1)->assertSessionHas('error');

        $occ = $this->occurrence('2026-12-15');
        $this->setGifts($occ, 2);
        $this->actingAs($this->admin)->patch(route('admin.schedule.occurrences.cancel', $occ), ['reason' => 'choroba']);

        $this->assertSame([], $this->giftsOnStart($this->client()));
    }

    public function test_client_cannot_take_gift_for_class_she_already_attends(): void
    {
        $occ = $this->occurrence('2026-12-15');
        $this->setGifts($occ, 2);
        $anna = $this->client();
        Reservation::factory()->create([
            'client_id' => $anna->id,
            'membership_id' => $anna->memberships()->first()->id,
            'class_schedule_id' => $occ->id,
            'status' => ReservationStatus::Confirmed,
            'kind' => ReservationKind::Fixed,
        ]);

        $this->assertSame([], $this->giftsOnStart($anna));
        $this->take($anna, $occ->giftOffer)->assertSessionHas('error', fn ($m) => str_contains($m, 'już zapisana'));
    }
}
