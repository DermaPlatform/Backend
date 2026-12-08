<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        User::factory()->admin()->create([
            'name' => 'إدارة بيوتي',
            'email' => 'admin@beauty.test',
            'phone' => '0590000001',
        ]);

        $doctor = User::factory()->doctor()->create([
            'name' => 'د. رنا خليل',
            'email' => 'doctor@beauty.test',
            'phone' => '0590000002',
        ]);

        User::factory()->secretary($doctor)->create([
            'name' => 'سكرتيرة العيادة',
            'email' => 'secretary@beauty.test',
            'phone' => '0590000007',
        ]);

        User::factory()->patient()->create([
            'name' => 'مريضة تجريبية',
            'email' => 'patient@beauty.test',
            'phone' => '0590000003',
        ]);

        $this->call(CatalogSeeder::class);
        $this->call(DemoSeeder::class);
    }
}
