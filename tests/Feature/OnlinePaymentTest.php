<?php

use App\Mail\OrderConfirmed;
use App\Mail\PaymentAlert;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\TimeSlot;
use App\Models\User;
use App\Services\OrderPrintingService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SlotService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A fake SumUp API keeping its checkouts in memory. Like SumUp's test accounts, a payment of 11,00 € fails.
 */
class FakeSumUp
{
    /** @var array<string, array<string, mixed>> */
    public array $checkouts = [];

    /** @var list<array{transaction: string, amount: float}> */
    public array $refunds = [];

    public int $created = 0;

    public bool $down = false;

    public bool $unauthorized = false;

    public function handle(HttpRequest $request): mixed
    {
        if ($this->unauthorized) {
            return Http::response(['error_code' => 'INVALID_ACCESS_TOKEN'], 401);
        }
        if ($this->down) {
            return Http::response(['message' => 'unavailable'], 500);
        }
        $path = parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'POST' && $path === '/v0.1/checkouts') {
            $id = 'chk_'.(++$this->created);
            $this->checkouts[$id] = ['id' => $id, 'status' => 'PENDING', 'amount' => $request['amount'], 'currency' => $request['currency'],
                'checkout_reference' => $request['checkout_reference'], 'merchant_code' => $request['merchant_code'],
                'hosted_checkout_url' => 'https://checkout.sumup.com/pay/'.$id, 'valid_until' => $request['valid_until'] ?? null, 'transactions' => [],
                'redirect_url' => $request['redirect_url'], 'return_url' => $request['return_url'] ?? null];

            return Http::response($this->checkouts[$id], 201);
        }
        if (preg_match('#^/v0\.1/checkouts/(.+)$#', (string) $path, $match)) {
            if (! isset($this->checkouts[$match[1]])) {
                return Http::response(['error_code' => 'NOT_FOUND'], 404);
            }
            if ($request->method() === 'DELETE') {
                $this->checkouts[$match[1]]['status'] = 'EXPIRED';
            }

            return Http::response($this->checkouts[$match[1]]);
        }
        if ($request->method() === 'POST' && preg_match('#^/v0\.1/me/refund/(.+)$#', (string) $path, $match)) {
            $this->refunds[] = ['transaction' => $match[1], 'amount' => $request['amount']];

            return Http::response(null, 204);
        }
        if ($path === '/v0.1/me') {
            return Http::response(['merchant_profile' => ['merchant_code' => 'MTEST123']]);
        }

