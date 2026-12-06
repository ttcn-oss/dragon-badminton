<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SePay gọi vào đây mỗi khi tài khoản có biến động số dư.
 * Cấu hình trên my.sepay.vn: Tích hợp WebHooks → URL .../api/sepay/webhook,
 * chứng thực "API Key" (header: Authorization: Apikey <SEPAY_API_KEY>).
 */
class SepayWebhookController extends Controller
{
    public function __invoke(Request $request)
    {
        $apiKey = (string) config('services.sepay.api_key');
        $header = (string) $request->header('Authorization');
        if ($apiKey === '' || ! hash_equals('Apikey '.$apiKey, $header)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $data = $request->validate([
            'id' => 'required|integer',
            'transferType' => 'required|string',
            'transferAmount' => 'required|numeric',
            'gateway' => 'nullable|string',
            'accountNumber' => 'nullable|string',
            'code' => 'nullable|string',
            'content' => 'nullable|string',
            'referenceCode' => 'nullable|string',
            'transactionDate' => 'nullable|string',
        ]);

        // SePay có thể gửi lại cùng một giao dịch: đã xử lý rồi thì bỏ qua
        if (DB::table('sepay_transactions')->where('sepay_id', $data['id'])->exists()) {
            return response()->json(['success' => true, 'message' => 'duplicate']);
        }

        $code = $this->extractCode($data['code'] ?? null, $data['content'] ?? '');
        $amount = (int) $data['transferAmount'];
        $bookingId = null;
        $result = 'ignored';

        try {
            DB::transaction(function () use ($data, $request, $code, $amount, &$bookingId, &$result) {
                if ($data['transferType'] === 'in' && $code) {
                    $booking = DB::table('bookings')->where('code', $code)->lockForUpdate()->first();
                    $result = $booking ? $this->applyPayment($booking, $amount, $data) : 'no_booking';
                    $bookingId = $booking->id ?? null;
                }

                DB::table('sepay_transactions')->insert([
                    'sepay_id' => $data['id'],
                    'booking_id' => $bookingId,
                    'gateway' => $data['gateway'] ?? null,
                    'account_number' => $data['accountNumber'] ?? null,
                    'transfer_type' => $data['transferType'],
                    'transfer_amount' => $amount,
                    'code' => $code,
                    'content' => $data['content'] ?? null,
                    'reference_code' => $data['referenceCode'] ?? null,
                    'transaction_date' => $data['transactionDate'] ?? null,
                    'result' => $result,
                    'payload' => json_encode($request->all(), JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            // Hai request trùng id chạy song song: unique(sepay_id) chặn bản thứ hai
            if (DB::table('sepay_transactions')->where('sepay_id', $data['id'])->exists()) {
                return response()->json(['success' => true, 'message' => 'duplicate']);
            }
            throw $e;
        }

        Log::info('SePay webhook', ['id' => $data['id'], 'code' => $code, 'amount' => $amount, 'result' => $result]);

        return response()->json(['success' => true, 'result' => $result]);
    }

    /** Lấy mã đơn: ưu tiên trường code SePay đã nhận diện, sau đó dò trong nội dung CK. */
    private function extractCode(?string $code, string $content): ?string
    {
        foreach ([$code, $content] as $text) {
            if ($text && preg_match('/DB-?(\d{6}[A-Z0-9]{5})/i', $text, $m)) {
                return 'DB'.strtoupper($m[1]);
            }
        }

        return null;
    }

    private function applyPayment(object $booking, int $amount, array $data): string
    {
        if ($booking->status === 'confirmed') {
            $status = 'extra';          // đơn đã trả rồi mà vẫn chuyển thêm
        } elseif ($amount < $booking->total_amount) {
            $status = 'underpaid';
        } elseif ($booking->status === 'pending') {
            $status = 'paid';
        } else {
            $status = 'late';           // đơn đã hủy (hết giờ giữ chỗ) → cần hoàn tiền
        }

        DB::table('payments')->insert([
            'booking_id' => $booking->id,
            'amount' => $amount,
            'method' => 'qr',
            'status' => $status === 'paid' ? 'paid' : 'review',
            'confirmed_at' => now(),
            'note' => "SePay #{$data['id']} ".($data['referenceCode'] ?? '')." ({$status})",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($status === 'paid') {
            DB::table('bookings')->where('id', $booking->id)->update([
                'status' => 'confirmed',
                'confirmed_at' => now(),
                'hold_expires_at' => null,
                'updated_at' => now(),
            ]);
        }

        return $status;
    }
}
