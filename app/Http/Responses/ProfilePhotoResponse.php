<?php

namespace App\Http\Responses;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProfilePhotoResponse
{
    public static function make(User $user, string $photo): StreamedResponse
    {
        $path = $user->profile_photo_path;
        abort_if($path === null || basename($path) !== $photo, Response::HTTP_NOT_FOUND);

        $disk = Storage::disk('local');
        abort_if($disk->missing($path), Response::HTTP_NOT_FOUND);

        return $disk->response($path, $photo, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