        return Http::response(null, 404);
    }

    /** The customer pays on SumUp's page (fails at 11,00 €, as on SumUp's test accounts). */
    public function pay(string $id, ?float $amount = null): void
    {
        $paid = $amount ?? (float) $this->checkouts[$id]['amount'];
        $failed = abs($paid - 11.0) < 0.001;
        $this->checkouts[$id]['status'] = $failed ? 'FAILED' : 'PAID';
        $this->checkouts[$id]['amount'] = $paid;
        $this->checkouts[$id]['transactions'][] = ['id' => 'txn_'.$id, 'transaction_code' => 'TC'.strtoupper($id), 'status' => $failed ? 'FAILED' : 'SUCCESSFUL', 'amount' => $paid, 'card' => ['last_4_digits' => '0001']];
    }
}

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-18 15:00:00', 'UTC'));
    config(['services.phone_verification.enabled' => false, 'services.sumup.test' => ['api_key' => 'sup_sk_test_secret', 'merchant_code' => 'MTEST123'], 'services.sumup.live' => ['api_key' => null, 'merchant_code' => null]]);
    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => true, 'sumup_mode' => 'test', 'notification_emails' => 'gerant@exemple.fr', 'notify_success' => true, 'notify_failure' => true]);
    $this->sumup = new FakeSumUp;
    Http::fake(['*api.sumup.com/*' => fn (HttpRequest $request) => $this->sumup->handle($request)]);
    Mail::fake();
    $this->product = Product::query()->create(['name' => 'Nems', 'price' => 650, 'available' => true]);
    $this->slot = TimeSlot::query()->findOrFail(app(SlotService::class)->forDate('2026-09-18')[0]['id']);
    $this->cart = ['product:'.$this->product->id => 2];
    $this->admin = User::factory()->create(['role' => 'admin']);
    $this->order = fn (array $data = []) => ['slot_id' => $this->slot->id, 'first_name' => 'Marie', 'last_name' => 'Dupont', 'email' => 'marie@example.com', 'phone' => '06 12 34 56 78', 'idempotency_key' => (string) Str::uuid(), 'payment_method' => 'online', ...$data];
    $this->placeOnline = function (array $data = []) {
        $response = $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)($data));

        return [$response, Order::query()->latest('id')->firstOrFail()];
    };
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('an online order waits for its payment, out of the kitchen, and the customer goes to SumUp', function () {
    [$response, $order] = ($this->placeOnline)();
    $payment = Payment::query()->sole();
    $response->assertRedirect('https://checkout.sumup.com/pay/chk_1');
    expect($order->status)->toBe('awaiting_payment')->and($order->payment_method)->toBe('online')->and($order->paid_at)->toBeNull()
        ->and(DB::table('notification_outbox')->count())->toBe(0)
        ->and($payment->amount)->toBe(1300)->and($payment->status)->toBe('pending')->and($payment->mode)->toBe('test')
        ->and($payment->checkout_reference)->toBe($order->number.'-1')->and($payment->sumup_checkout_id)->toBe('chk_1');
    $sent = $this->sumup->checkouts['chk_1'];
    expect($sent['amount'])->toBe(13.0)->and($sent['currency'])->toBe('EUR')->and($sent['merchant_code'])->toBe('MTEST123')
        ->and($sent['redirect_url'])->toBe(route('orders.payment.return', $order));
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer sup_sk_test_secret') && $request['hosted_checkout'] === ['enabled' => true]);
    // The slot is held meanwhile.
    expect(app(SlotService::class)->forDate('2026-09-18')[0]['used'])->toBe(1300);
});

test('the amount always comes from the server, never from the browser', function () {
    [, $order] = ($this->placeOnline)(['amount' => 1, 'total' => 1]);
    expect(Payment::query()->sole()->amount)->toBe($order->total)->and($order->total)->toBe(1300);
});

