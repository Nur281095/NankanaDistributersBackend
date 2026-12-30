<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Http\Responses\ApiResponse;
use App\Services\SettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs on the whole API group, so it also covers public routes called with a
 * token. Exempt routes opt out with withoutMiddleware().
 */
class EnsurePhoneVerified
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->isPhoneVerificationRequired()) {
            return $next($request);
        }

        $user = $request->user('sanctum');

        // Guests pass; inactive accounts are left to user.active.
        if ($user === null || $user->status !== UserStatus::Active || $user->phone_verified_at !== null) {
            return $next($request);
        }

        return ApiResponse::error(
            'Verify your phone number to continue.',
            Response::HTTP_FORBIDDEN,
            code: 'phone_verification_required',
        );
    }
}
