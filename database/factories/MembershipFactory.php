<?php

namespace Database\Factories;

use App\Domain\Clients\Models\Client;
use App\Domain\Memberships\Models\Membership;
use App\Domain\Memberships\Models\MembershipType;
use App\Domain\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    protected $model = Membership::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'membership_type_id' => MembershipType::factory(),
            'price_locked' => fn (array $attributes) => MembershipType::find($attributes['membership_type_id'])?->price ?? 160.00,
            'first_entry_date' => null,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonthNoOverflow()->subDay()->toDateString(),
            'entries_remaining' => null,
            'continuation_confirmed' => false,
        ];
    }

    /** Karnet z zaksięgowaną wpłatą (odrobienia z niego działają od razu). */
    public function paid(): static
    {
        return $this->afterCreating(function (Membership $membership): void {
            Payment::factory()->settled()->create([
                'membership_id' => $membership->id,
                'client_id' => $membership->client_id,
                'amount' => $membership->price_locked,
            ]);
        });
    }

    public function endingInDays(int $days): static
    {
        return $this->state(fn (): array => [
            'end_date' => now()->addDays($days)->toDateString(),
        ]);
    }
}
