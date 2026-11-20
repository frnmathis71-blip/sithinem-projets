<?php

namespace App\Http\Controllers;

use App\Exceptions\SumUpException;
use App\Models\Order;
use App\Services\PaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/** The customer's side of an online payment, and SumUp's webhook. */
class PaymentController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    /** "Payer maintenant": back to SumUp, on the checkout still open when there is one. */
    public function pay(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeCustomer($request, $order);
        try {
            return redirect()->away($this->payments->checkoutUrl($order));
        } catch (ValidationException $exception) {
            return redirect()->to($this->orderPage($order))->withErrors($exception->errors());
        }
    }

    /**
     * Where SumUp sends the customer back. The redirection proves nothing: the page says the payment is being checked,
     * then shows the status read from SumUp by the server.
     */
    public function return(Request $request, Order $order): View
    {
        $this->authorizeCustomer($request, $order);
        $this->payments->syncOrder($order, 0);

        return view('restaurant.payment-return', ['order' => $order->refresh(), 'state' => $this->state($order), 'orderUrl' => $this->orderPage($order)]);
    }

    /** Polled by the return page until the payment is settled. */
    public function status(Request $request, Order $order): JsonResponse
    {
        $this->authorizeCustomer($request, $order);
        $this->payments->syncOrder($order);

        return response()->json(['state' => $this->state($order->refresh()), 'url' => $this->orderPage($order)])->header('Cache-Control', 'no-store');
    }

    /**
     * SumUp's CHECKOUT_STATUS_CHANGED notification. Only the checkout id is used: the status is read back from SumUp.
     * Answered 2xx once handled (or when the checkout is not ours); 503 when SumUp could not be read, so it retries.
     */
    public function webhook(Request $request): Response
    {
        $id = $request->input('id');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) {
            return response()->noContent();
        }
        try {
            $this->payments->handleWebhook($id);
        } catch (SumUpException $exception) {
            report($exception);

            return response('', 503);
        }

        return response()->noContent();
    }

    /** paid, pending, failed (the customer may try again) or cancelled. */
    private function state(Order $order): string
    {
        return match (true) {
            $order->paid_at !== null && $order->payment_method === 'online' && $order->status !== 'cancelled' => 'paid',
            $order->status === 'cancelled' => 'cancelled',
            $order->status !== 'awaiting_payment' => 'paid',
            $order->payments()->latest('id')->value('status') === 'pending' => 'pending',
            default => 'failed',
        };
    }

    /** The account that placed the order, or the browser session of a guest. */
    private function authorizeCustomer(Request $request, Order $order): void
    {
        $owner = $order->user_id !== null && $order->user_id === $request->user()?->id;
        $guest = $order->isGuest() && in_array($order->id, array_map('intval', (array) $request->session()->get('guest_orders', [])), true);
        abort_unless($owner || $guest, 404);
    }

    private function orderPage(Order $order): string
    {
        return $order->isGuest() ? route('orders.confirmation', $order) : route('orders.show', $order);
    }
}
