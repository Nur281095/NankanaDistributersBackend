<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Controller;
use App\Services\FirebasePhoneTokenVerifier;
use App\Services\PhoneVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PhoneVerificationController extends Controller
{
    public function show(Request $request, PhoneVerificationService $service): JsonResponse
    {
        $user = $request->user();

        return $this->success([
            'verified' => $user->phone_verified_at !== null,
            'verified_at' => $user->phone_verified_at?->toIso8601String(),
            'failure_reason' => $service->lastFailureReason($user),
        ]);
    }

    public function store(Request $request, PhoneVerificationService $service): JsonResponse
    {
        $result = $service->create($request->user());

        return $this->success(
            [
                'wa_url' => $result['wa_url'],
                'expires_at' => $result['expires_at']->toIso8601String(),
            ],
            'Send the WhatsApp message to verify your number.',
            Response::HTTP_CREATED,
        );
    }

    public function firebase(
        Request $request,
        FirebasePhoneTokenVerifier $verifier,
        PhoneVerificationService $service,
    ): JsonResponse {
        $data = $request->validate(['id_token' => ['required', 'string', 'max:8192']]);
        $user = $request->user();

        $service->verifyWithFirebase($user, $verifier->verify($data['id_token']));

        return $this->success(
            [
                'verified' => true,
                'verified_at' => $user->phone_verified_at->toIso8601String(),
            ],
            'Phone number verified.',
        );
    }
}
