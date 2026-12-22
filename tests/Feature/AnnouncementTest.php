<?php

namespace Tests\Feature;

use App\Domain\Clients\Models\Client;
use App\Domain\Club\Models\Announcement;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->admin = tap(User::factory()->create())->assignRole('admin');
    }

    private function clientUser(): User
    {
        $client = Client::factory()->create(['invitation_used_at' => now()]);
        $client->user->assignRole('client');

        return $client->user;
    }

    private function publish(array $data = []): Announcement
    {
        $this->actingAs($this->admin)
            ->post(route('admin.announcements.store'), $data + ['title' => 'Dziś HIIT odwołany', 'body' => 'Choroba', 'background' => 'wazne'])
            ->assertSessionHasNoErrors();

        return Announcement::latest('id')->first();
    }

    private function dashboardAnnouncement(User $user)
    {
        $result = null;
        $this->actingAs($user)->get(route('client.dashboard'))
            ->assertInertia(function (AssertableInertia $page) use (&$result) {
                $result = $page->toArray()['props']['announcement'];
            });

        return $result;
    }

    public function test_published_announcement_is_shown_to_every_client_until_dismissed(): void
    {
        $a = $this->publish();
        $anna = $this->clientUser();
        $ola = $this->clientUser();

        $this->assertSame('Dziś HIIT odwołany', $this->dashboardAnnouncement($anna)['title']);

        $this->actingAs($anna)->post(route('client.announcements.dismiss', $a))->assertRedirect();
        $this->actingAs($anna)->post(route('client.announcements.dismiss', $a)); // drugi klik nic nie psuje

        $this->assertNull($this->dashboardAnnouncement($anna));
        $this->assertSame('wazne', $this->dashboardAnnouncement($ola)['background']);
        $this->assertSame(1, $a->dismissedBy()->count());
    }

    public function test_correction_keeps_dismissal_but_new_announcement_shows_again(): void
    {
        $a = $this->publish();
        $anna = $this->clientUser();
        $this->actingAs($anna)->post(route('client.announcements.dismiss', $a));

        $this->actingAs($this->admin)
            ->patch(route('admin.announcements.update', $a), ['title' => 'Dziś HIIT 17:55 odwołany', 'background' => 'wazne'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Dziś HIIT 17:55 odwołany', $a->fresh()->title);
        $this->assertNull($this->dashboardAnnouncement($anna));

        $b = $this->publish(['title' => 'Wesołych Świąt', 'background' => 'swiateczne']);
        $this->assertNotNull($a->fresh()->ended_at);
        $this->assertSame($b->id, $this->dashboardAnnouncement($anna)['id']);
        $this->assertSame(1, Announcement::query()->whereNull('ended_at')->count());
    }

    public function test_ended_and_expired_announcements_are_hidden(): void
    {
        $user = $this->clientUser();

        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(10, 0));
        $a = $this->publish(['visible_until' => '2026-12-23']);
        $this->assertNotNull($this->dashboardAnnouncement($user));

        $this->travelTo(now()->setDate(2026, 12, 23)->setTime(22, 30)); // 23:30 w Polsce — jeszcze 23.12
        $this->assertNotNull($this->dashboardAnnouncement($user));

        $this->travelTo(now()->setDate(2026, 12, 24)->setTime(9, 0));
        $this->assertNull($this->dashboardAnnouncement($user));
        $this->assertSame('minął termin', $a->fresh()->stateLabel());

        $b = $this->publish();
        $this->actingAs($this->admin)->patch(route('admin.announcements.end', $b))->assertSessionHas('success');
        $this->assertNull($this->dashboardAnnouncement($user));
        $this->assertSame('zakończony', $b->fresh()->stateLabel());
    }

    public function test_validation_and_access(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.announcements.store'), ['title' => '', 'background' => 'tęcza', 'visible_until' => '2020-01-01'])
            ->assertSessionHasErrors(['title', 'background', 'visible_until']);

        $client = $this->clientUser();
        $this->actingAs($client)->get(route('admin.announcements.index'))->assertForbidden();
        $this->actingAs($client)->post(route('admin.announcements.store'), ['title' => 'x', 'background' => 'zwykle'])->assertForbidden();
        $this->assertSame(0, Announcement::count());
    }

    public function test_admin_page_shows_current_and_history(): void
    {
        $this->publish(['title' => 'Pierwszy']);
        $this->publish(['title' => 'Drugi', 'background' => 'dobra']);

        $this->actingAs($this->admin)->get(route('admin.announcements.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Announcements/Index')
                ->where('current.title', 'Drugi')
                ->where('current.dismissed_count', 0)
                ->has('history', 2)
                ->where('history.0.state', 'teraz')
                ->where('history.1.state', 'zakończony')
                ->has('backgrounds', 6));
    }
}
