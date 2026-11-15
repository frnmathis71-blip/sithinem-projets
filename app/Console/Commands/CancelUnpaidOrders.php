<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

class CancelUnpaidOrders extends Command
{
    protected $signature = 'restaurant:cancel-unpaid-orders';

    protected $description = 'Cancel former online-payment orders still awaiting their payment, freeing their slot';

    public function handle(OrderService $orders): int
    {
        $limit = now()->subMinutes(40);
        foreach (Order::query()->where('status', 'awaiting_payment')->whereNull('paid_at')->where('created_at', '<', $limit)->get() as $order) {
            $orders->cancelUnpaid($order);
        }

        return self::SUCCESS;
    }
}
