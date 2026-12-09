<?php

namespace Database\Factories;

use App\Models\ConvenioEmailTracking;
use App\Models\ConvenioTrackingActivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConvenioTrackingActivity>
 */
class ConvenioTrackingActivityFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'convenio_email_tracking_id' => ConvenioEmailTracking::factory(),
            'user_id' => null,
            'president_sign_batch_id' => null,
            'action' => ConvenioTrackingActivity::ACTION_COMPLETED,
            'source' => ConvenioTrackingActivity::SOURCE_WEB,
            'from_estado' => ConvenioEmailTracking::SIGNING_PENDIENTE_REVISION,
            'to_estado' => ConvenioEmailTracking::SIGNING_COMPLETADO,
            'ip_address' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'metadata' => null,
        ];
    }
}
