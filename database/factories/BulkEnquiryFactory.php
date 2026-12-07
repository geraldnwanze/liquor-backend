<?php

namespace Database\Factories;

use App\Enums\EventType;
use App\Models\BulkEnquiry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BulkEnquiry>
 */
class BulkEnquiryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone' => '+23480'.fake()->numerify('########'),
            'email' => fake()->safeEmail(),
            'event_type' => EventType::Wedding,
            'state' => 'Anambra',
            'guests' => 200,
            'details' => 'Champagne and malt drinks for the reception.',
        ];
    }
}
