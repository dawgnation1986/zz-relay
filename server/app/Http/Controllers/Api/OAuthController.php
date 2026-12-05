<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuthToken;
use App\Models\Setting;
use App\Models\User;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * GitHub / Google OAuth 登录。需要在站点后台配置 client_id / client_secret。
 * 回调成功后跳转用户控制台，并在 URL 中带上一次性登录 token。
 */
class OAuthController extends Controller
{
    private const PROVIDERS = [
        'github' => [
            'authorize' => 'https://github.com/login/oauth/authorize',
            'token' => 'https://github.com/login/oauth/access_token',
            'user' => 'https://api.github.com/user',
            'emails' => 'https://api.github.com/user/emails',
            'scope' => 'read:user user:email',
        ],
        'google' => [
            'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token' => 'https://oauth2.googleapis.com/token',
            'user' => 'https://openidconnect.googleapis.com/v1/userinfo',
            'emails' => null,
            'scope' => 'openid email profile',
        ],
    ];

    public function redirect(Request $request, string $provider)
    {
        if (! isset(self::PROVIDERS[$provider])) {
            return response()->json(['message' => '不支持的 OAuth 提供商'], 404);
        }

        $clientId = (string) Setting::get('oauth_'.$provider.'_client_id', '');
        if ($clientId === '') {
            return response()->json(['message' => '站点尚未配置 '.$provider.' OAuth'], 503);
        }

        $state = Str::random(40);
        Cache::put('oauth_state:'.$state, $provider, 600);

        $config = self::PROVIDERS[$provider];
        $params = [
            'client_id' => $clientId,
            'redirect_uri' => $this->callbackUrl($provider),
            'response_type' => 'code',
            'scope' => $config['scope'],
            'state' => $state,
        ];

        if ($provider === 'google') {
            $params['access_type'] = 'online';
            $params['prompt'] = 'select_account';
        }

        return redirect()->away($config['authorize'].'?'.http_build_query($params));
    }

    public function callback(Request $request, string $provider, WalletService $wallet)
    {
        if (! isset(self::PROVIDERS[$provider])) {
            return response()->json(['message' => '不支持的 OAuth 提供商'], 404);
        }

        $state = (string) $request->query('state', '');
        if ($state === '' || Cache::pull('oauth_state:'.$state) !== $provider) {
            return response()->json(['message' => 'OAuth state 校验失败，请重新登录'], 422);
        }

        $code = (string) $request->query('code', '');
        if ($code === '') {
            return response()->json(['message' => 'OAuth 未返回授权码'], 422);
        }

        $clientId = (string) Setting::get('oauth_'.$provider.'_client_id', '');
        $clientSecret = (string) Setting::get('oauth_'.$provider.'_client_secret', '');
        if (str_starts_with($clientSecret, 'enc:')) {
            try {
                $clientSecret = \Illuminate\Support\Facades\Crypt::decryptString(substr($clientSecret, 4));
            } catch (\Throwable $e) {
                $clientSecret = '';
            }
        }
        if ($clientId === '' || $clientSecret === '') {
            return response()->json(['message' => 'OAuth 配置不完整'], 503);
        }

        $token = $this->accessToken($provider, $clientId, $clientSecret, $code);
        if (! $token) {
            return response()->json(['message' => 'OAuth 换取 access_token 失败'], 502);
        }

        $profile = $this->profile($provider, $token);
        if (! $profile || empty($profile['email'])) {
            return response()->json(['message' => 'OAuth 账号没有可用邮箱'], 422);
        }

        $email = strtolower((string) $profile['email']);
        $user = User::query()->where('email', $email)->first();

        if (! $user) {
            if ((string) Setting::get('registration_enabled', '1') !== '1') {
                return response()->json(['message' => '站点已关闭注册'], 403);
            }

            $user = DB::transaction(function () use ($profile, $email, $wallet) {
                $user = User::query()->create([
                    'username' => $this->uniqueUsername($profile['name'] ?? $email),
                    'email' => $email,
                    'password' => Str::random(32),
                    'role' => 'user',
                    'group' => 'default',
                    'quota' => 0,
                    'status' => true,
                    'email_verified_at' => now(),
                    'invite_code' => $this->uniqueInviteCode(),
                ]);

                $defaultQuota = max(0, (int) Setting::get('default_quota', 500000));
                if ($defaultQuota > 0) {
                    $wallet->credit(
                        $user,
                        $defaultQuota,
                        'signup',
                        'oauth_registration',
                        null,
                        'OAuth 注册赠送余额',
                        null,
                        'signup:'.$user->id
                    );
                }

                return $user;
            });
        } elseif (! $user->status) {
            return response()->json(['message' => '账号已被禁用'], 403);
        }

        $user->forceFill([
            'email_verified_at' => $user->email_verified_at ?: now(),
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        $token = AuthToken::issue($user, 'web', 30);

        if ($request->expectsJson()) {
            return response()->json([
                'token' => $token,
                'user' => $user->toPublicArray(),
                'quota_per_usd' => Setting::quotaPerUsd(),
            ]);
        }

        return redirect()->away(url('/console/#/login?token='.urlencode($token)));
    }

    private function callbackUrl(string $provider): string
    {
        return url('/api/auth/oauth/'.$provider.'/callback');
    }

    private function accessToken(string $provider, string $clientId, string $clientSecret, string $code): ?string
    {
        $config = self::PROVIDERS[$provider];
        $body = [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $this->callbackUrl($provider),
            'grant_type' => 'authorization_code',
        ];

        $ch = curl_init($config['token']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($body),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        $json = json_decode((string) $raw, true);

        return is_array($json) ? ($json['access_token'] ?? null) : null;
    }

    private function profile(string $provider, string $token): ?array
    {
        if ($provider === 'github') {
            $user = $this->getJson(self::PROVIDERS['github']['user'], $token);
            if (! is_array($user)) {
                return null;
            }

            $email = $user['email'] ?? null;
            if (! $email) {
                $emails = $this->getJson(self::PROVIDERS['github']['emails'], $token);
                if (is_array($emails)) {
                    foreach ($emails as $item) {
                        if (is_array($item) && ! empty($item['primary']) && ! empty($item['email'])) {
                            $email = $item['email'];
                            break;
                        }
                    }
                }
            }

            return [
                'email' => $email,
                'name' => $user['name'] ?? $user['login'] ?? 'github_user',
            ];
        }

        $user = $this->getJson(self::PROVIDERS['google']['user'], $token);

        return is_array($user) ? [
            'email' => $user['email'] ?? null,
            'name' => $user['name'] ?? 'google_user',
        ] : null;
    }

    private function getJson(string $url, string $token): mixed
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Accept: application/json', 'User-Agent: ZZ-Relay'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        return json_decode((string) $raw, true);
    }

    private function uniqueUsername(string $source): string
    {
        $base = preg_replace('/[^A-Za-z0-9_\-]/', '_', $source) ?: 'oauth_user';
        $base = substr($base, 0, 20);
        $name = $base;
        $i = 1;

        while (User::query()->where('username', $name)->exists()) {
            $name = $base.'_'.(++$i);
        }

        return $name;
    }

    private function uniqueInviteCode(): string
    {
        do {
            $code = Str::upper(Str::random(8));
        } while (User::query()->where('invite_code', $code)->exists());

        return $code;
    }
}
