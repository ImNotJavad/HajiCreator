<?php

namespace App\Services;

use App\Models\CoinTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CoinEconomyService
{
    public const WHEEL_COST = 15;

    public const MAX_DAILY_SPINS = 20;

    /**
     * Rebalanced wheel odds matching Rust `haji-domain`:
     * Expected reward = (0*42 + 10*28 + 20*17 + 35*9 + 75*3 + 150*1) / 100 = 13.10 < 15.
     *
     * @var array<int, array{label: string, reward: int, weight: int}>
     */
    public const WHEEL_PRIZES = [
        ['label' => '۰ سکه (پوچ 😅)', 'reward' => 0, 'weight' => 42],
        ['label' => '+۱۰ سکه ✨', 'reward' => 10, 'weight' => 28],
        ['label' => '+۲۰ سکه 🎉', 'reward' => 20, 'weight' => 17],
        ['label' => '+۳۵ سکه 🔥', 'reward' => 35, 'weight' => 9],
        ['label' => '+۷۵ سکه 💎', 'reward' => 75, 'weight' => 3],
        ['label' => '+۱۵۰ سکه جک‌پات 👑', 'reward' => 150, 'weight' => 1],
    ];

    public function credit(User $user, int $amount, string $type, string $description, array $meta = []): CoinTransaction
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('مبلغ افزایش سکه باید مثبت باشد.');
        }

        return DB::transaction(function () use ($user, $amount, $type, $description, $meta): CoinTransaction {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $locked->coins += $amount;
            $locked->save();
            $user->coins = $locked->coins;

            return CoinTransaction::query()->create([
                'user_id' => $locked->id,
                'amount' => $amount,
                'balance_after' => $locked->coins,
                'type' => $type,
                'description' => $description,
                'meta' => $meta,
                'created_at' => now(),
            ]);
        });
    }

    public function debit(User $user, int $amount, string $type, string $description, array $meta = []): bool
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('مبلغ کسر سکه نمی‌تواند منفی باشد.');
        }
        if ($amount === 0) {
            return true;
        }

        return DB::transaction(function () use ($user, $amount, $type, $description, $meta): bool {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->coins < $amount) {
                return false;
            }
            $locked->coins -= $amount;
            $locked->save();
            $user->coins = $locked->coins;

            CoinTransaction::query()->create([
                'user_id' => $locked->id,
                'amount' => -$amount,
                'balance_after' => $locked->coins,
                'type' => $type,
                'description' => $description,
                'meta' => $meta,
                'created_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * Atomically deduct up to `$amount` coins (clamped to current balance so balance never goes negative).
     * Returns actual deducted amount.
     */
    public function debitUpTo(User $user, int $amount, string $type, string $description, array $meta = []): int
    {
        if ($amount <= 0) {
            return 0;
        }

        return DB::transaction(function () use ($user, $amount, $type, $description, $meta): int {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            $actual = min($amount, max(0, (int) $locked->coins));
            if ($actual <= 0) {
                return 0;
            }
            $locked->coins -= $actual;
            $locked->save();
            $user->coins = $locked->coins;

            CoinTransaction::query()->create([
                'user_id' => $locked->id,
                'amount' => -$actual,
                'balance_after' => $locked->coins,
                'type' => $type,
                'description' => $description,
                'meta' => $meta,
                'created_at' => now(),
            ]);

            return $actual;
        });
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function transfer(User $from, User $to, int $amount): array
    {
        if ($from->id === $to->id) {
            return ['ok' => false, 'message' => 'امکان انتقال سکه به خودتان وجود ندارد.'];
        }
        if ($amount <= 0) {
            return ['ok' => false, 'message' => 'تعداد سکه باید بیشتر از صفر باشد.'];
        }

        return DB::transaction(function () use ($from, $to, $amount): array {
            $ids = [$from->id, $to->id];
            sort($ids);
            $first = User::query()->lockForUpdate()->findOrFail($ids[0]);
            $second = User::query()->lockForUpdate()->findOrFail($ids[1]);

            $sender = $first->id === $from->id ? $first : $second;
            $receiver = $first->id === $to->id ? $first : $second;

            if ($sender->coins < $amount) {
                return ['ok' => false, 'message' => 'موجودی سکه شما کافی نیست.'];
            }

            $sender->coins -= $amount;
            $sender->save();

            $receiver->coins += $amount;
            $receiver->save();

            $now = now();
            CoinTransaction::query()->create([
                'user_id' => $sender->id,
                'amount' => -$amount,
                'balance_after' => $sender->coins,
                'type' => 'transfer_out',
                'description' => "انتقال سکه به {$receiver->name}",
                'meta' => ['to_user_id' => $receiver->id],
                'created_at' => $now,
            ]);
            CoinTransaction::query()->create([
                'user_id' => $receiver->id,
                'amount' => $amount,
                'balance_after' => $receiver->coins,
                'type' => 'transfer_in',
                'description' => "دریافت سکه از {$sender->name}",
                'meta' => ['from_user_id' => $sender->id],
                'created_at' => $now,
            ]);

            $from->coins = $sender->coins;

            return ['ok' => true, 'message' => "{$amount} سکه با موفقیت به {$receiver->name} منتقل شد."];
        });
    }

    /**
     * @return array{ok: bool, message: string, prize?: array{label: string, reward: int}, balance?: int}
     */
    public function spinWheel(User $user, int $cost = self::WHEEL_COST): array
    {
        $cost = max(1, $cost);

        return DB::transaction(function () use ($user, $cost): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            $todaySpins = CoinTransaction::query()
                ->where('user_id', $locked->id)
                ->where('type', 'wheel')
                ->where('created_at', '>=', now()->subDay())
                ->count();

            if ($todaySpins >= self::MAX_DAILY_SPINS) {
                return ['ok' => false, 'message' => 'سقف روزانهٔ چرخش گردونه ('.self::MAX_DAILY_SPINS.' بار در ۲۴ ساعت) تکمیل شده است.'];
            }

            if ($locked->coins < $cost) {
                return ['ok' => false, 'message' => "برای چرخش گردونه به حداقل {$cost} سکه نیاز دارید."];
            }

            $locked->coins -= $cost;
            $prize = $this->pickWeightedPrize();
            $locked->coins += $prize['reward'];
            $locked->save();
            $user->coins = $locked->coins;

            $net = $prize['reward'] - $cost;
            CoinTransaction::query()->create([
                'user_id' => $locked->id,
                'amount' => $net,
                'balance_after' => $locked->coins,
                'type' => 'wheel',
                'description' => "گردونه شانس: {$prize['label']} (هزینه {$cost})",
                'meta' => ['cost' => $cost, 'reward' => $prize['reward']],
                'created_at' => now(),
            ]);

            return [
                'ok' => true,
                'message' => "گردونه چرخید و برنده شدید: {$prize['label']}",
                'prize' => $prize,
                'balance' => $locked->coins,
            ];
        });
    }

    public function grantReferralReward(User $referrer, User $newUser, int $reward = 15): bool
    {
        if ($referrer->id === $newUser->id || $reward <= 0) {
            return false;
        }

        return DB::transaction(function () use ($referrer, $newUser, $reward): bool {
            $locked = User::query()->lockForUpdate()->findOrFail($referrer->id);

            $already = CoinTransaction::query()
                ->where('user_id', $locked->id)
                ->where('type', 'referral')
                ->where('meta->referred_user_id', $newUser->id)
                ->exists();

            if ($already) {
                return false;
            }

            $locked->coins += $reward;
            $locked->save();
            $referrer->coins = $locked->coins;

            CoinTransaction::query()->create([
                'user_id' => $locked->id,
                'amount' => $reward,
                'balance_after' => $locked->coins,
                'type' => 'referral',
                'description' => "پاداش معرفی {$newUser->name}",
                'meta' => ['referred_user_id' => $newUser->id],
                'created_at' => now(),
            ]);

            return true;
        });
    }

    /**
     * @return array{label: string, reward: int, weight: int}
     */
    private function pickWeightedPrize(): array
    {
        $total = array_sum(array_column(self::WHEEL_PRIZES, 'weight'));
        $roll = random_int(1, $total);
        $acc = 0;
        foreach (self::WHEEL_PRIZES as $p) {
            $acc += $p['weight'];
            if ($roll <= $acc) {
                return $p;
            }
        }

        return self::WHEEL_PRIZES[0];
    }
}
