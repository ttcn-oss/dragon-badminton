<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lưu mọi giao dịch SePay gửi qua webhook: chống xử lý trùng + đối soát
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sepay_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sepay_id')->unique();   // id giao dịch phía SePay
            $table->foreignId('booking_id')->nullable()->constrained('bookings')->nullOnDelete();
            $table->string('gateway', 50)->nullable();
            $table->string('account_number', 50)->nullable();
            $table->string('transfer_type', 10);                 // in / out
            $table->unsignedBigInteger('transfer_amount');
            $table->string('code', 50)->nullable();
            $table->text('content')->nullable();
            $table->string('reference_code', 100)->nullable();
            $table->dateTime('transaction_date')->nullable();
            $table->string('result', 30);                        // paid / no_booking / underpaid / late / ignored ...
            $table->json('payload');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sepay_transactions');
    }
};
