<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Thanh toán QR qua SePay (https://my.sepay.vn)
    'sepay' => [
        'account' => env('SEPAY_ACCOUNT'),        // số tài khoản nhận tiền
        'bank' => env('SEPAY_BANK', 'MBBank'),    // tên ngân hàng theo SePay
        'account_name' => env('SEPAY_ACCOUNT_NAME'),
        'api_key' => env('SEPAY_API_KEY'),        // API Key cấu hình ở WebHooks

        // CHỈ DÙNG KHI DEV: các email này được tính giá cố định mỗi ô 30 phút
        // (để chuyển khoản thật với số tiền nhỏ). Để trống trên production.
        'test_emails' => array_filter(array_map('trim', explode(',', (string) env('SEPAY_TEST_EMAILS', '')))),
        'test_slot_price' => (int) env('SEPAY_TEST_SLOT_PRICE', 2000),
    ],

];
