<?php

namespace App\Http\Controllers\Admin;

use App\Http\Responses\ProfilePhotoResponse;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CustomerPhotoController
{
    public function __invoke(User $user, string $photo): StreamedResponse
    {
        Gate::authorize('view', $user);

        return ProfilePhotoResponse::make($user, $photo);
    }
}
