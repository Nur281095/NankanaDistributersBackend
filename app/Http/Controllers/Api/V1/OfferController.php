<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Controller;
use App\Http\Requests\Api\Catalog\CatalogListRequest;
use App\Http\Resources\ProductResource;
use App\Services\OfferService;
use Illuminate\Http\JsonResponse;

class OfferController extends Controller
{
    public function __construct(private readonly OfferService $offers) {}

    public function show(int $offer): JsonResponse
    {
        $record = $this->offers->findAvailableOffer($offer);

        return $this->success([
            'id' => $record->id,
            'title' => $record->title,
            'description' => $record->description,
            'image' => $record->image,
            'end_date' => $record->end_date->toDateString(),
        ]);
    }

    public function products(CatalogListRequest $request, int $offer): JsonResponse
    {
        $record = $this->offers->findAvailableOffer($offer);
        $products = $this->offers->eligibleProducts($record)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')
            ->paginate(perPage: $request->perPage(), page: $request->page());

        return $this->paginated($products, ProductResource::class);
    }
}
