<?php

namespace App\Console\Commands;

use App\Exceptions\SumUpException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentSetting;
use App\Services\PaymentService;
use Illuminate\Console\Command;

class CancelUnpaidOrders extends Command
{
    protected $signature = 'restaurant:cancel-unpaid-orders';

    protected $description = 'Check pending SumUp payments, then cancel the online orders not paid in time, freeing their slot';

    public function handle(PaymentService $payments): int
    {
        // Safety net when a webhook is lost: pending checkouts are read back every two minutes for three hours.
        Payment::query()->where('status', 'pending')->whereNotNull('sumup_checkout_id')->where('created_at', '>', now()->subHours(3))
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subMinutes(2)))
            ->orderBy('id')->limit(50)->get()->each(function (Payment $payment) use ($payments) {
                try {
                    $payments->sync($payment);
                } catch (SumUpException $exception) {
                    report($exception);
                }
            });

        $limit = now()->subMinutes(max(1, PaymentSetting::current()->payment_timeout_minutes));
        foreach (Order::query()->where('status', 'awaiting_payment')->whereNull('paid_at')->where('created_at', '<', $limit)->get() as $order) {
            $payments->expire($order);
        }

        return self::SUCCESS;
    }
}