test('a successful payment confirmed by the webhook sends the order to the kitchen, once even if the webhook comes twice', function () {
    [, $order] = ($this->placeOnline)();
    // The guest's confirmation e-mail waits for the payment.
    Mail::assertNotSent(OrderConfirmed::class);
    $this->sumup->pay('chk_1');
    // The webhook content is never trusted: only the id is used, the status is read from SumUp.
    $this->postJson('/api/payments/sumup', ['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_1', 'status' => 'FAILED'])->assertNoContent();
    $this->postJson('/api/payments/sumup', ['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => 'chk_1'])->assertNoContent();
    $order->refresh();
    $payment = Payment::query()->sole();
    expect($order->status)->toBe('received')->and($order->paid_amount)->toBe(1300)->and($order->paid_at)->not->toBeNull()
        ->and($payment->status)->toBe('paid')->and($payment->transaction_id)->toBe('txn_chk_1')->and($payment->transaction_code)->toBe('TCCHK_1')
        ->and(DB::table('notification_outbox')->where('order_id', $order->id)->count())->toBe(1)
        ->and(DB::table('order_status_histories')->where('order_id', $order->id)->where('to_status', 'received')->count())->toBe(1)
        // No card data kept.
        ->and(json_encode($payment->raw_last_response))->not->toContain('last_4_digits');
    Mail::assertSent(PaymentAlert::class, 1);
    Mail::assertSent(OrderConfirmed::class, fn (OrderConfirmed $mail) => $mail->hasTo('marie@example.com') && $mail->order->is($order));
    Mail::assertSent(OrderConfirmed::class, 1);
    Mail::assertSent(PaymentAlert::class, fn (PaymentAlert $mail) => $mail->event === 'confirmed' && $mail->hasTo('gerant@exemple.fr'));
});

test('the return page never confirms by itself: it shows the status read from SumUp', function () {
    [, $order] = ($this->placeOnline)();
    $this->get(route('orders.payment.return', $order))->assertOk()->assertSee('Paiement en cours de vérification');
    expect($order->fresh()->status)->toBe('awaiting_payment');
    $this->getJson(route('orders.payment.status', $order))->assertOk()->assertJson(['state' => 'pending']);
    $this->sumup->pay('chk_1');
    CarbonImmutable::setTestNow(now()->addSeconds(5));
    $this->getJson(route('orders.payment.status', $order))->assertOk()->assertJson(['state' => 'paid']);
    $this->get(route('orders.payment.return', $order))->assertOk()->assertSee('Paiement confirmé');
    expect($order->fresh()->status)->toBe('received');
    // Someone else cannot read it.
    $this->flushSession();
    $this->get(route('orders.payment.return', $order))->assertNotFound();
});

test('a failed payment (11 € on SumUp test accounts) keeps the order waiting and lets the customer try again', function () {
    $this->product->update(['price' => 550]);
    [, $order] = ($this->placeOnline)();
    expect($order->total)->toBe(1100);
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1'])->assertNoContent();
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1'])->assertNoContent();
    expect(Payment::query()->sole()->status)->toBe('failed')->and($order->fresh()->status)->toBe('awaiting_payment')
        ->and(DB::table('notification_outbox')->count())->toBe(0);
    Mail::assertSent(PaymentAlert::class, fn (PaymentAlert $mail) => $mail->event === 'failed');
    Mail::assertSent(PaymentAlert::class, 1);
    $this->get(route('orders.payment.return', $order))->assertOk()->assertSee('Le paiement n’a pas abouti')->assertSee('Réessayer le paiement');
    // Trying again opens a new checkout.
    $this->post(route('orders.pay', $order))->assertRedirect('https://checkout.sumup.com/pay/chk_2');
    expect(Payment::query()->count())->toBe(2)->and(Payment::query()->latest('id')->first()->checkout_reference)->toBe($order->number.'-2');
});

test('a double click on "pay" reuses the pending checkout instead of creating a second one', function () {
    [, $order] = ($this->placeOnline)();
    $this->post(route('orders.pay', $order))->assertRedirect('https://checkout.sumup.com/pay/chk_1');
    $this->post(route('orders.pay', $order))->assertRedirect('https://checkout.sumup.com/pay/chk_1');
    expect($this->sumup->created)->toBe(1)->and(Payment::query()->count())->toBe(1);
    // Posting the same checkout form twice keeps one order too.
    $data = ($this->order)();
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), $data);
    expect(Order::query()->count())->toBe(2);
});

test('an order not paid in time is cancelled, its checkout closed and its slot freed', function () {
    [, $order] = ($this->placeOnline)();
    CarbonImmutable::setTestNow(now()->addMinutes(14));
    $this->artisan('restaurant:cancel-unpaid-orders')->assertSuccessful();
    expect($order->fresh()->status)->toBe('awaiting_payment');
    CarbonImmutable::setTestNow(now()->addMinutes(2));
    $this->artisan('restaurant:cancel-unpaid-orders')->assertSuccessful();
    expect($order->fresh()->status)->toBe('cancelled')->and(Payment::query()->sole()->status)->toBe('expired')
        ->and($this->sumup->checkouts['chk_1']['status'])->toBe('EXPIRED')
        ->and(app(SlotService::class)->forDate('2026-09-18')[0]['used'])->toBe(0);
    $this->post(route('orders.pay', $order))->assertSessionHasErrors('payment');
});

test('the expiry job reads SumUp first: a payment that just arrived is kept', function () {
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1');
    CarbonImmutable::setTestNow(now()->addMinutes(20));
    $this->artisan('restaurant:cancel-unpaid-orders')->assertSuccessful();
    expect($order->fresh()->status)->toBe('received');
});

