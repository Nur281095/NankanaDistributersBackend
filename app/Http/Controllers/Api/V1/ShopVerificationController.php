<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\ShopVerification\StoreShopVerificationRequest;
use App\Models\User;
use App\Services\ShopVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ShopVerificationController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->success($this->summary($request->user()));
    }

    public function store(StoreShopVerificationRequest $request, ShopVerificationService $service): JsonResponse
    {
        $service->submit($request->user(), $request->validated(), $request->file('photo'));

        return $this->success(
            $this->summary($request->user()->refresh()),
            'Shop verification submitted.',
            Response::HTTP_CREATED,
        );
    }

    /**
     * @return array<string, string|null>
     */
    private function summary(User $user): array
    {
        $latest = $user->shopVerifications()->latest('id')->first();

        return [
            'status' => $user->shop_verification_status->value,
            'reason' => $latest?->reason,
            'shop_name' => $latest?->shop_name,
            'submitted_at' => $latest?->created_at?->toIso8601String(),
        ];
    }
}
