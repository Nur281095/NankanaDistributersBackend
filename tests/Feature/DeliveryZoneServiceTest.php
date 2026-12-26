<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\DeliveryZone;
use App\Services\DeliveryCoverageService;
use App\Services\DeliveryZoneService;
use App\Support\Delivery\GeometryValidator;
use Illuminate\Validation\ValidationException;

function zoneGeometry(): array
{
    return ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]];
}

function zoneAdmin(AdminRole $role = AdminRole::Admin, AdminStatus $status = AdminStatus::Active): Admin
{
    return Admin::query()->create(['name' => 'Reviewer', 'email' => uniqid().'@example.com', 'password' => 'password', 'role' => $role, 'status' => $status]);
}

it('keeps the active boundary until the reviewed draft is activated', function (): void {
    $admin = zoneAdmin();
    $zone = DeliveryZone::query()->create(['code' => 'city', 'name' => 'City']);
    $service = app(DeliveryZoneService::class);
    $draft = $service->saveDraft($admin, $zone->id, zoneGeometry(), 0);
    expect($draft->status)->toBe('draft')->and($draft->draft_version)->toBe(1);
    $active = $service->activate($admin, $zone->id, 1);
    expect($active->status)->toBe('active')->and($active->geometry_version)->toBe(1)->and($active->reviewed_by_admin_id)->toBe($admin->id);
    expect(app(DeliveryCoverageService::class)->check(31.05, 73.05, 10)['status'])->toBe('within_coverage');
    $replacement = ['type' => 'MultiPolygon', 'coordinates' => [[[[74, 31], [74.1, 31], [74.1, 31.1], [74, 31.1], [74, 31]]]]];
    $draft = $service->saveDraft($admin, $zone->id, $replacement, 2);
    expect($draft->geometry)->toEqual(zoneGeometry());
    expect(app(DeliveryCoverageService::class)->check(31.05, 73.05, 10)['status'])->toBe('within_coverage');
    expect(fn () => $service->activate($admin, $zone->id, 2))->toThrow(BusinessException::class);
    $service->activate($admin, $zone->id, 3);
    expect(app(DeliveryCoverageService::class)->check(31.05, 74.05, 10)['status'])->toBe('within_coverage');
    expect($service->archive($admin, $zone->id, 2)->status)->toBe('archived');
    expect(app(DeliveryCoverageService::class)->check(31.05, 74.05, 10)['status'])->toBe('coverage_unavailable');
});

it('restricts zone changes to active administrators and managers', function (): void {
    $zone = DeliveryZone::query()->create(['code' => 'city', 'name' => 'City']);
    $service = app(DeliveryZoneService::class);
    foreach ([zoneAdmin(AdminRole::DeliveryStaff), zoneAdmin(AdminRole::Manager, AdminStatus::Inactive)] as $admin) {
        expect(fn () => $service->saveDraft($admin, $zone->id, zoneGeometry(), 0))->toThrow(BusinessException::class);
    }
    expect($service->saveDraft(zoneAdmin(AdminRole::Manager), $zone->id, zoneGeometry(), 0)->draft_version)->toBe(1);
});

it('validates separate polygons and holes', function (): void {
    $geometry = zoneGeometry();
    $geometry['coordinates'][0][] = [[73.02, 31.02], [73.04, 31.02], [73.04, 31.04], [73.02, 31.04], [73.02, 31.02]];
    $geometry['coordinates'][] = [[[74, 31], [74.1, 31], [74.1, 31.1], [74, 31.1], [74, 31]]];
    app(GeometryValidator::class)->validate($geometry);
    expect(true)->toBeTrue();
});

it('rejects invalid topology and malformed positions', function (array $geometry): void {
    expect(fn () => app(GeometryValidator::class)->validate($geometry))->toThrow(ValidationException::class);
})->with([
    'open ring' => [['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [74, 31], [74, 32], [73, 32]]]]]],
    'self intersection' => [['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [74, 32], [73, 32], [74, 31], [73, 31]]]]]],
    'outside hole' => [['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [74, 31], [74, 32], [73, 32], [73, 31]], [[75, 31], [76, 31], [76, 32], [75, 31]]]]]],
    'invalid latitude' => [['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [74, 31], [74, 100], [73, 31]]]]]],
    'overlapping components' => [['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [74, 31], [74, 32], [73, 32], [73, 31]]], [[[73.5, 31.5], [74.5, 31.5], [74.5, 32.5], [73.5, 32.5], [73.5, 31.5]]]]]],
]);
