<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Api\Controller;
use App\Models\User;
use App\Services\HomeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HomeController extends Controller
{
    public function __construct(
        private readonly HomeService $homeService,
    ) {}

    public function __invoke(): JsonResponse
    {
        return $this->success([
            'sections' => $this->homeService->buildHomeFeed(),
        ]);
    }

    public function updateOrder(Request $request, int $section): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->canEditHomeLayout()) {
            throw new BusinessException('You cannot edit the Home layout.', Response::HTTP_FORBIDDEN);
        }

        $data = $request->validate([
            'revision' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'item_ids' => ['present', 'nullable', 'array', 'list', 'min:2', 'max:500'],
            'item_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);

        $this->homeService->saveSectionOrder($section, $data['revision'],
            $data['item_ids'] === null ? null : array_map('intval', $data['item_ids']));

        return $this->success(message: 'Section order saved.');
    }
}
