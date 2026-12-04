<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedUsers();
        $this->seedSettings();
    }

    private function seedUsers(): void
    {
        if (! User::query()->where('username', 'admin')->exists()) {
            User::query()->create([
                'username' => 'admin',
                'email' => 'admin@example.com',
                'password' => 'admin123456',
                'role' => 'admin',
                'quota' => 50000000,
                'status' => true,
                'invite_code' => 'ADMIN001',
            ]);
        }
    }

    private function seedSettings(): void
    {
        $defaults = [
            'site_name' => 'ZZ 中转站',
            'registration_enabled' => '1',
            'default_quota' => '500000',
            'quota_per_usd' => '500000',
            'announcement' => '欢迎使用，注册即送 1 美元体验额度。',
            'allow_user_create_token' => '1',
        ];

        foreach ($defaults as $key => $value) {
            if (Setting::query()->whereKey($key)->doesntExist()) {
                Setting::set($key, $value);
            }
        }
    }
}
