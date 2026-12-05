<?php

namespace Database\Factories;

use App\Models\Feature;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function configure(): static
    {
        return $this->afterCreating(function (Tenant $tenant): void {
            $mvp = Feature::query()->where('slug', 'mvp')->first();

            if ($mvp) {
                $tenant->features()->syncWithoutDetaching([$mvp->id]);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company().' Restaurant';

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'contact_number' => fake()->numerify('03#########'),
            'other_contact_number' => fake()->optional()->numerify('03#########'),
            'email' => fake()->unique()->companyEmail(),
            'address_line_1' => fake()->streetAddress(),
            'address_line_2' => fake()->optional()->secondaryAddress(),
            'contact_person_name' => fake()->name(),
            'owner_name' => fake()->name(),
            'owner_cnic' => fake()->optional()->numerify('#####-#######-#'),
            'logo' => null,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ];
    }
}
