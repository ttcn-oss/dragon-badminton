<?php

namespace Database\Seeders;

use App\Models\Court;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            ['name' => 'Admin Hệ Thống', 'email' => 'admin@dragon.vn', 'role' => 'admin'],
            ['name' => 'Chủ Sân Dragon', 'email' => 'owner@dragon.vn', 'role' => 'owner'],
            ['name' => 'Nhân Viên Quầy', 'email' => 'staff@dragon.vn', 'role' => 'staff'],
            ['name' => 'Khách Hàng Test', 'email' => 'customer@dragon.vn', 'role' => 'customer'],
        ];

        foreach ($accounts as $acc) {
            User::updateOrCreate(
                ['email' => $acc['email']],
                [
                    'name' => $acc['name'],
                    'password' => Hash::make('12345678'),
                    'role' => $acc['role'],
                    'is_active' => true,
                    'locale' => 'vi',
                ]
            );
        }

        for ($i = 1; $i <= 12; $i++) {
            Court::updateOrCreate(
                ['name' => "Sân {$i}"],
                [
                    'description' => "Sân cầu lông tiêu chuẩn số {$i}",
                    'status' => 'active',
                ]
            );
        }
    }
}