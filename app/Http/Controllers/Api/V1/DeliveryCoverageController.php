<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Api\Controller;
use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Services\CoverageRequestService;
use App\Services\DeliveryCoverageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeliveryCoverageController extends Controller
{
    public function check(Request $request, DeliveryCoverageService $service)
    {
        $data = $request->validate($this->rules());

        return $this->success($service->check((float) $data['latitude'], (float) $data['longitude'], isset($data['gps_accuracy_m']) ? (float) $data['gps_accuracy_m'] : null));
    }

    public function show(Request $request, CustomerAddress $address, DeliveryCoverageService $service)
    {
        $this->authorize('view', $address);

        return $this->success($this->location($address, $service));
    }

    public function save(Request $request, CustomerAddress $address, DeliveryCoverageService $service)
    {
        $this->authorize('update', $address);
        $data = $request->validate($this->rules() + ['captured_at' => ['nullable', 'date', 'before_or_equal:now'], 'landmark' => ['nullable', 'string', 'max:255']]);
        $address = DB::transaction(function () use ($address, $data) {
            $address = CustomerAddress::query()->lockForUpdate()->findOrFail($address->id);
            $changed = $address->latitude === null || $address->longitude === null || number_format((float) $address->latitude, 6, '.', '') !== number_format((float) $data['latitude'], 6, '.', '') || number_format((float) $address->longitude, 6, '.', '') !== number_format((float) $data['longitude'], 6, '.', '');
            if ($changed) {
                $address->location_revision++;
                DeliveryCoverageRequest::query()->where('customer_address_id', $address->id)->where('status', 'pending')->update(['status' => 'superseded', 'superseded_at' => now(), 'superseded_reason' => 'Location changed']);
            }
            $address->latitude = $data['latitude'];
            $address->longitude = $data['longitude'];
            $address->gps_accuracy_m = $data['gps_accuracy_m'] ?? null;
            $address->location_captured_at = $data['captured_at'] ?? null;
            $address->location_saved_at = now();
            if (array_key_exists('landmark', $data)) {
                $address->landmark = $data['landmark'];
            }
            $address->save();

            return $address->fresh();
        });

        return $this->success($this->location($address, $service));
    }

    public function submit(Request $request, CustomerAddress $address, CoverageRequestService $service)
    {
        $this->authorize('update', $address);
        $data = $request->validate(['location_revision' => ['required', 'integer', 'min:0'], 'shop_name' => ['nullable', 'string', 'max:255'], 'customer_note' => ['nullable', 'string', 'max:500']]);
        [$item, $created] = $service->submit($request->user(), $address->id, (int) $data['location_revision'], $data['shop_name'] ?? null, $data['customer_note'] ?? null);

        return $this->success($this->requestData($item->fresh(), app(DeliveryCoverageService::class)), null, $created ? 201 : 200);
    }

    public function index(Request $request, DeliveryCoverageService $service)
    {
        return $this->success(DeliveryCoverageRequest::query()->where('user_id', $request->user()->id)->orderByDesc('id')->paginate(20)->through(fn (DeliveryCoverageRequest $item) => $this->requestData($item, $service)));
    }

    public function requestDetails(Request $request, DeliveryCoverageRequest $coverageRequest, DeliveryCoverageService $service)
    {
        if ($coverageRequest->user_id !== $request->user()->id) {
            throw new BusinessException('Request not found.', 404);
        }

        return $this->success($this->requestData($coverageRequest, $service));
    }

    private function rules(): array
    {
        return ['latitude' => ['required', 'numeric', 'between:-90,90'], 'longitude' => ['required', 'numeric', 'between:-180,180'], 'gps_accuracy_m' => ['nullable', 'numeric', 'gt:0', 'max:999999.99']];
    }

    private function requestData(DeliveryCoverageRequest $item, DeliveryCoverageService $service): array
    {
        return $item->toArray() + [
            'area_status' => $service->orderCoverage(CustomerAddress::query()->find($item->customer_address_id))['status'],
            // A system supersede (moved pin) is not an admin's note.
            'admin_note' => $item->superseded_by_admin_id !== null ? $item->superseded_reason : $item->decision_note,
        ];
    }

    private function location(CustomerAddress $address, DeliveryCoverageService $service): array
    {
        $area = $service->orderCoverage($address);

        return ['area_status' => $area['status'], 'admin_note' => $area['note'], 'latitude' => $address->latitude, 'longitude' => $address->longitude, 'gps_accuracy_m' => $address->gps_accuracy_m, 'captured_at' => $address->location_captured_at, 'saved_at' => $address->location_saved_at, 'landmark' => $address->landmark, 'location_revision' => $address->location_revision, 'coverage' => $service->forAddress($address)];
    }
}
