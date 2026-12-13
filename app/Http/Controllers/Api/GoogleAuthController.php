<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GoogleAuthController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'access_token' => ['required', 'string'],
        ]);

        $googleRes = Http::withToken($request->access_token)
            ->get('https://www.googleapis.com/oauth2/v3/userinfo');

        if (!$googleRes->successful()) {
            return response()->json([
                'message' => 'Token Google không hợp lệ hoặc đã hết hạn.',
            ], 401);
        }

        $googleUser = $googleRes->json();
        $email = $googleUser['email'] ?? null;

        if (!$email) {
            return response()->json([
                'message' => 'Không lấy được email từ tài khoản Google.',
            ], 422);
        }

        $user = User::firstOrCreate(
            ['email' => $email],
            [
                'name' => $googleUser['name'] ?? explode('@', $email)[0],
                'password' => Hash::make(Str::random(24)),
                'role' => 'customer',
                'email_verified_at' => now(),
            ]
        );

        $token = $user->createToken('google-auth')->plainTextToken;

        return response()->json([
            'token' => $token,
            'access_token' => $token,
            'user' => $user,
        ]);
    }
}