test('a payment arriving after the order was cancelled is refunded automatically', function () {
    [, $order] = ($this->placeOnline)();
    $this->sumup->down = true;
    CarbonImmutable::setTestNow(now()->addMinutes(20));
    $this->artisan('restaurant:cancel-unpaid-orders')->assertSuccessful();
    expect($order->fresh()->status)->toBe('cancelled');
    $this->sumup->down = false;
    $this->sumup->checkouts['chk_1']['status'] = 'PENDING';
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1'])->assertNoContent();
    expect($order->fresh()->status)->toBe('cancelled')->and($order->fresh()->paid_amount)->toBe(0)
        ->and($this->sumup->refunds)->toBe([['transaction' => 'txn_chk_1', 'amount' => 13.0]])
        ->and(PaymentRefund::query()->sole()->status)->toBe('done');
    Mail::assertSent(PaymentAlert::class, fn (PaymentAlert $mail) => $mail->event === 'late');
});

test('the webhook answers 503 when SumUp cannot be read, so that SumUp sends it again, and ignores unknown checkouts', function () {
    ($this->placeOnline)();
    $this->sumup->down = true;
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1'])->assertStatus(503);
    $this->postJson('/api/payments/sumup', ['id' => 'inconnu'])->assertNoContent();
    $this->postJson('/api/payments/sumup', ['id' => '../../me'])->assertNoContent();
});

test('online payment switched off: no card option, the message is shown and an online order is refused', function () {
    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => false, 'online_disabled_message' => 'Paiement en ligne en maintenance.']);
    $html = $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->assertSee('Paiement en ligne en maintenance.')->getContent();
    expect($html)->toMatch('/value="online"\s+disabled/')->toContain('images/cards/visa.svg')->toContain('images/cards/mastercard.svg')->toContain('images/cards/cb.svg');
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)())->assertSessionHasErrors(['payment_method' => 'Paiement en ligne en maintenance.']);
    expect(Order::query()->count())->toBe(0)->and($this->sumup->created)->toBe(0);
    // An order already waiting cannot open a new checkout either.
    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => true]);
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1', 11.0);
    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => false]);
    $this->post(route('orders.pay', $order))->assertSessionHasErrors(['payment' => 'Paiement en ligne en maintenance.']);
});

test('who may pay how', function () {
    $service = app(PaymentService::class);
    $verified = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    $unverified = User::factory()->create(['phone' => '+33612345679']);

    // Card for everyone; on site only with a verified phone.
    expect($service->allowedPaymentMethods($verified, '06 12 34 56 78'))->online->allowed->toBeTrue()->onsite->allowed->toBeTrue()
        ->and($service->allowedPaymentMethods($unverified)['onsite']['allowed'])->toBeFalse()
        ->and($service->allowedPaymentMethods($unverified)['online']['allowed'])->toBeTrue()
        ->and($service->allowedPaymentMethods(null)['onsite']['allowed'])->toBeFalse()
        ->and($service->allowedPaymentMethods(null)['online']['allowed'])->toBeTrue()
        // A verified account ordering for another number is not verified for that number.
        ->and($service->allowedPaymentMethods($verified, '06 99 99 99 99')['onsite']['allowed'])->toBeFalse()
        // A guest whose phone was verified by SMS (CheckoutPhoneVerificationController).
        ->and($service->allowedPaymentMethods(null, '06 12 34 56 78', now())['onsite']['allowed'])->toBeTrue();

    // The restaurant may stop requiring the verification.
    PaymentSetting::query()->whereKey(1)->update(['onsite_requires_verified_phone' => false]);
    expect($service->allowedPaymentMethods(null)['onsite']['allowed'])->toBeTrue();

    // No dead end: without card payment and without SMS verification, nobody could prove their number.
    PaymentSetting::query()->whereKey(1)->update(['onsite_requires_verified_phone' => true, 'online_enabled' => false]);
    expect($service->allowedPaymentMethods(null)['onsite']['allowed'])->toBeTrue()
        ->and($service->allowedPaymentMethods(null)['online']['allowed'])->toBeFalse();
    // With SMS verification on, an account verifies its number first.
    config(['services.phone_verification.enabled' => true]);
    expect($service->allowedPaymentMethods($unverified)['onsite']['allowed'])->toBeFalse()
        ->and($service->allowedPaymentMethods($verified)['onsite']['allowed'])->toBeTrue();

    // Missing credentials: online payment is not offered even when switched on.
    PaymentSetting::query()->whereKey(1)->update(['online_enabled' => true]);
    config(['services.sumup.test.api_key' => null]);
    expect($service->allowedPaymentMethods($verified)['online']['allowed'])->toBeFalse();
});

