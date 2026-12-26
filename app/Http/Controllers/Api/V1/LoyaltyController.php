<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Controller;
use App\Http\Resources\LoyaltyHistoryResource;
use App\Http\Resources\LoyaltyRewardResource;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoyaltyController extends Controller
{
    public function __construct(
        private readonly LoyaltyService $loyaltyService,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->success($this->loyaltyService->summary($request->user()));
    }

    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return $this->paginated(
            $this->loyaltyService->history($request->user(), $request->integer('per_page', 20)),
            LoyaltyHistoryResource::class,
        );
    }

    public function rewards(Request $request): JsonResponse
    {
        return $this->success(
            LoyaltyRewardResource::collection($this->loyaltyService->rewardsFor($request->user()))->resolve(),
        );
    }
}
