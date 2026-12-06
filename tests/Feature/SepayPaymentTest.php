<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SepayPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $courtId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sepay.api_key' => 'test-key', 'services.sepay.account' => '0123456789', 'services.sepay.bank' => 'MBBank']);
        $this->travelTo(now()->next('Monday')->setTime(8, 0));

        $this->user = User::create(['name' => 'Khach', 'email' => 'k@test.com', 'password' => 'secret123', 'role' => 'customer']);
        $this->courtId = DB::table('courts')->insertGetId(['name' => 'San 1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pricing_rules')->insert([
            ['day_type' => 'weekday', 'start_time' => '06:00:00', 'end_time' => '17:00:00', 'price_per_hour' => 60000, 'created_at' => now(), 'updated_at' => now()],
            ['day_type' => 'weekday', 'start_time' => '17:00:00', 'end_time' => '22:00:00', 'price_per_hour' => 100000, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function book(array $slots = ['16:30-17:00', '17:00-17:30'])
    {
        return $this->actingAs($this->user)->postJson('/api/bookings', [
            'date' => now()->toDateString(),
            'slots' => array_map(fn ($s) => ['court_id' => $this->courtId, 'slot' => $s], $slots),
        ]);
    }

    private function webhook(array $override = [], string $key = 'test-key')
    {
        return $this->withHeader('Authorization', 'Apikey '.$key)->postJson('/api/sepay/webhook', $override + [
            'id' => 1001, 'gateway' => 'MBBank', 'transactionDate' => now()->format('Y-m-d H:i:s'),
            'accountNumber' => '0123456789', 'code' => null, 'content' => 'chuyen tien', 'transferType' => 'in',
            'transferAmount' => 0, 'referenceCode' => 'FT123',
        ]);
    }

    public function test_booking_is_priced_on_server_and_returns_sepay_qr(): void
    {
        $res = $this->book()->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('total_amount', 80000); // 30.000 + 50.000

        $code = $res->json('code');
        $this->assertMatchesRegularExpression('/^DB\d{6}[A-Z0-9]{5}$/', $code);
        $this->assertStringContainsString('qr.sepay.vn/img?acc=0123456789&bank=MBBank&amount=80000&des='.$code, $res->json('payment.qr_url'));
    }

    public function test_test_account_gets_dev_price(): void
    {
        config(['services.sepay.test_emails' => ['K@test.com'], 'services.sepay.test_slot_price' => 2000]);

        $this->book()->assertCreated()->assertJsonPath('total_amount', 4000);
        $this->actingAs($this->user)->getJson('/api/bookings/availability?date='.now()->toDateString())
            ->assertJsonPath('prices.18:00', 2000);

        // tài khoản khác vẫn giá thật
        config(['services.sepay.test_emails' => []]);
        $this->book(['19:00-19:30'])->assertJsonPath('total_amount', 50000);
    }

    public function test_slot_cannot_be_double_booked(): void
    {
        $this->book()->assertCreated();
        $this->book(['17:00-17:30'])->assertStatus(409);
    }

    public function test_webhook_confirms_booking_when_paid(): void
    {
        $code = $this->book()->json('code');
        $dashed = substr($code, 0, 2).'-'.substr($code, 2);

        $this->webhook(['content' => "MBVCB.123 {$dashed} thanh toan san", 'transferAmount' => 80000])
            ->assertOk()->assertJson(['success' => true, 'result' => 'paid']);

        $this->assertDatabaseHas('bookings', ['code' => $code, 'status' => 'confirmed']);
        $this->assertDatabaseHas('payments', ['amount' => 80000, 'method' => 'qr', 'status' => 'paid']);
        $this->actingAs($this->user)->getJson("/api/bookings/{$code}")->assertJsonPath('status', 'confirmed')->assertJsonPath('payment', null);

        // SePay gửi lại cùng giao dịch → không ghi 2 lần
        $this->webhook(['content' => $code, 'transferAmount' => 80000])->assertJson(['message' => 'duplicate']);
        $this->assertSame(1, DB::table('payments')->count());
    }

    public function test_webhook_rejects_wrong_api_key(): void
    {
        $code = $this->book()->json('code');
        $this->webhook(['code' => $code, 'transferAmount' => 80000], 'wrong')->assertStatus(401);
        $this->assertDatabaseHas('bookings', ['code' => $code, 'status' => 'pending']);
    }

    public function test_underpaid_transfer_does_not_confirm(): void
    {
        $code = $this->book()->json('code');
        $this->webhook(['code' => $code, 'transferAmount' => 50000])->assertJson(['result' => 'underpaid']);
        $this->assertDatabaseHas('bookings', ['code' => $code, 'status' => 'pending']);
    }

    public function test_expired_hold_releases_slots_and_late_payment_is_flagged(): void
    {
        $code = $this->book()->json('code');
        $this->travel(6)->minutes();

        $this->book()->assertCreated(); // ô giờ đã được nhả cho người khác
        $this->assertDatabaseHas('bookings', ['code' => $code, 'status' => 'cancelled']);

        $this->webhook(['code' => $code, 'transferAmount' => 80000])->assertJson(['result' => 'late']);
        $this->assertDatabaseHas('payments', ['status' => 'review']);
    }
}
