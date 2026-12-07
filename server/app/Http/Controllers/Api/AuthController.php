<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AuthToken;
use App\Models\InvoiceRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\InviteService;
use App\Services\MailConfigService;
use App\Services\SubscriptionService;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('username', $data['username'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => '用户名或密码错误'], 401);
        }

        if (! $user->status) {
            return response()->json(['message' => '账号已被禁用'], 403);
        }

        if (! $user->isAdmin()
            && (string) Setting::get('email_verification_required', '0') === '1'
            && $user->email
            && ! $user->email_verified_at) {
            return response()->json(['message' => '请先完成邮箱验证后再登录'], 403);
        }

        $token = AuthToken::issue($user, 'web', 30);

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        return response()->json([
            'token' => $token,
            'user' => $user->toPublicArray(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
            'pricing_mode' => (string) Setting::get('pricing_mode', 'USER'),
            'site_interaction' => $this->siteInteraction(),
        ]);
    }

    public function register(Request $request, WalletService $wallet): JsonResponse
    {
        if ((string) Setting::get('registration_enabled', '1') !== '1') {
            return response()->json(['message' => '当前站点已关闭注册'], 403);
        }

        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:24', 'regex:/^[A-Za-z0-9_\-]+$/', 'unique:users,username'],
            'password' => ['required', 'string', 'min:6', 'max:64'],
            'email' => ['nullable', 'email', 'max:120', 'unique:users,email'],
            'invite_code' => ['nullable', 'string', 'max:12'],
        ]);

        $inviter = null;

        if (! empty($data['invite_code'])) {
            $inviter = User::query()->where('invite_code', strtoupper($data['invite_code']))->first();
        }

        $verification = Str::random(48);

        $user = DB::transaction(function () use ($data, $inviter, $verification, $wallet) {
            $user = User::query()->create([
                'username' => $data['username'],
                'email' => $data['email'] ?? null,
                'password' => $data['password'],
                'role' => 'user',
                'group' => 'default',
                'quota' => 0,
                'status' => true,
                'invite_code' => InviteService::uniqueCode(),
                'invited_by' => $inviter?->id,
                'email_verification_token' => ! empty($data['email']) ? hash('sha256', $verification) : null,
            ]);

            $defaultQuota = max(0, (int) Setting::get('default_quota', 500000));
            if ($defaultQuota > 0) {
                $wallet->credit(
                    $user,
                    $defaultQuota,
                    'signup',
                    'registration',
                    null,
                    '注册赠送余额',
                    null,
                    'signup:'.$user->id
                );
            }

            return $user;
        });

        try {
            InviteService::grant($user, $inviter);
            $user->refresh();
        } catch (\Throwable $e) {
            Log::error('invite reward failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }

        if ($user->email) {
            $this->sendVerificationMail($user, $verification);
        }

        $token = AuthToken::issue($user, 'web', 30);

        return response()->json([
            'token' => $token,
            'user' => $user->toPublicArray(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
            'pricing_mode' => (string) Setting::get('pricing_mode', 'USER'),
            'site_interaction' => $this->siteInteraction(),
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user')->fresh();

        $announcementUnread = Announcement::visible()
            ->whereDoesntHave('reads', fn ($query) => $query->where('user_id', $user->id))
            ->count();
        $pendingInvoices = $user->isAdmin()
            ? InvoiceRequest::query()->where('status', 'pending')->count()
            : 0;

        return response()->json([
            'user' => $user->toPublicArray(),
            'quota_per_usd' => Setting::quotaPerUsd(),
            'quota_per_cny' => max(1, (int) Setting::get('payment_quota_per_cny', 70000)),
            'usd_cny_rate' => (float) Setting::get('payment_usd_rate', 7.2),
            'pricing_mode' => (string) Setting::get('pricing_mode', 'USER'),
            'site_name' => Setting::get('site_name', 'ZZ 中转站'),
            'announcement' => Setting::get('announcement', ''),
            'announcement_unread' => $announcementUnread,
            'pending_invoices' => $pendingInvoices,
            'site_interaction' => $this->siteInteraction(),
            'subscription' => app(SubscriptionService::class)->summary($user),
            'wallet' => [
                'balance' => (int) $user->quota,
                'points' => (int) $user->points,
                'plan_balance' => $user->tokenBalance(),
                'balance_cny' => round((int) $user->quota / max(1, (int) Setting::get('payment_quota_per_cny', 70000)), 2),
                'balance_usd' => round((int) $user->quota / max(1, Setting::quotaPerUsd()), 2),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $row = $request->attributes->get('auth_token_row');

        if ($row) {
            $row->delete();
        }

        return response()->json(['message' => '已退出登录']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'old_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:6', 'max:64'],
        ]);

        $user = $request->attributes->get('auth_user');

        if (! Hash::check($data['old_password'], $user->password)) {
            return response()->json(['message' => '原密码不正确'], 422);
        }

        $user->forceFill(['password' => $data['new_password']])->save();

        return response()->json(['message' => '密码已更新']);
    }

    public function updateBillingPriority(Request $request): JsonResponse
    {
        $data = $request->validate([
            'billing_priority' => ['nullable', 'in:balance,points,token,quota'],
            'billing_order' => ['nullable', 'array', 'size:3'],
            'billing_order.*' => ['required', 'string', 'distinct', 'in:plan,balance,points'],
        ]);

        $user = $request->attributes->get('auth_user');
        $order = $this->normalizeBillingOrder($data);

        if (! $order) {
            return response()->json(['message' => '请提交套餐余额、账户余额、额度三项的完整顺序'], 422);
        }

        $user->forceFill([
            'billing_order' => implode(',', $order),
            // 保留旧字段，供尚未升级的客户端和旧接口读取。
            'billing_priority' => $order[0] === 'points' ? 'points' : 'balance',
        ])->save();

        return response()->json([
            'message' => '扣费顺序已更新',
            'user' => $user->fresh()->toPublicArray(),
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'virtual_keyboard_enabled' => ['sometimes', 'boolean'],
            'gesture_enabled' => ['sometimes', 'boolean'],
            'gesture_cursor_speed' => ['sometimes', 'integer', 'between:1,10'],
        ]);

        $user = $request->attributes->get('auth_user');
        $updates = [];

        if ($request->has('virtual_keyboard_enabled')) {
            $updates['virtual_keyboard_enabled'] = $request->boolean('virtual_keyboard_enabled');
        }
        if ($request->has('gesture_enabled')) {
            $updates['gesture_enabled'] = $request->boolean('gesture_enabled');
        }
        if ($request->has('gesture_cursor_speed')) {
            $updates['gesture_cursor_speed'] = (int) $data['gesture_cursor_speed'];
        }

        if (! $updates) {
            return response()->json(['message' => '请提交要修改的交互偏好'], 422);
        }

        $user->forceFill($updates)->save();

        return response()->json([
            'message' => '交互偏好已更新',
            'user' => $user->fresh()->toPublicArray(),
        ]);
    }

    /**
     * @return array<string, bool>
     */
    private function siteInteraction(): array
    {
        return [
            'virtual_keyboard_enabled' => (string) Setting::get('virtual_keyboard_enabled', '0') === '1',
            'gesture_enabled' => (string) Setting::get('gesture_enabled', '1') === '1',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function normalizeBillingOrder(array $data): array
    {
        $allowed = ['plan', 'balance', 'points'];
        $order = $data['billing_order'] ?? null;

        if (is_array($order) && count($order) === 3) {
            $order = array_values(array_unique(array_filter($order, fn ($item) => in_array($item, $allowed, true))));
            if (count($order) === 3) {
                return $order;
            }
        }

        $legacy = (string) ($data['billing_priority'] ?? '');
        if ($legacy === 'points') {
            return ['points', 'plan', 'balance'];
        }
        if (in_array($legacy, ['balance', 'token', 'quota'], true)) {
            return ['plan', 'balance', 'points'];
        }

        return [];
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:120'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if ($user) {
            $token = Str::random(48);
            $user->forceFill([
                'password_reset_token' => hash('sha256', $token),
                'password_reset_expires_at' => now()->addMinutes(30),
            ])->save();

            $link = url('/console/#/reset-password?email='.urlencode($user->email).'&token='.$token);
            $this->sendMail($user->email, '重置密码', "请在 30 分钟内打开以下链接重置密码：\n\n{$link}\n\n如果不是你本人操作，请忽略这封邮件。");
        }

        return response()->json(['message' => '如果该邮箱已注册，重置链接已发送，请检查邮箱（本地开发会写入 storage/logs/laravel.log）']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6', 'max:64'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if (! $user
            || ! $user->password_reset_token
            || ! hash_equals($user->password_reset_token, hash('sha256', $data['token']))
            || ! $user->password_reset_expires_at
            || $user->password_reset_expires_at->isPast()) {
            return response()->json(['message' => '重置链接无效或已过期'], 422);
        }

        $user->forceFill([
            'password' => $data['password'],
            'password_reset_token' => null,
            'password_reset_expires_at' => null,
        ])->save();

        AuthToken::query()->where('user_id', $user->id)->delete();

        return response()->json(['message' => '密码已重置，请重新登录']);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $token = (string) $request->query('token', '');
        $email = (string) $request->query('email', '');

        if ($token === '' || $email === '') {
            return response()->json(['message' => '验证链接不完整'], 422);
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! $user->email_verification_token || ! hash_equals($user->email_verification_token, hash('sha256', $token))) {
            return response()->json(['message' => '验证链接无效或已使用'], 422);
        }

        $user->forceFill([
            'email_verified_at' => now(),
            'email_verification_token' => null,
        ])->save();

        return response()->json(['message' => '邮箱已验证，可以正常登录']);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        if (! $user || ! $user->email) {
            return response()->json(['message' => '当前账号没有绑定邮箱'], 422);
        }

        if ($user->email_verified_at) {
            return response()->json(['message' => '邮箱已经验证过了'], 200);
        }

        $token = Str::random(48);
        $user->forceFill(['email_verification_token' => hash('sha256', $token)])->save();
        $this->sendVerificationMail($user, $token);

        return response()->json(['message' => '验证邮件已重新发送']);
    }

    private function sendVerificationMail(User $user, string $token): void
    {
        $link = url('/api/auth/verify-email?email='.urlencode((string) $user->email).'&token='.$token);
        $this->sendMail($user->email, '验证邮箱', "请打开以下链接验证邮箱：\n\n{$link}");
    }

    private function sendMail(?string $email, string $subject, string $text): void
    {
        if (! $email) {
            return;
        }

        try {
            MailConfigService::apply();
            Mail::raw($text, function ($message) use ($email, $subject) {
                $message->to($email)->subject($subject);
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
