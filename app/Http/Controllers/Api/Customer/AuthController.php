<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\CustomerAccountResource;
use App\Rules\NigerianPhoneNumber;
use App\Services\CustomerAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function register(Request $request, CustomerAuthService $auth): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new NigerianPhoneNumber],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ]);

        $auth->register($data['phone'], $data['name'] ?? null, $data['email']);

        return response()->json(['message' => 'A verification code has been sent to your email.']);
    }

    public function resendOtp(Request $request, CustomerAuthService $auth): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new NigerianPhoneNumber],
        ]);

        $auth->resendOtp($data['phone']);

        return response()->json(['message' => 'A new verification code has been sent to your email.']);
    }

    public function completeRegistration(Request $request, CustomerAuthService $auth): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new NigerianPhoneNumber],
            'otp' => ['required', 'string'],
            'pin' => ['required', 'string', 'min:4', 'max:8', 'confirmed'],
        ]);

        $result = $auth->completeRegistration(
            $data['phone'],
            $data['otp'],
            $data['pin'],
            (string) $request->string('device_name', 'Unknown device'),
        );

        return response()->json([
            'token' => $result['token'],
            'account' => new CustomerAccountResource($result['account']),
        ]);
    }

    public function login(Request $request, CustomerAuthService $auth): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new NigerianPhoneNumber],
            'pin' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        $account = $auth->attemptLogin($data['phone'], $data['pin']);

        $account->tokens()->where('name', $data['device_name'])->delete();
        $token = $account->createToken($data['device_name'], ['customer']);

        return response()->json([
            'token' => $token->plainTextToken,
            'account' => new CustomerAccountResource($account),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['account' => new CustomerAccountResource($request->user())]);
    }
}
