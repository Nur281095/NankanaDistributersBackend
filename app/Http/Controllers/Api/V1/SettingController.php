<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CustomerArea;
use App\Http\Controllers\Api\Controller;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;

class SettingController extends Controller
{
    public function __construct(
        private readonly SettingsService $settingsService,
    ) {}

    public function index(): JsonResponse
    {
        $settings = $this->settingsService->publicSettings();
        $settings['customer_areas'] = array_map(
            fn (CustomerArea $area): array => ['value' => $area->value, 'label' => $area->label()],
            CustomerArea::cases(),
        );

        return $this->success($settings);
    }
}
