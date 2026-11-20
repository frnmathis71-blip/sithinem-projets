<?php

namespace App\Services;

use App\Exceptions\SumUpException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SumUp REST API (hosted checkout), and nothing else: no database, no business rule.
 * Amounts are in cents here as everywhere in the application; SumUp receives euros with two decimals.
 * Each call is logged in storage/logs/sumup.log without the API key nor card data.
 *
 * @phpstan-type Checkout array{id: string, status: string, amount: int, currency: string, checkout_reference: string|null,
 *     hosted_checkout_url: string|null, valid_until: CarbonImmutable|null, transaction_id: string|null, transaction_code: string|null,
 *     raw: array<string, mixed>}
 */
class SumUpService
{
    public const MODES = ['test', 'live'];

    public function configured(string $mode): bool
    {
        return filled(config("services.sumup.$mode.api_key")) && filled(config("services.sumup.$mode.merchant_code"));
    }

    /**
     * Creates a hosted checkout. $webhookUrl is SumUp's "return_url" (server to server), $redirectUrl the page the customer comes back to.
     *
     * @return Checkout
     */
    public function createCheckout(string $mode, string $reference, int $amount, string $description, string $redirectUrl, ?string $webhookUrl, ?CarbonImmutable $validUntil): array
    {
        $body = [
            'checkout_reference' => $reference,
            'amount' => round($amount / 100, 2),
            'currency' => 'EUR',
            'merchant_code' => (string) config("services.sumup.$mode.merchant_code"),
            'description' => mb_substr($description, 0, 255),
            'redirect_url' => $redirectUrl,
            'hosted_checkout' => ['enabled' => true],
        ];
        if ($webhookUrl !== null) {
            $body['return_url'] = $webhookUrl;
        }
        if ($validUntil !== null) {
            $body['valid_until'] = $validUntil->utc()->format('Y-m-d\TH:i:s\Z');
        }
        $checkout = $this->checkout($this->send($mode, 'post', '/v0.1/checkouts', $body));
        if ($checkout['hosted_checkout_url'] === null) {
            throw new SumUpException('SumUp n’a pas renvoyé de page de paiement.');
        }

        return $checkout;
    }

    /** @return Checkout */
    public function getCheckout(string $mode, string $checkoutId): array
    {
        return $this->checkout($this->send($mode, 'get', '/v0.1/checkouts/'.rawurlencode($checkoutId)));
    }

    /** Closes a checkout so it can no longer be paid. Already closed or paid: nothing to do. */
    public function deactivateCheckout(string $mode, string $checkoutId): void
    {
        $this->send($mode, 'delete', '/v0.1/checkouts/'.rawurlencode($checkoutId), allow: [404, 409]);
    }

    /** Refunds all or part of a successful transaction. */
    public function refund(string $mode, string $transactionId, int $amount): void
    {
        $this->send($mode, 'post', '/v0.1/me/refund/'.rawurlencode($transactionId), ['amount' => round($amount / 100, 2)]);
    }

