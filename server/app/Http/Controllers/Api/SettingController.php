<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class SettingController extends Controller
{
    private const DEFAULTS = [
        'site_name' => 'ZZ Relay',
        'registration_enabled' => '1',
        'email_verification_required' => '0',
        'default_quota' => '500000',
        'announcement' => '',
        'allow_user_create_token' => '1',
        'quota_per_usd' => '500000',
        'oauth_github_client_id' => '',
        'oauth_github_client_secret' => '',
        'oauth_google_client_id' => '',
        'oauth_google_client_secret' => '',
    ];

    public function publicSettings(): JsonResponse
    {
        return response()->json([
            'site_name' => Setting::get('site_name', self::DEFAULTS['site_name']),
            'registration_enabled' => (string) Setting::get('registration_enabled', '1') === '1',
            'announcement' => (string) Setting::get('announcement', ''),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'oauth_providers' => [
                'github' => (string) Setting::get('oauth_github_client_id', '') !== '',
                'google' => (string) Setting::get('oauth_google_client_id', '') !== '',
            ],
        ]);
    }

    public function adminIndex(): JsonResponse
    {
        $settings = array_merge(self::DEFAULTS, Setting::allAsArray());

        foreach (['github', 'google'] as $provider) {
            $settings['oauth_'.$provider.'_secret_set'] = (string) ($settings['oauth_'.$provider.'_client_secret'] ?? '') !== '';
            $settings['oauth_'.$provider.'_client_secret'] = '';
        }

        return response()->json([
            'settings' => $settings,
            'quota_per_usd' => Setting::quotaPerUsd(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'site_name' => ['nullable', 'string', 'max:60'],
            'registration_enabled' => ['nullable'],
            'email_verification_required' => ['nullable'],
            'default_quota' => ['nullable', 'integer', 'min:0'],
            'quota_per_usd' => ['nullable', 'integer', 'min:1000', 'max:100000000'],
            'announcement' => ['nullable', 'string', 'max:2000'],
            'allow_user_create_token' => ['nullable'],
            'oauth_github_client_id' => ['nullable', 'string', 'max:200'],
            'oauth_github_client_secret' => ['nullable', 'string', 'max:200'],
            'oauth_google_client_id' => ['nullable', 'string', 'max:200'],
            'oauth_google_client_secret' => ['nullable', 'string', 'max:200'],
        ]);

        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }

            if (in_array($key, ['oauth_github_client_secret', 'oauth_google_client_secret'], true) && (string) $value === '') {
                continue;
            }

            if (in_array($key, ['oauth_github_client_secret', 'oauth_google_client_secret'], true)) {
                $value = 'enc:'.Crypt::encryptString((string) $value);
            }

            if (in_array($key, ['registration_enabled', 'allow_user_create_token', 'email_verification_required'], true)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            }

            Setting::set($key, (string) $value);
        }

        return response()->json(['message' => '设置已保存']);
    }
}
