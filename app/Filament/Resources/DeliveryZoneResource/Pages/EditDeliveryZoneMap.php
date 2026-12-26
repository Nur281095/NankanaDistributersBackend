<?php

namespace App\Filament\Resources\DeliveryZoneResource\Pages;

use App\Exceptions\BusinessException;
use App\Filament\Resources\DeliveryZoneResource;
use App\Models\Admin;
use App\Models\DeliveryZone;
use App\Services\DeliveryZoneService;
use App\Support\Delivery\CandidateDeliveryZoneGeometry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditDeliveryZoneMap extends Page
{
    use InteractsWithRecord;

    protected static string $resource = DeliveryZoneResource::class;

    protected static string $view = 'filament.delivery.zone-map';

    public int $draftVersion;

    public int $activeVersion;

    public function mount(int|string $record): void
    {
        abort_unless(DeliveryZoneResource::permitted(), 403);
        $this->record = $this->resolveRecord($record);
        $this->draftVersion = $this->record->draft_version;
        $this->activeVersion = $this->record->geometry_version;
    }

    public function saveDraft(string $json, int $expectedVersion): void
    {
        abort_unless(DeliveryZoneResource::permitted(), 403);
        try {
            $geometry = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($geometry)) {
                throw ValidationException::withMessages(['geometry' => 'Invalid geometry.']);
            }
            $zone = app(DeliveryZoneService::class)->saveDraft(auth('admin')->user(), $this->record->id, $geometry, $expectedVersion);
            $this->record = $zone;
            $this->draftVersion = $zone->draft_version;
            $this->dispatch('delivery-zone-saved', geometry: $zone->draft_geometry, draftVersion: $zone->draft_version);
            Notification::make()->success()->title('Draft saved')->send();
        } catch (\JsonException|ValidationException|BusinessException $exception) {
            Notification::make()->danger()->title('Could not save draft')->body($exception->getMessage())->send();
        }
    }

    public function loadCandidate(int $expectedVersion): void
    {
        abort_unless(DeliveryZoneResource::permitted(), 403);
        try {
            $candidate = CandidateDeliveryZoneGeometry::get($this->record->code);
            if ($candidate['geometry'] === null) {
                throw new BusinessException('No researched boundary is available for this zone.');
            }
            $zone = DB::transaction(function () use ($candidate, $expectedVersion) {
                $admin = Admin::query()->whereKey(auth('admin')->id())->lockForUpdate()->firstOrFail();
                $zone = DeliveryZone::query()->lockForUpdate()->findOrFail($this->record->id);
                if ($zone->draft_geometry !== null) {
                    throw new BusinessException('An existing draft is already present. Reload the page to review it.', 409);
                }
                $zone = app(DeliveryZoneService::class)->saveDraft($admin, $zone->id, $candidate['geometry'], $expectedVersion);
                DB::table('delivery_zone_candidate_imports')->insert([
                    'delivery_zone_id' => $zone->id,
                    'zone_code' => $zone->code,
                    'dataset_version' => CandidateDeliveryZoneGeometry::DATASET_VERSION,
                    'geometry_sha256' => CandidateDeliveryZoneGeometry::fingerprintOf($candidate['geometry']),
                    'review_state' => $candidate['review_state'],
                    'sources' => json_encode($candidate['sources'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'limitations' => json_encode($candidate['limitations'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'attribution' => CandidateDeliveryZoneGeometry::OSM_ATTRIBUTION,
                    'imported_at' => now(),
                ]);

                return $zone;
            });
            $this->record = $zone;
            $this->draftVersion = $zone->draft_version;
            $this->dispatch('delivery-zone-candidate-loaded', geometry: $zone->draft_geometry);
            Notification::make()->warning()->title('Partial draft loaded')->body('This does not cover the complete route. Review and extend it before activation.')->send();
        } catch (ValidationException|BusinessException $exception) {
            Notification::make()->danger()->title('Could not load researched boundary')->body($exception->getMessage())->send();
        }
    }

    public function activate(int $expectedVersion): void
    {
        abort_unless(DeliveryZoneResource::permitted(), 403);
        try {
            $this->record = app(DeliveryZoneService::class)->activate(auth('admin')->user(), $this->record->id, $expectedVersion);
            $this->draftVersion = $this->record->draft_version;
            $this->activeVersion = $this->record->geometry_version;
            $this->dispatch('delivery-zone-activated', geometry: $this->record->geometry, draftVersion: $this->draftVersion);
            Notification::make()->success()->title('Boundary activated')->send();
        } catch (ValidationException|BusinessException $exception) {
            Notification::make()->danger()->title('Could not activate boundary')->body($exception->getMessage())->send();
        }
    }

    public function archive(int $expectedVersion): void
    {
        abort_unless(DeliveryZoneResource::permitted(), 403);
        try {
            $this->record = app(DeliveryZoneService::class)->archive(auth('admin')->user(), $this->record->id, $expectedVersion);
            $this->activeVersion = $this->record->geometry_version;
            Notification::make()->success()->title('Zone archived')->send();
        } catch (BusinessException $exception) {
            Notification::make()->danger()->title('Could not archive zone')->body($exception->getMessage())->send();
        }
    }
}
