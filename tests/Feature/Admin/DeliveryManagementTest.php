<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Filament\Resources\DeliveryCoverageRequestResource;
use App\Filament\Resources\DeliveryCoverageRequestResource\Pages\ListDeliveryCoverageRequests;
use App\Filament\Resources\DeliveryZoneResource;
use App\Filament\Resources\DeliveryZoneResource\Pages\EditDeliveryZoneMap;
use App\Filament\Resources\ShopLocationResource;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\DeliveryCoverageService;
use App\Support\Delivery\CandidateDeliveryZoneGeometry;
use App\Support\Delivery\GeometryValidator;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->admin = Admin::query()->create(['name' => 'Manager', 'email' => 'manager@example.com', 'password' => 'password', 'role' => AdminRole::Manager, 'status' => AdminStatus::Active]);
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders delivery management screens and enforces access', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'city', 'name' => 'Nankana city']);
    $this->get(DeliveryZoneResource::getUrl('index'))->assertOk()->assertSee('Nankana city');
    $this->get(DeliveryZoneResource::getUrl('map', ['record' => $zone]))->assertOk()->assertSee('Save draft');
    $this->get(DeliveryCoverageRequestResource::getUrl('index'))->assertOk();
    $this->get(ShopLocationResource::getUrl('index'))->assertOk();
    $this->admin->update(['role' => AdminRole::DeliveryStaff]);
    $this->get(DeliveryZoneResource::getUrl('index'))->assertForbidden();
    $this->get(DeliveryZoneResource::getUrl('map', ['record' => $zone]))->assertForbidden();
    $this->get(DeliveryCoverageRequestResource::getUrl('index'))->assertForbidden();
    $this->get(ShopLocationResource::getUrl('index'))->assertForbidden();
});

it('saves a draft and activates it through the map page', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'city', 'name' => 'City']);
    $geometry = ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]];
    Livewire::test(EditDeliveryZoneMap::class, ['record' => $zone->id])
        ->call('saveDraft', json_encode($geometry), 0)
        ->call('activate', 1)
        ->assertHasNoErrors();
    expect($zone->fresh()->status)->toBe('active')->and($zone->fresh()->geometry)->toEqual($geometry);
});

it('approves a coverage request through the admin queue', function (): void {
    $user = User::factory()->create();
    $address = CustomerAddress::query()->create(['user_id' => $user->id, 'name' => 'Contact', 'phone' => '03001234567', 'address' => 'Test road']);
    $address->forceFill(['latitude' => 31.3, 'longitude' => 73.4, 'location_revision' => 1])->save();
    $request = DeliveryCoverageRequest::query()->create(['user_id' => $user->id, 'customer_address_id' => $address->id, 'location_revision' => 1, 'latitude' => 31.3, 'longitude' => 73.4, 'shop_name' => 'Shop', 'contact_name' => 'Contact', 'phone' => '03001234567', 'address' => 'Test road', 'coverage_reason' => 'outside_coverage', 'status' => 'pending']);
    Livewire::test(ListDeliveryCoverageRequests::class)->callTableAction('approve', $request, ['note' => 'Approved'])->assertHasNoTableActionErrors();
    expect($request->fresh()->status)->toBe('approved')->and($request->fresh()->reviewed_by_admin_id)->toBe($this->admin->id);
});

it('shows coverage requests and approximate distance to the active boundary', function (): void {
    $zone = DeliveryZone::query()->create([
        'code' => 'city', 'name' => 'City', 'status' => 'active', 'reviewed_at' => now(),
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]],
    ]);
    $service = app(DeliveryCoverageService::class);
    expect($service->distanceToNearestBoundary(31.05, 73.101))->toBeGreaterThan(90)->toBeLessThan(100);
    $zone->update(['status' => 'archived']);
    expect($service->distanceToNearestBoundary(31.05, 73.101))->toBeNull();
});

it('refuses a stale draft activation from the map page', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'city', 'name' => 'City']);
    $geometry = ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]];
    $component = Livewire::test(EditDeliveryZoneMap::class, ['record' => $zone->id]);
    $component->call('saveDraft', json_encode($geometry), 0)->call('activate', 0);
    expect($zone->fresh()->status)->toBe('draft')->and($zone->fresh()->geometry)->toBeNull();
});

it('loads a partial research boundary as a draft with provenance and never overwrites an existing draft', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'buchaki', 'name' => 'Buchaki']);
    $page = Livewire::test(EditDeliveryZoneMap::class, ['record' => $zone->id]);
    $page->call('loadCandidate', 0)->assertHasNoErrors();
    $zone->refresh();
    expect($zone->status)->toBe('draft')->and($zone->geometry)->toBeNull()->and($zone->draft_version)->toBe(1);
    expect($zone->draft_geometry)->toEqual(CandidateDeliveryZoneGeometry::geometryFor('buchaki'));
    $this->assertDatabaseHas('delivery_zone_candidate_imports', ['delivery_zone_id' => $zone->id, 'zone_code' => 'buchaki', 'review_state' => 'partial_boundary_requires_local_review']);
    $page->call('loadCandidate', 1);
    expect($zone->fresh()->draft_version)->toBe(1);
    expect(DB::table('delivery_zone_candidate_imports')->count())->toBe(1);
});

it('shows research limitations for missing and partial zone geometry', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'buchaki', 'name' => 'Buchaki']);
    $this->get(DeliveryZoneResource::getUrl('map', ['record' => $zone]))->assertOk()->assertSee('Research is incomplete')->assertSee('Load partial researched draft')->assertSee('Talwandian');
    $city = DeliveryZone::query()->create(['code' => 'nankana-city', 'name' => 'Nankana']);
    $this->get(DeliveryZoneResource::getUrl('map', ['record' => $city]))->assertOk()->assertSee('The settlement research does not include a boundary for this zone');
});

it('displays the limitations of the supplied Shahkot Road draft', function (): void {
    $feature = json_decode(file_get_contents(resource_path('delivery-zones/shahkot-road/Shahkot_Road_1km_Buffer.geojson')), true, 512, JSON_THROW_ON_ERROR);
    app(GeometryValidator::class)->validate($feature['geometry']);
    $zone = DeliveryZone::query()->create(['code' => 'shahkot-road', 'name' => 'Shahkot Road', 'draft_geometry' => $feature['geometry']]);
    DB::table('delivery_zone_candidate_imports')->insert([
        'delivery_zone_id' => $zone->id, 'zone_code' => $zone->code, 'dataset_version' => 'user-supplied',
        'geometry_sha256' => str_repeat('a', 64), 'review_state' => 'user_supplied_corridor',
        'sources' => '[]', 'limitations' => '[]', 'attribution' => 'User supplied', 'imported_at' => now(),
    ]);
    $this->get(DeliveryZoneResource::getUrl('map', ['record' => $zone]))->assertOk()
        ->assertSee('User-supplied 1 km corridor')
        ->assertSee('straight segments between waypoints')
        ->assertSee('route start lies outside this polygon');
});
