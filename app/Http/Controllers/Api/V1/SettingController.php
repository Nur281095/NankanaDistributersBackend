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
        $settings['delivery_coverage_mode'] = $this->settingsService->get('delivery_coverage_mode', 'disabled');
        $settings['delivery_coverage_ready'] = (bool) $this->settingsService->get('delivery_coverage_ready', false);
        $settings['customer_areas'] = array_map(
            fn (CustomerArea $area): array => ['value' => $area->value, 'label' => $area->label()],
            CustomerArea::cases(),
        );

        return $this->success($settings);
    }
}
