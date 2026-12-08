<?php

namespace Database\Factories;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    public function definition(): array
    {
        $phone = '55119'.fake()->unique()->numerify('########');

        return [
            'name' => null,
            'push_name' => fake()->name(),
            'phone' => $phone,
            'jid' => $phone.'@s.whatsapp.net',
        ];
    }
}
