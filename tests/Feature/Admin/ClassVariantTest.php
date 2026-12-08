<?php

namespace Tests\Feature\Admin;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Reservations\Enums\ReservationKind;
use App\Domain\Reservations\Enums\ReservationStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Scheduling\Enums\ClassOccurrenceStatus;
use App\Domain\Scheduling\Models\ClassGroup;
use App\Domain\Scheduling\Models\ClassSchedule;
use App\Domain\Scheduling\Models\ClassType;
use App\Domain\Scheduling\Models\ClassVariant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Warianty zajęć (TBC: co danego dnia — małe piłki, obwód…) — Kamila 8.12.2026.
 */
class ClassVariantTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00'));
        $this->admin = tap(User::factory()->create())->assignRole('admin');
    }

    private function occurrence(string $date, bool $variants = true, string $time = '19:00'): ClassSchedule
    {
        $type = ClassType::factory()->create(['name' => $variants ? 'TBC Test '.uniqid() : 'Pilates '.uniqid(), 'has_variants' => $variants]);
        $group = ClassGroup::factory()->forMonth(CarbonImmutable::parse($date)->startOfMonth())
            ->create(['class_type_id' => $type->id, 'start_time' => $time, 'capacity' => 20]);

        return ClassSchedule::factory()->create(['class_group_id' => $group->id, 'date' => $date, 'start_time' => $time]);
    }

    public function test_admin_assigns_variant_to_one_occurrence_and_clears_it(): void
    {
        $occurrence = $this->occurrence('2026-12-10');
        $variant = ClassVariant::query()->where('name', 'Małe piłki')->sole();

        $this->actingAs($this->admin)
            ->patch(route('admin.schedule.occurrences.variant', $occurrence), ['class_variant_id' => $variant->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('Małe piłki', $occurrence->fresh()->variant->name);

        $this->actingAs($this->admin)
            ->patch(route('admin.schedule.occurrences.variant', $occurrence), ['class_variant_id' => null]);
        $this->assertNull($occurrence->fresh()->class_variant_id);
    }

    public function test_admin_assigns_many_at_once_and_banner_counts_missing(): void
    {
        $a = $this->occurrence('2026-12-10');
        $b = $this->occurrence('2026-12-17');
        $cancelled = $this->occurrence('2026-12-24');
        $cancelled->update(['status' => ClassOccurrenceStatus::Cancelled]);
        $this->occurrence('2026-12-11', variants: false);
        $this->occurrence('2026-12-03'); // już się odbyły — nie liczymy
        $obwod = ClassVariant::query()->where('name', 'Obwód')->sole();

        $this->actingAs($this->admin)->get(route('admin.schedule.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('variantsMissing.missing', 2)
                ->where('variantsMissing.total', 2)
                ->where('variantsMissing.month_locative', 'grudniu 2026'));

        $this->actingAs($this->admin)->patch(route('admin.schedule.variants'), ['items' => [
            ['id' => $a->id, 'class_variant_id' => $obwod->id],
            ['id' => $b->id, 'class_variant_id' => null],
        ]])->assertSessionHasNoErrors();

        $this->assertSame($obwod->id, $a->fresh()->class_variant_id);
        $this->actingAs($this->admin)->get(route('admin.schedule.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('variantsMissing.missing', 1));
    }

    public function test_new_variant_is_not_duplicated_and_hidden_one_comes_back(): void
    {
        $existing = ClassVariant::query()->where('name', 'Hantle')->sole();
        $existing->update(['hidden' => true]);

        $this->actingAs($this->admin)->post(route('admin.class-variants.store'), ['name' => ' Hantle '])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.class-variants.store'), ['name' => 'Step']);

        $this->assertSame(1, ClassVariant::query()->where('name', 'Hantle')->count());
        $this->assertFalse($existing->fresh()->hidden);
        $this->assertTrue(ClassVariant::query()->where('name', 'Step')->exists());

        // ukryty znika z listy wyboru w grafiku
        $this->actingAs($this->admin)->patch(route('admin.class-variants.update', $existing), ['hidden' => true]);
        $this->actingAs($this->admin)->get(route('admin.schedule.index', ['month' => '2026-12']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('variants', fn ($v) => ! collect($v)->contains('name', 'Hantle')));
    }

    public function test_client_sees_variant_next_to_class(): void
    {
        $occurrence = $this->occurrence('2026-12-10');
        $occurrence->update(['class_variant_id' => ClassVariant::query()->where('name', 'Duże piłki')->value('id')]);
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');
        $membership = Membership::factory()->create(['client_id' => $client->id, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
        Reservation::factory()->create([
            'client_id' => $client->id, 'membership_id' => $membership->id, 'class_schedule_id' => $occurrence->id,
            'status' => ReservationStatus::Confirmed, 'kind' => ReservationKind::Fixed,
        ]);

        $this->actingAs($client->user)->get(route('client.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('upcoming.0.variant', 'Duże piłki'));
    }

    public function test_client_cannot_manage_variants(): void
    {
        $occurrence = $this->occurrence('2026-12-10');
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        $this->actingAs($client->user)->post(route('admin.class-variants.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($client->user)
            ->patch(route('admin.schedule.occurrences.variant', $occurrence), ['class_variant_id' => ClassVariant::query()->value('id')])
            ->assertForbidden();
        $this->assertNull($occurrence->fresh()->class_variant_id);
    }

    public function test_class_type_form_saves_has_variants(): void
    {
        $type = ClassType::factory()->create(['has_variants' => false]);

        $this->actingAs($this->admin)->put(route('admin.class-types.update', $type), [
            'name' => $type->name, 'color' => '#E91E63', 'icon' => $type->icon, 'default_capacity' => 12, 'has_variants' => true,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($type->fresh()->has_variants);
    }
}
