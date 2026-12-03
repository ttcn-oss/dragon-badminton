<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        // ---- Tài khoản demo (mật khẩu: 12345678) ----
        $roles = [
            'admin' => 'Admin Hệ Thống',
            'owner' => 'Chủ Sân Dragon',
            'staff' => 'Nhân Viên Quầy',
            'customer' => 'Khách Hàng Test',
        ];
        foreach (['dragon.vn', 'dragon.test'] as $domain) {
            foreach ($roles as $role => $name) {
                DB::table('users')->updateOrInsert(
                    ['email' => $role.'@'.$domain],
                    [
                        'name' => $name,
                        'role' => $role,
                        'password' => Hash::make('12345678'),
                        'locale' => 'vi',
                        'is_active' => 1,
                        'email_verified_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                );
            }
        }

        // Hồ sơ khách cho tài khoản khách hàng demo
        foreach (['dragon.vn' => '0900000001', 'dragon.test' => '0900000002'] as $domain => $phone) {
            $uid = DB::table('users')->where('email', 'customer@'.$domain)->value('id');
            DB::table('customer_profiles')->updateOrInsert(
                ['phone' => $phone],
                ['user_id' => $uid, 'full_name' => 'Khách hàng demo', 'no_show_count' => 0,
                 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // ---- Sân (Sân 12 đang bảo trì để test trạng thái) ----
        for ($i = 1; $i <= 12; $i++) {
            DB::table('courts')->updateOrInsert(
                ['name' => "Sân {$i}"],
                [
                    'description' => "Sân cầu lông tiêu chuẩn số {$i}",
                    'status' => $i === 12 ? 'maintenance' : 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }

        // ---- Bảng giá (chỉ tạo khi bảng đang trống) ----
        if (DB::table('pricing_rules')->count() === 0) {
            $rules = [
                ['weekday', '06:00:00', '17:00:00', 60000],
                ['weekday', '17:00:00', '22:00:00', 100000],
                ['weekend', '06:00:00', '22:00:00', 120000],
                ['holiday', '06:00:00', '22:00:00', 150000],
            ];
            foreach ($rules as [$d, $s, $e, $p]) {
                DB::table('pricing_rules')->insert([
                    'day_type' => $d, 'start_time' => $s, 'end_time' => $e,
                    'price_per_hour' => $p, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // ---- Ngày lễ ----
        foreach ([['2027-01-01', 'Tết Dương lịch'], ['2027-04-30', 'Giải phóng miền Nam'], ['2027-09-02', 'Quốc khánh']] as [$d, $n]) {
            DB::table('holidays')->updateOrInsert(['date' => $d], ['name' => $n, 'created_at' => $now, 'updated_at' => $now]);
        }

        // ---- Hàng bán tại sân (nước uống, cầu...) ----
        $products = [
            ['Nước suối Aquafina', 'chai', 10000],
            ['Nước tăng lực Revive', 'chai', 15000],
            ['Nước tăng lực Sting', 'chai', 15000],
            ['Trà xanh 0 độ', 'chai', 12000],
            ['Cầu lông (quả)', 'quả', 20000],
            ['Cuốn quấn cán vợt', 'cuốn', 25000],
        ];
        foreach ($products as [$name, $unit, $price]) {
            DB::table('products')->updateOrInsert(
                ['name' => $name],
                ['unit' => $unit, 'price' => $price, 'stock_min' => 10, 'is_active' => 1,
                 'created_at' => $now, 'updated_at' => $now]
            );
            $pid = DB::table('products')->where('name', $name)->value('id');
            // Nhập kho ban đầu 50 (chỉ làm 1 lần)
            if (! DB::table('stock_movements')->where('product_id', $pid)->exists()) {
                DB::table('stock_movements')->insert([
                    'product_id' => $pid, 'type' => 'in', 'quantity' => 50,
                    'unit_cost' => intdiv($price * 6, 10),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // ---- Đồ cho thuê ----
        foreach ([['Vợt cầu lông', 10, 30000], ['Giày cầu lông', 6, 20000]] as [$name, $qty, $price]) {
            DB::table('rental_items')->updateOrInsert(
                ['name' => $name],
                ['total_qty' => $qty, 'price_per_use' => $price, 'is_active' => 1,
                 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // ---- Cài đặt hệ thống (mục 7) ----
        $settings = [
            'open_time' => '06:00', 'close_time' => '22:00', 'slot_minutes' => '30',
            'hold_minutes' => '5', 'hold_extend_max_minutes' => '30',
            'free_cancel_hours' => '24', 'late_cancel_refund_percent' => '0',
            'noshow_grace_minutes' => '15', 'noshow_warn_count' => '2', 'noshow_window_days' => '90',
            'series_min_weeks' => '4', 'series_max_weeks' => '12',
            'series_discount_percent' => '10', 'series_payment_hours' => '24',
        ];
        foreach ($settings as $k => $v) {
            DB::table('settings')->updateOrInsert(['key' => $k], ['value' => $v, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}