<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use App\Models\Trend;
use App\Models\User;
use App\Models\Event;

class TrendFactory extends Factory
{
    protected $model = Trend::class;

    public function definition()
    {
        // Pick a random event or null if no events exist
        $event = Event::inRandomOrder()->first();

        return [
            'user_id' => User::factory(),
            'event_id' => $event ? $event->id : null,
            'caption' => $this->faker->sentence(6)."\n\n".$this->faker->paragraph(3),
            'image' => null, // optionally add fake images
        ];
    }
}