test('paying on site needs a verified phone, the card does not', function () {
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['payment_method' => 'onsite']))->assertSessionHasErrors('payment_method');
    expect(Order::query()->count())->toBe(0);
    $client = User::factory()->create(['phone' => '+33612345678', 'phone_verified_at' => now()]);
    expect($this->actingAs($client)->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->getContent())->toMatch('/value="onsite"\s+checked/');
    $this->actingAs($client)->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['payment_method' => 'onsite']))->assertSessionHasNoErrors();
    expect(Order::query()->sole()->status)->toBe('received');
    $other = User::factory()->create(['phone' => '+33612345679']);
    expect($this->actingAs($other)->withSession(['cart' => $this->cart])->get(route('cart'))->assertOk()->getContent())
        ->toMatch('/value="onsite"\s+disabled/')->toMatch('/value="online"\s+checked/');
});

test('cancelling an order paid online refunds the customer in full, and it cannot be restored', function () {
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1']);
    $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertOk()->assertSee('Le client sera remboursé de 13,00 €');
    $this->actingAs($this->admin)->patch(route('admin.orders.status', $order), ['status' => 'cancelled'])->assertSessionHasNoErrors();
    expect($this->sumup->refunds)->toBe([['transaction' => 'txn_chk_1', 'amount' => 13.0]])
        ->and(PaymentRefund::query()->sole())->status->toBe('done')->amount->toBe(1300)->user_id->toBe($this->admin->id)
        ->and($order->fresh()->paid_amount)->toBe(0);
    // Asking again does not refund twice.
    app(PaymentService::class)->refundCancelledOrder($order->fresh(), $this->admin);
    expect($this->sumup->refunds)->toHaveCount(1);
    expect(fn () => app(OrderService::class)->changeStatus($order, $this->admin, 'preparing'))->toThrow(ValidationException::class);
    expect(app(OrderPrintingService::class)->text($order->fresh()->load(['slot', 'items'])))->toContain('PAIEMENT EN LIGNE EFFECTUÉ : 13,00 EUR')->toContain('REMBOURSÉ : 13,00 EUR');
});

test('a failed refund is shown on the order and can be sent again', function () {
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1']);
    $this->sumup->down = true;
    app(OrderService::class)->changeStatus($order, $this->admin, 'cancelled');
    $refund = PaymentRefund::query()->sole();
    expect($refund->status)->toBe('failed');
    Mail::assertSent(PaymentAlert::class, fn (PaymentAlert $mail) => $mail->event === 'refund_failed');
    $this->actingAs($this->admin)->get(route('admin.orders.show', $order))->assertSee('Réessayer le remboursement');
    $this->sumup->down = false;
    $this->actingAs($this->admin)->post(route('admin.refunds.retry', $refund))->assertSessionHas('success', 'Remboursement effectué.');
    expect($refund->fresh()->status)->toBe('done')->and($this->sumup->refunds)->toHaveCount(1);
});

test('removing items refunds the difference; an added item is paid on site', function () {
    $rice = Product::query()->create(['name' => 'Riz', 'price' => 300, 'available' => true]);
    $tea = Product::query()->create(['name' => 'Thé', 'price' => 200, 'available' => true]);
    $this->cart = ['product:'.$this->product->id => 2, 'product:'.$rice->id => 1, 'product:'.$tea->id => 1];
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1']);
    expect($order->fresh())->total->toBe(1800)->paid_amount->toBe(1800);
    $printing = app(OrderPrintingService::class);

    // Rice removed: 3,00 € back on the card.
    app(OrderService::class)->removeItem($order, $this->admin, $order->items()->where('name', 'Riz')->value('id'));
    expect($this->sumup->refunds)->toBe([['transaction' => 'txn_chk_1', 'amount' => 3.0]])->and($order->fresh()->paid_amount)->toBe(1500);

    // Nems added: 6,50 € to pay on site, nothing charged online.
    app(OrderService::class)->addItem($order, $this->admin, 'product:'.$this->product->id, 1);
    expect($printing->text($order->fresh()->load(['slot', 'items'])))->toContain('PAIEMENT EN LIGNE EFFECTUÉ : 18,00 EUR')
        ->toContain('REMBOURSÉ : 3,00 EUR')->toContain('RESTE À RÉGLER SUR PLACE : 6,50 EUR');

    // Tea removed: still 4,50 € due on site, so no refund.
    app(OrderService::class)->removeItem($order, $this->admin, $order->items()->where('name', 'Thé')->value('id'));
    expect($this->sumup->refunds)->toHaveCount(1)
        ->and($printing->text($order->fresh()->load(['slot', 'items'])))->toContain('RESTE À RÉGLER SUR PLACE : 4,50 EUR');
});

