<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Setting;
use App\Services\BalanceAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BalanceController extends Controller
{
    public function __construct(private readonly BalanceAlertService $balances)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->balances->summary(),
            'settings' => $this->balances->settings(),
        ]);
    }

    public function refresh(): JsonResponse
    {
        return response()->json([
            'data' => $this->balances->refreshAll(),
        ]);
    }

    public function updateChannel(Request $request, Channel $channel): JsonResponse
    {
        $data = $request->validate([
            'balance' => ['nullable', 'numeric', 'min:0'],
            'balance_currency' => ['nullable', 'string', 'max:8'],
            'balance_expires_at' => ['nullable', 'date'],
        ]);

        if (array_key_exists('balance', $data)) {
            $data['balance_updated_at'] = now();
            $data['balance_source'] = 'manual';
            $data['balance_error'] = null;
        }

        $channel->update($data);

        return response()->json([
            'message' => '渠道余额已更新',
            'data' => $channel->fresh()->toAdminArray(),
            'summary' => $this->balances->summary(),
        ]);
    }

    public function checkAlerts(): JsonResponse
    {
        $result = $this->balances->check(true);

        return response()->json([
            'data' => $result,
            'summary' => $this->balances->summary(),
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => $this->balances->settings()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'threshold' => ['required', 'numeric', 'min:0', 'max:100000000'],
            'warning_days' => ['required', 'integer', 'min:0', 'max:365'],
            'emails' => ['nullable', 'string', 'max:1000'],
        ]);

        $emails = preg_split('/[,，;\s]+/u', (string) ($data['emails'] ?? '')) ?: [];
        $emails = array_values(array_filter(array_map('trim', $emails), fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));

        if (! empty($data['enabled']) && $emails === []) {
            return response()->json(['message' => '启用预警前请填写至少一个有效的收件邮箱'], 422);
        }

        Setting::set('balance_alert_enabled', ! empty($data['enabled']) ? '1' : '0');
        Setting::set('balance_alert_threshold', (string) $data['threshold']);
        Setting::set('balance_expiry_warning_days', (string) $data['warning_days']);
        Setting::set('balance_alert_emails', implode(',', $emails));

        return response()->json([
            'message' => 'API 余额预警设置已保存',
            'data' => $this->balances->settings(),
        ]);
    }
}
