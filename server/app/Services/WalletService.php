<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class WalletService
{
    public function credit(
        User $user,
        int $amount,
        string $type,
        string $source,
        ?int $sourceId = null,
        ?string $remark = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
        ?string $currency = null
    ): ?WalletTransaction {
        if ($amount < 0) {
            throw new \InvalidArgumentException('入账金额不能为负数');
        }

        return $this->record($user, $amount, $type, $source, $sourceId, $remark, $operatorId, $idempotencyKey, $metadata, $currency);
    }

    public function debit(
        User $user,
        int $amount,
        string $type,
        string $source,
        ?int $sourceId = null,
        ?string $remark = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
        ?string $currency = null
    ): ?WalletTransaction {
        if ($amount < 0) {
            throw new \InvalidArgumentException('扣减金额不能为负数');
        }

        return $this->record($user, -1 * $amount, $type, $source, $sourceId, $remark, $operatorId, $idempotencyKey, $metadata, $currency);
    }

    public function adjust(
        User $user,
        int $delta,
        string $source = 'admin',
        ?string $remark = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
        ?string $currency = null
    ): ?WalletTransaction {
        return $this->record($user, $delta, 'admin', $source, null, $remark, $operatorId, $idempotencyKey, $metadata, $currency);
    }

    /**
     * 所有账户余额变动都从这里进出：锁定用户、校验余额、写变动前后值。
     * 传入幂等键时，同一业务事件重复回调只返回原流水，不会二次加减。
     */
    public function record(
        User $user,
        int $delta,
        string $type,
        string $source,
        ?int $sourceId = null,
        ?string $remark = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        array $metadata = [],
        ?string $currency = null
    ): ?WalletTransaction {
        if ($delta === 0) {
            return null;
        }

        return DB::transaction(function () use ($user, $delta, $type, $source, $sourceId, $remark, $operatorId, $idempotencyKey, $metadata, $currency) {
            $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey) {
                $existing = WalletTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ((int) $existing->user_id !== (int) $fresh->id) {
                        throw new \RuntimeException('幂等键已被其他用户占用');
                    }

                    return $existing;
                }
            }

            $before = (int) $fresh->quota;
            $after = $before + $delta;

            if ($after < 0) {
                throw new \InvalidArgumentException('账户余额不足');
            }

            $fresh->forceFill(['quota' => $after])->save();

            try {
                return WalletTransaction::query()->create([
                    'user_id' => $fresh->id,
                    'type' => $type,
                    'source' => $source,
                    'source_id' => $sourceId,
                    'amount' => $delta,
                    'balance_before' => $before,
                    'balance_after' => $after,
                    'currency' => $currency,
                    'remark' => $remark,
                    'operator_id' => $operatorId,
                    'idempotency_key' => $idempotencyKey,
                    'metadata' => $metadata ?: null,
                ]);
            } catch (QueryException $e) {
                // 并发下两个相同幂等键同时落库时，唯一索引只允许一个成功。
                if ($idempotencyKey) {
                    $existing = WalletTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                throw $e;
            }
        });
    }

    /**
     * 对账单：流水合计必须等于 users.quota。期初记录在迁移时已写入。
     *
     * @return array{ledger:int,balance:int,difference:int,ok:bool}
     */
    public function reconcile(User $user): array
    {
        $ledger = (int) WalletTransaction::query()->where('user_id', $user->id)->sum('amount');
        $balance = (int) $user->fresh()->quota;

        return [
            'ledger' => $ledger,
            'balance' => $balance,
            'difference' => $balance - $ledger,
            'ok' => $balance === $ledger,
        ];
    }
}