test('tickets say how the order is paid or has to be paid', function () {
    $printing = app(OrderPrintingService::class);
    [, $online] = ($this->placeOnline)();
    expect($printing->text($online->load(['slot', 'items'])))->toContain('PAIEMENT EN LIGNE EN ATTENTE');
    $this->sumup->pay('chk_1');
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1']);
    expect($printing->text($online->fresh()->load(['slot', 'items'])))->toContain('PAIEMENT EN LIGNE EFFECTUÉ : 13,00 EUR')->not->toContain('RESTE');

    PaymentSetting::query()->whereKey(1)->update(['onsite_requires_verified_phone' => false]);
    $this->withSession(['cart' => $this->cart])->post(route('orders.store'), ($this->order)(['payment_method' => 'onsite']))->assertSessionHasNoErrors();
    $onsite = Order::query()->latest('id')->firstOrFail();
    expect($printing->text($onsite->load(['slot', 'items'])))->toContain('PAIEMENT SUR PLACE À EFFECTUER : 13,00 EUR');
    $onsite->update(['paid_at' => now(), 'paid_amount' => 1300]);
    expect($printing->text($onsite->fresh()->load(['slot', 'items'])))->toContain('PAIEMENT SUR PLACE EFFECTUÉ');
    $this->actingAs($this->admin)->get(route('admin.orders.ticket', $online))->assertOk()->assertSee('PAIEMENT EN LIGNE EFFECTUÉ : 13,00 €');
});

test('a mismatching paid amount is not accepted and is refunded', function () {
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1', 1.0);
    $this->postJson('/api/payments/sumup', ['id' => 'chk_1'])->assertNoContent();
    expect($order->fresh()->status)->toBe('awaiting_payment')->and($this->sumup->refunds)->toBe([['transaction' => 'txn_chk_1', 'amount' => 1.0]]);
});

test('the payment settings page shows the credentials state, never the key, and logs who changed what', function () {
    $this->actingAs($this->admin)->get(route('admin.payments'))->assertOk()->assertSee('Paramètres d’encaissement')
        ->assertSee('<span>Identifiants de test</span><span class="status-pill ok">configurés</span>', false)->assertSee('<span>Identifiants de production</span><span class="status-pill off">manquants</span>', false)
        ->assertDontSee('sup_sk_test_secret')->assertSee(route('payments.sumup.webhook'));
    $form = ['online_enabled' => '1', 'onsite_enabled' => '1', 'sumup_mode' => 'test', 'onsite_requires_verified_phone' => '1', 'payment_timeout_minutes' => 20,
        'online_disabled_message' => 'Bientôt de retour.', 'online_label' => 'Carte bancaire', 'online_description' => '', 'onsite_label' => 'Au comptoir', 'onsite_description' => 'Espèces ou carte',
        'notification_emails' => 'Gerant@Exemple.fr; compta@exemple.fr', 'notify_failure' => '1'];
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), $form)->assertSessionHasNoErrors();
    $settings = PaymentSetting::current();
    expect($settings->payment_timeout_minutes)->toBe(20)->and($settings->notify_success)->toBeFalse()->and($settings->online_label)->toBe('Carte bancaire')
        ->and($settings->notification_emails)->toBe('gerant@exemple.fr, compta@exemple.fr');
    $change = DB::table('payment_setting_changes')->where('field', 'payment_timeout_minutes')->sole();
    expect($change->old_value)->toBe('15')->and($change->new_value)->toBe('20')->and($change->user_id)->toBe($this->admin->id);
    $this->actingAs($this->admin)->get(route('admin.payments'))->assertSee('Délai de paiement (min)');
    // The customer sees the new labels.
    $this->flushSession();
    auth()->logout();
    $this->withSession(['cart' => $this->cart])->get(route('cart'))->assertSee('Carte bancaire')->assertSee('Au comptoir');
});

