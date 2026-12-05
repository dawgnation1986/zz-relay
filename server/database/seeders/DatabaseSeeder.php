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
        if (User::query()->where('role', 'admin')->exists()) {
            return;
        }

        $inviteCode = 'ADMIN001';
        while (User::query()->where('invite_code', $inviteCode)->exists()) {
            $inviteCode = 'ADMIN'.strtoupper(bin2hex(random_bytes(3)));
        }

        User::query()->create([
            'username' => 'admin',
            'email' => 'admin@example.com',
            'password' => 'admin123456',
            'role' => 'admin',
            'quota' => 50000000,
            'status' => true,
            'invite_code' => $inviteCode,
        ]);
    }

    private function seedSettings(): void
    {
        $defaults = [
            'site_name' => 'ZZ 中转站',
            'registration_enabled' => '1',
            'default_quota' => '500000',
            'quota_per_usd' => '500000',
            'announcement' => '欢迎使用，注册即送 50 万奇点体验额度。',
            'allow_user_create_token' => '1',
        ];

        foreach ($defaults as $key => $value) {
            if (Setting::query()->whereKey($key)->doesntExist()) {
                Setting::set($key, $value);
            }
        }
    }
}
