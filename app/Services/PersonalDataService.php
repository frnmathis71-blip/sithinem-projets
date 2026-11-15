<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Right to erasure and storage limitation (GDPR art. 5 and 17).
 * Orders stay for the restaurant's accounts, so they lose the customer's details instead of being deleted.
 */
class PersonalDataService
{
    public const ERASED_NAME = 'Client anonymisé';

    /** Whether the customer still has an order the kitchen has to handle or a payment in progress. */
    public function hasPendingOrder(User $user): bool
    {
        return Order::query()->where('user_id', $user->id)->where('source', 'online')
            ->whereIn('status', [...Order::ACTIVE, 'awaiting_payment'])->exists();
    }

    /** Deletes the account, or anonymises it when orders or order history still point to it. */
    public function erase(User $user): void
    {
        DB::transaction(function () use ($user) {
            // Staff orders carry the phone customer's details, not the staff member's: only online orders are theirs.
            $this->anonymiseOrders(Order::query()->where('user_id', $user->id)->where('source', 'online'));
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $referenced = Order::query()->where('user_id', $user->id)->exists()
                || DB::table('order_status_histories')->where('user_id', $user->id)->exists();
            if (! $referenced) {
                $user->delete();

                return;
            }
            foreach (['passkeys', 'push_subscriptions', 'desktop_tokens'] as $table) {
                DB::table($table)->where('user_id', $user->id)->delete();
            }
            $user->forceFill([
                'name' => 'Compte supprimé', 'first_name' => null, 'email' => 'supprime-'.$user->id.'@invalid.invalid',
                'password' => Hash::make(Str::random(64)), 'role' => 'client', 'phone' => null, 'pending_phone' => null,
                'phone_verified_at' => null, 'email_verified_at' => null, 'remember_token' => null,
                'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null,
                'last_login_at' => null, 'anonymized_at' => now(),
            ])->save();
        });
    }

    /**
     * Removes customer details from old orders and erases customer accounts inactive for too long.
     *
     * @return array{orders: int, accounts: int}
     */
    public function purge(): array
    {
        $ordersBefore = now()->subMonths(max(1, (int) config('site.retention_orders_months')));
        $orders = $this->anonymiseOrders(Order::query()->where('created_at', '<', $ordersBefore)
            ->whereNotIn('status', [...Order::ACTIVE, 'awaiting_payment']));

        $accountsBefore = now()->subMonths(max(1, (int) config('site.retention_accounts_months')));
        $accounts = 0;
        User::query()->where('role', 'client')->whereNull('anonymized_at')
            ->where(fn (Builder $query) => $query->where('last_login_at', '<', $accountsBefore)
                ->orWhere(fn (Builder $query) => $query->whereNull('last_login_at')->where('created_at', '<', $accountsBefore)))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('orders')
                ->whereColumn('orders.user_id', 'users.id')->where('orders.created_at', '>=', $accountsBefore))
            ->get()->each(function (User $user) use (&$accounts) {
                $this->erase($user);
                $accounts++;
            });

        return ['orders' => $orders, 'accounts' => $accounts];
    }

    /** @param Builder<Order> $orders */
    private function anonymiseOrders(Builder $orders): int
    {
        return $orders->where('customer_name', '!=', self::ERASED_NAME)
            ->update(['customer_name' => self::ERASED_NAME, 'phone' => '', 'customer_message' => null, 'guest_token' => null]);
    }
}
