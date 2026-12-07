<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;

class AppConfigController extends Controller
{
    use ApiResponse;

    public function __invoke(): JsonResponse
    {
        $settings = PlatformSetting::where('is_public', true)
            ->get()
            ->mapWithKeys(fn (PlatformSetting $s): array => [$s->key => $s->typed_value])
            ->toArray();

        $googleClientId = trim((string) config('services.google.client_id', ''));
        $googleEnabled = (bool) config('services.google.enabled', false) && $googleClientId !== '';

        $settings['google_auth_enabled'] = $googleEnabled;
        $settings['google_client_id'] = $googleEnabled ? $googleClientId : null;

        return $this->successResponse(
            data: $settings,
            message: 'Application configuration retrieved.',
        );
    }
}
