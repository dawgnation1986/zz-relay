<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\MailConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

class SettingController extends Controller
{
    private const DEFAULTS = [
        'site_name' => 'ZZ 中转站',
        'registration_enabled' => '1',
        'email_verification_required' => '0',
        'default_quota' => '500000',
        'announcement' => '',
        'allow_user_create_token' => '1',
        'virtual_keyboard_enabled' => '0',
        'gesture_enabled' => '1',
        'quota_per_usd' => '500000',
        'pricing_mode' => 'USER',
        'invite_reward_enabled' => '0',
        'invite_reward_unit' => 'quota',
        'invite_reward_inviter' => '0',
        'invite_reward_invitee' => '0',
        'oauth_github_client_id' => '',
        'oauth_github_client_secret' => '',
        'oauth_google_client_id' => '',
        'oauth_google_client_secret' => '',
        'mail_host' => '',
        'mail_provider' => 'custom',
        'mail_port' => '587',
        'mail_encryption' => 'tls',
        'mail_username' => '',
        'mail_password' => '',
        'mail_from_address' => '',
        'mail_from_name' => '',
        'balance_alert_enabled' => '0',
        'balance_alert_threshold' => '5',
        'balance_expiry_warning_days' => '7',
        'balance_alert_emails' => '',
    ];

    public function publicSettings(): JsonResponse
    {
        return response()->json([
            'site_name' => Setting::get('site_name', self::DEFAULTS['site_name']),
            'registration_enabled' => (string) Setting::get('registration_enabled', '1') === '1',
            'announcement' => (string) Setting::get('announcement', ''),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'usd_cny_rate' => (float) Setting::get('payment_usd_rate', 7.2),
            'pricing_mode' => (string) Setting::get('pricing_mode', 'USER'),
            'interaction' => [
                'virtual_keyboard_enabled' => (string) Setting::get('virtual_keyboard_enabled', '0') === '1',
                'gesture_enabled' => (string) Setting::get('gesture_enabled', '1') === '1',
            ],
            'invite_reward' => [
                'enabled' => (string) Setting::get('invite_reward_enabled', '0') === '1',
                'unit' => \App\Services\InviteService::rewardUnit(),
                'inviter_amount' => (float) Setting::get('invite_reward_inviter', 0),
                'invitee_amount' => (float) Setting::get('invite_reward_invitee', 0),
                'inviter_quota' => \App\Services\InviteService::rewardConfig()['inviter_quota'],
                'invitee_quota' => \App\Services\InviteService::rewardConfig()['invitee_quota'],
            ],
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

        $settings['mail_password_set'] = (string) ($settings['mail_password'] ?? '') !== '';
        $settings['mail_password'] = '';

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
            'pricing_mode' => ['nullable', 'in:CNY,USD,USER'],
            'announcement' => ['nullable', 'string', 'max:2000'],
            'allow_user_create_token' => ['nullable'],
            'virtual_keyboard_enabled' => ['nullable'],
            'gesture_enabled' => ['nullable'],
            'invite_reward_enabled' => ['nullable'],
            'invite_reward_unit' => ['nullable', 'in:quota,CNY,USD'],
            'invite_reward_inviter' => ['nullable', 'numeric', 'min:0'],
            'invite_reward_invitee' => ['nullable', 'numeric', 'min:0'],
            'oauth_github_client_id' => ['nullable', 'string', 'max:200'],
            'oauth_github_client_secret' => ['nullable', 'string', 'max:200'],
            'oauth_google_client_id' => ['nullable', 'string', 'max:200'],
            'oauth_google_client_secret' => ['nullable', 'string', 'max:200'],
            'mail_host' => ['nullable', 'string', 'max:255'],
            'mail_provider' => ['nullable', 'string', 'max:30'],
            'mail_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'mail_encryption' => ['nullable', 'in:tls,ssl,none'],
            'mail_username' => ['nullable', 'string', 'max:255'],
            'mail_password' => ['nullable', 'string', 'max:500'],
            'mail_from_address' => ['nullable', 'email', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:100'],
            'balance_alert_enabled' => ['nullable'],
            'balance_alert_threshold' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'balance_expiry_warning_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'balance_alert_emails' => ['nullable', 'string', 'max:1000'],
        ]);

        $secretKeys = ['oauth_github_client_secret', 'oauth_google_client_secret', 'mail_password'];

        if ($request->has('balance_alert_enabled')
            && $request->boolean('balance_alert_enabled')
            && trim((string) $request->input('balance_alert_emails', '')) === '') {
            return response()->json(['message' => '启用 API 余额预警前请填写收件邮箱'], 422);
        }

        foreach ($data as $key => $value) {
            if ($value === null) {
                // Laravel 会把空字符串转成 null；只有用户确实提交了空值时才清空，
                // 未传入的字段保持原值。密码等密钥字段留空表示不修改。
                if (! $request->has($key) || in_array($key, ['mail_port', 'default_quota', 'quota_per_usd'], true)) {
                    continue;
                }
                $value = '';
            }

            if (in_array($key, $secretKeys, true) && (string) $value === '') {
                continue;
            }

            if (in_array($key, $secretKeys, true)) {
                $value = 'enc:'.Crypt::encryptString((string) $value);
            }

            if (in_array($key, ['registration_enabled', 'allow_user_create_token', 'email_verification_required', 'balance_alert_enabled', 'invite_reward_enabled', 'virtual_keyboard_enabled', 'gesture_enabled'], true)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            }

            Setting::set($key, (string) $value);
        }

        return response()->json(['message' => '设置已保存']);
    }

    public function testMail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        if (! MailConfigService::isConfigured()) {
            return response()->json(['message' => '请先填写并保存 SMTP 主机'], 422);
        }

        try {
            MailConfigService::apply();
            $siteName = (string) Setting::get('site_name', 'ZZ 中转站');
            Mail::raw("这是一封来自 {$siteName} 的 SMTP 测试邮件。\n\n发送时间：".now()->toDateTimeString(), function ($message) use ($data, $siteName) {
                $message->to($data['email'])->subject($siteName.' SMTP 测试');
            });

            return response()->json(['message' => '测试邮件已发送到 '.$data['email']]);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'SMTP 发送失败：'.$e->getMessage()], 422);
        }
    }
}
