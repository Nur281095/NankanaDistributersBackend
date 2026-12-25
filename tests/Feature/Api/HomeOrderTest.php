<?php

use App\Enums\HomeLinkType;
use App\Enums\HomeSectionType;
use App\Enums\ProductCollectionSource;
use App\Models\HomeSection;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\HomeSectionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([DemoCatalogSeeder::class, HomeSectionsSeeder::class]);
    $extra = Product::query()->active()->firstOrFail()->replicate();
    $extra->fill(['name' => 'Other product', 'slug' => 'other-product', 'sku_code' => 'OTHER']);
    $extra->save();
});

function homeOrderSection(int $id): array
{
    $sections = test()->getJson('/api/v1/home')->assertOk()->json('data.sections');

    return collect($sections)->firstWhere('id', $id);
}

it('grants access to the existing account, never to an email supplied in a profile', function (): void {
    $owner = User::factory()->create(['email' => 'editor@example.test']);
    $customer = User::factory()->create();
    $this->artisan('home:editor', ['email' => 'EDITOR@example.test'])->assertSuccessful();

    $this->getJson('/api/v1/auth/profile', authApiHeaders($owner))
        ->assertOk()->assertJsonPath('data.can_edit_home_layout', true);
    Auth::forgetGuards();

    $this->patchJson('/api/v1/auth/profile', ['can_edit_home_layout' => true], authApiHeaders($customer))
        ->assertOk()->assertJsonPath('data.can_edit_home_layout', false);
    $this->artisan('home:editor', ['email' => 'editor@example.test', '--revoke' => true])->assertSuccessful();
    expect($owner->fresh()->canEditHomeLayout())->toBeFalse();
});

it('restricts saves to editors, rejects stale and foreign items, and preserves hidden product positions', function (): void {
    $products = Product::query()->active()->orderBy('id')->limit(3)->get();
    $section = HomeSection::query()->where('product_source', ProductCollectionSource::Manual)->firstOrFail();
    $section->update(['product_limit' => 2]);
    $section->products()->sync([
        $products[0]->id => ['sort_order' => 0],
        $products[1]->id => ['sort_order' => 1],
        $products[2]->id => ['sort_order' => 2],
    ]);
    $url = "/api/v1/home/sections/{$section->id}/order";
    $payload = [
        'revision' => homeOrderSection($section->id)['order_revision'],
        'item_ids' => [$products[1]->id, $products[0]->id],
    ];

    $this->patchJson($url, $payload)->assertUnauthorized();
    $this->patchJson($url, $payload, authApiHeaders(User::factory()->create()))->assertForbidden();
    Auth::forgetGuards();

    $editor = User::factory()->create(['can_edit_home_layout' => true]);
    $headers = authApiHeaders($editor);
    $this->patchJson($url, [...$payload, 'item_ids' => [$products[1]->id, $products[1]->id]], $headers)
        ->assertUnprocessable();
    $this->patchJson($url, [...$payload, 'item_ids' => [$products[1]->id, $products[2]->id]], $headers)
        ->assertUnprocessable();
    $this->patchJson($url, $payload, $headers)->assertOk();
    expect(array_column(homeOrderSection($section->id)['data']['products'], 'id'))->toBe($payload['item_ids']);
    expect($section->products()->pluck('products.id')->all())->toBe([...$payload['item_ids'], $products[2]->id]);
    $this->patchJson($url, $payload, $headers)->assertConflict();
});

it('applies an automatic section override, falls back for ineligible products, and can reset', function (): void {
    $products = Product::query()->active()->orderBy('id')->limit(3)->get();
    foreach ($products as $product) {
        $product->update(['is_featured' => true]);
    }
    $section = HomeSection::query()->where('product_source', ProductCollectionSource::Featured)->firstOrFail();
    $section->update(['product_limit' => 2]);
    $before = homeOrderSection($section->id);
    $original = array_column($before['data']['products'], 'id');
    $order = array_reverse($original);
    $url = "/api/v1/home/sections/{$section->id}/order";
    $headers = authApiHeaders(User::factory()->create(['can_edit_home_layout' => true]));

    $this->patchJson($url, ['revision' => $before['order_revision'], 'item_ids' => $order], $headers)->assertOk();
    $saved = homeOrderSection($section->id);
    expect(array_column($saved['data']['products'], 'id'))->toBe($order);
    expect($saved['has_order_override'])->toBeTrue();

    Product::query()->whereKey($order[0])->update(['is_featured' => false]);
    $filled = homeOrderSection($section->id);
    expect(array_column($filled['data']['products'], 'id'))->toHaveCount(2)->not->toContain($order[0]);
    expect($filled['data']['products'][0]['id'])->toBe($order[1]);

    $this->patchJson($url, ['revision' => $filled['order_revision'], 'item_ids' => null], $headers)->assertOk();
    expect(homeOrderSection($section->id)['has_order_override'])->toBeFalse();
});

it('reorders only visible slides within a slider', function (): void {
    $section = HomeSection::query()->where('type', HomeSectionType::Slider)->firstOrFail();
    $slider = $section->slider;
    $first = $slider->slides()->firstOrFail();
    $hidden = $slider->slides()->create(['image' => 'hidden.jpg', 'link_type' => HomeLinkType::None, 'sort_order' => 1, 'is_active' => false]);
    $last = $slider->slides()->create(['image' => 'last.jpg', 'link_type' => HomeLinkType::None, 'sort_order' => 2, 'is_active' => true]);
    $before = homeOrderSection($section->id);
    $headers = authApiHeaders(User::factory()->create(['can_edit_home_layout' => true]));

    $this->patchJson("/api/v1/home/sections/{$section->id}/order", [
        'revision' => $before['order_revision'],
        'item_ids' => [$last->id, $first->id],
    ], $headers)->assertOk();

    expect(array_column(homeOrderSection($section->id)['data']['slides'], 'id'))->toBe([$last->id, $first->id]);
    expect($hidden->fresh()->sort_order)->toBe(1);
});
