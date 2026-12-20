<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Court;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $role = 'user'): User
    {
        return User::create([
            'name' => 'Test '.$email,
            'email' => $email,
            'password' => 'secret123',
            'role' => $role,
        ]);
    }

    private function makeCourt(): Court
    {
        $court = Court::create([
            'name' => 'San 1',
            'status' => 'active',
        ]);

        $rows = [];
        for ($hour = 6; $hour < 22; $hour++) {
            foreach ([0, 30] as $minute) {
                $startTime = sprintf('%02d:%02d:00', $hour, $minute);
                $endTime = $minute === 0
                    ? sprintf('%02d:30:00', $hour)
                    : sprintf('%02d:00:00', $hour + 1);

                foreach (['weekday', 'weekend'] as $dayType) {
                    $rows[] = [
                        'day_type' => $dayType,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'price_per_hour' => 100000,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
        }

        DB::table('pricing_rules')->insertOrIgnore($rows);

        return $court;
    }

    private function seedBooking(User $user, Court $court, string $date, int $startHour, int $hours, string $status = 'pending'): Booking
    {
        $svc = app(BookingService::class);
        $customerId = $svc->profileId($user);
        $slotPrice = 50000; // 30 phút = 50k => 1 giờ = 100k
        $totalAmount = $hours * 2 * $slotPrice;

        $bookingId = DB::table('bookings')->insertGetId([
            'code' => $svc->newCode(),
            'customer_id' => $customerId,
            'created_by' => $user->id,
            'source' => 'online',
            'status' => $status,
            'total_amount' => $totalAmount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        for ($i = 0; $i < $hours * 2; $i++) {
            $slotStart = \Carbon\Carbon::parse($date)
                ->setTime($startHour, 0)
                ->addMinutes(30 * $i)
                ->format('Y-m-d H:i:s');

            DB::table('booking_slots')->insert([
                'booking_id' => $bookingId,
                'court_id' => $court->id,
                'slot_start' => $slotStart,
                'price' => $slotPrice,
                'active_flag' => $status === 'cancelled' ? null : 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return Booking::findOrFail($bookingId);
    }

    public function test_user_can_book_and_price_is_calculated(): void
    {
        $user = $this->makeUser('a@test.com');
        $court = $this->makeCourt();
        $date = now()->addDay()->toDateString();

        $this->actingAs($user)
            ->post("/courts/{$court->id}/book", [
                'booking_date' => $date,
                'start_hour' => 8,
                'hours' => 2,
            ])
            ->assertRedirect('/my-bookings');

        $customerId = app(BookingService::class)->profileId($user);

        $this->assertDatabaseHas('bookings', [
            'customer_id' => $customerId,
            'total_amount' => 200000,
            'status' => 'pending',
        ]);
    }

    public function test_overlapping_booking_is_rejected_but_adjacent_is_allowed(): void
    {
        $a = $this->makeUser('a@test.com');
        $b = $this->makeUser('b@test.com');
        $court = $this->makeCourt();
        $date = now()->addDay()->toDateString();

        $this->actingAs($a)->post("/courts/{$court->id}/book", [
            'booking_date' => $date,
            'start_hour' => 8,
            'hours' => 2,
        ])->assertRedirect('/my-bookings');

        $this->actingAs($b)->post("/courts/{$court->id}/book", [
            'booking_date' => $date,
            'start_hour' => 9,
            'hours' => 1,
        ])->assertSessionHasErrors('start_hour');

        $this->assertDatabaseCount('bookings', 1);

        $this->actingAs($b)->post("/courts/{$court->id}/book", [
            'booking_date' => $date,
            'start_hour' => 10,
            'hours' => 1,
        ])->assertRedirect('/my-bookings');

        $this->assertDatabaseCount('bookings', 2);
    }

    public function test_booking_cannot_end_after_22h(): void
    {
        $user = $this->makeUser('a@test.com');
        $court = $this->makeCourt();

        $this->actingAs($user)
            ->post("/courts/{$court->id}/book", [
                'booking_date' => now()->addDay()->toDateString(),
                'start_hour' => 21,
                'hours' => 2,
            ])->assertSessionHasErrors('hours');
    }

    public function test_user_can_cancel_own_booking_but_not_others(): void
    {
        $a = $this->makeUser('a@test.com');
        $b = $this->makeUser('b@test.com');
        $court = $this->makeCourt();

        $booking = $this->seedBooking($a, $court, now()->addDay()->toDateString(), 8, 1, 'pending');

        $this->actingAs($b)->post("/my-bookings/{$booking->id}/cancel")->assertForbidden();

        $this->actingAs($a)->post("/my-bookings/{$booking->id}/cancel")->assertRedirect('/my-bookings');
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
    }

    public function test_admin_can_confirm_booking(): void
    {
        $admin = $this->makeUser('admin@test.com', 'admin');
        $user = $this->makeUser('a@test.com');
        $court = $this->makeCourt();

        $booking = $this->seedBooking($user, $court, now()->addDay()->toDateString(), 8, 1, 'pending');

        $this->actingAs($admin)->post("/admin/bookings/{$booking->id}/confirm")
            ->assertRedirect('/admin/bookings');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmed']);
    }
}