    /**
     * Simple read with the stored credentials: confirms the key works and belongs to the configured merchant.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(string $mode): array
    {
        if (! $this->configured($mode)) {
            return ['ok' => false, 'message' => 'Identifiants '.($mode === 'live' ? 'de production' : 'de test').' manquants dans les variables d’environnement.'];
        }
        try {
            $profile = $this->send($mode, 'get', '/v0.1/me')->json();
        } catch (SumUpException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }
        $code = data_get($profile, 'merchant_profile.merchant_code');
        if (is_string($code) && strcasecmp($code, (string) config("services.sumup.$mode.merchant_code")) !== 0) {
            return ['ok' => false, 'message' => 'La clé API fonctionne, mais elle appartient à un autre compte marchand que le merchant code configuré.'];
        }

        return ['ok' => true, 'message' => 'Connexion réussie : les identifiants sont acceptés par SumUp.'];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<int>  $allow  error statuses that are not failures for this call
     */
    private function send(string $mode, string $method, string $path, array $body = [], array $allow = []): Response
    {
        if (! in_array($mode, self::MODES, true) || ! $this->configured($mode)) {
            throw new SumUpException('Le paiement en ligne n’est pas configuré sur le serveur.');
        }
        $started = microtime(true);
        try {
            $response = $this->client($mode)->send(strtoupper($method), ltrim($path, '/'), $method === 'get' || $method === 'delete' ? [] : ['json' => $body]);
        } catch (ConnectionException) {
            Log::channel('sumup')->warning('SumUp '.strtoupper($method).' '.$this->loggedPath($path).' unreachable', ['mode' => $mode]);

            throw new SumUpException('SumUp ne répond pas. Réessayez dans un instant.');
        }
        Log::channel('sumup')->info('SumUp '.strtoupper($method).' '.$this->loggedPath($path), [
            'mode' => $mode, 'http' => $response->status(), 'ms' => (int) ((microtime(true) - $started) * 1000),
            'reference' => $body['checkout_reference'] ?? null, 'checkout' => $response->json('id'), 'status' => $response->json('status'),
            'error' => $response->successful() ? null : ($response->json('error_code') ?? $response->json('0.error_code')),
        ]);
        if ($response->successful() || in_array($response->status(), $allow, true)) {
            return $response;
        }

        throw new SumUpException(match (true) {
            in_array($response->status(), [401, 403], true) => 'SumUp refuse la clé API (erreur '.$response->status().') : vérifiez les variables d’environnement et les droits de la clé.',
            $response->status() === 404 => 'Paiement introuvable chez SumUp.',
            $response->status() === 409 => 'SumUp signale un paiement déjà existant pour cette référence.',
            default => 'SumUp a répondu par une erreur '.$response->status().'.',
        });
    }

    private function client(string $mode): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.sumup.base_url'), '/').'/')
            ->withToken((string) config("services.sumup.$mode.api_key"))
            ->acceptJson()->asJson()->timeout(10)->connectTimeout(5);
    }

    /** Checkout ids may appear in paths: kept, they are not secret. Refund paths keep only their shape. */
    private function loggedPath(string $path): string
    {
        return preg_replace('#^/v0\.1/me/refund/.+$#', '/v0.1/me/refund/{transaction}', $path) ?? $path;
    }

    /** @return Checkout */
    private function checkout(Response $response): array
    {
        $data = (array) $response->json();
        if (! is_string($data['id'] ?? null) || ! is_string($data['status'] ?? null)) {
            throw new SumUpException('Réponse inattendue de SumUp.');
        }
        $transactions = array_values(array_filter((array) ($data['transactions'] ?? []), 'is_array'));
        $transaction = collect($transactions)->firstWhere('status', 'SUCCESSFUL') ?? ($transactions[0] ?? null);
        $validUntil = is_string($data['valid_until'] ?? null) ? CarbonImmutable::parse($data['valid_until'])->utc() : null;

        return [
            'id' => $data['id'],
            'status' => strtoupper($data['status']),
            'amount' => (int) round(((float) ($data['amount'] ?? 0)) * 100),
            'currency' => strtoupper((string) ($data['currency'] ?? 'EUR')),
            'checkout_reference' => is_string($data['checkout_reference'] ?? null) ? $data['checkout_reference'] : null,
            'hosted_checkout_url' => is_string($data['hosted_checkout_url'] ?? null) ? $data['hosted_checkout_url'] : null,
            'valid_until' => $validUntil,
            'transaction_id' => is_string($transaction['id'] ?? null) ? $transaction['id'] : null,
            'transaction_code' => is_string($transaction['transaction_code'] ?? null) ? $transaction['transaction_code'] : null,
            // What helps understanding a status later, without card or payer data.
            'raw' => [
                ...array_intersect_key($data, array_flip(['id', 'status', 'amount', 'currency', 'checkout_reference', 'date', 'valid_until'])),
                'transactions' => array_map(fn (array $t) => array_intersect_key($t, array_flip(['id', 'transaction_code', 'status', 'amount', 'currency', 'timestamp', 'payment_type'])), $transactions),
            ],
        ];
    }
}
