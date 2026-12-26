<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Resources\DeliveryZoneResource;
use App\Models\ShopVerification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ShopVerificationPhotoController
{
    public function __invoke(ShopVerification $shopVerification): StreamedResponse
    {
        abort_unless(DeliveryZoneResource::permitted(), Response::HTTP_FORBIDDEN);

        $disk = Storage::disk('local');
        abort_if($disk->missing($shopVerification->photo_path), Response::HTTP_NOT_FOUND);

        return $disk->response($shopVerification->photo_path, basename($shopVerification->photo_path), [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