test('incoherent payment settings are refused', function () {
    $form = ['online_enabled' => '0', 'onsite_enabled' => '0', 'sumup_mode' => 'test', 'payment_timeout_minutes' => 15, 'online_disabled_message' => 'x', 'online_label' => 'a', 'onsite_label' => 'b'];
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), $form)->assertSessionHasErrors('onsite_enabled');
    // Production credentials missing: online payment cannot be switched on in that mode.
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), [...$form, 'online_enabled' => '1', 'sumup_mode' => 'live'])->assertSessionHasErrors('online_enabled');
    // Alerts without an address.
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), [...$form, 'onsite_enabled' => '1', 'notify_failure' => '1'])->assertSessionHasErrors('notification_emails');
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), [...$form, 'onsite_enabled' => '1', 'notification_emails' => 'pas-un-email'])->assertSessionHasErrors('notification_emails');
    expect(PaymentSetting::current()->online_enabled)->toBeTrue()->and(DB::table('payment_setting_changes')->count())->toBe(0);
    // The kill switch itself always works (on site stays on).
    $this->actingAs($this->admin)->patch(route('admin.payments.update'), [...$form, 'onsite_enabled' => '1'])->assertSessionHasNoErrors();
    expect(PaymentSetting::current()->online_enabled)->toBeFalse();
    $this->actingAs(User::factory()->create())->get(route('admin.payments'))->assertForbidden();
});

test('"Tester la connexion" and "Re-vérifier le statut"', function () {
    $this->actingAs($this->admin)->post(route('admin.payments.test'))->assertSessionHas('success', 'Mode Test : Connexion réussie : les identifiants sont acceptés par SumUp.');
    config(['services.sumup.test.merchant_code' => 'AUTRE']);
    $this->actingAs($this->admin)->post(route('admin.payments.test'))->assertSessionHas('error');
    config(['services.sumup.test.merchant_code' => 'MTEST123']);
    $this->sumup->unauthorized = true;
    $this->actingAs($this->admin)->post(route('admin.payments.test'))->assertSessionHas('error', 'Mode Test : SumUp refuse la clé API (erreur 401) : vérifiez les variables d’environnement et les droits de la clé.');
    $this->sumup->unauthorized = false;
    $this->flushSession();
    auth()->logout();
    [, $order] = ($this->placeOnline)();
    $this->sumup->pay('chk_1');
    $this->actingAs($this->admin)->get(route('admin.payments'))->assertSee($order->number.'-1')->assertSee('Re-vérifier le statut');
    $this->actingAs($this->admin)->post(route('admin.payments.recheck', Payment::query()->sole()))->assertSessionHas('success');
    expect($order->fresh()->status)->toBe('received');
});

test('a guest pays online and gets their confirmation page', function () {
    [, $order] = ($this->placeOnline)();
    $this->get(route('orders.confirmation', $order))->assertOk()->assertSee('Payer maintenant');
    $this->sumup->pay('chk_1');
    $this->get(route('orders.payment.return', $order))->assertOk()->assertSee('Paiement confirmé')->assertSee(route('orders.confirmation', $order));
    $this->get(route('orders.confirmation', $order))->assertOk()->assertSee('est enregistrée')->assertSee('Paiement en ligne effectué : 13,00 €');
});

test('SumUp calls are logged without the API key', function () {
    $logged = [];
    Log::shouldReceive('channel')->with('sumup')->andReturnSelf();
    Log::shouldReceive('info')->andReturnUsing(function (string $message, array $context) use (&$logged) {
        $logged[] = $message.json_encode($context);
    });
    Log::shouldReceive('warning', 'notice', 'error')->andReturnNull();
    ($this->placeOnline)();
    expect($logged)->not->toBeEmpty()->and(implode("\n", $logged))->toContain('POST /v0.1/checkouts')->not->toContain('sup_sk_test_secret');
});
