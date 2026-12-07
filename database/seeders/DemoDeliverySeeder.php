<?php

namespace Database\Seeders;

use App\Enums\DeliveryCarrier;
use App\Models\DeliveryZone;
use Illuminate\Database\Seeder;

/**
 * DEMO DATA ONLY. Areas, fees, thresholds and timings are placeholders to exercise the checkout.
 * The business must replace them with real delivery zones in the admin before launch.
 */
class DemoDeliverySeeder extends Seeder
{
    public function run(): void
    {
        // Inside Anambra we deliver ourselves and staff set each fee by hand (no carrier). Everywhere else a courier
        // (Fez or GUO) carries the order, with a fee per state.
        $zones = [
            ['Anambra (demo)', 'Anambra', null, 200_000, null, 1, 2, null],
            ['Awka (demo)', 'Anambra', 'Awka', 100_000, null, 1, 1, null],
            ['Onitsha (demo)', 'Anambra', 'Onitsha', 150_000, null, 1, 1, null],
            ['Lagos (demo)', 'Lagos', null, 150_000, 5_000_000, 1, 2, DeliveryCarrier::Fez],
            ['Abuja (demo)', 'FCT', null, 250_000, 8_000_000, 2, 4, DeliveryCarrier::Fez],
            ['Ibadan (demo)', 'Oyo', 'Ibadan', 200_000, null, 2, 3, DeliveryCarrier::Guo],
        ];

        foreach ($zones as [$name, $state, $city, $fee, $free, $min, $max, $carrier]) {
            DeliveryZone::updateOrCreate(
                ['state' => $state, 'city' => $city],
                ['name' => $name, 'fee_kobo' => $fee, 'carrier' => $carrier, 'free_threshold_kobo' => $free, 'estimated_days_min' => $min, 'estimated_days_max' => $max, 'is_active' => true],
            );
        }
    }
}
