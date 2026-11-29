<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\RestaurantSetting;
use App\Services\OrderPrintingService;
use App\Support\LaoTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class OrderPrintController extends Controller
{
    public function enqueue(Request $request, OrderPrintingService $printing): RedirectResponse
    {
        abort_unless($printing->configured(), 503, 'Le poste d’impression doit être configuré.');
        $data = $request->validate(['batch' => 'required|uuid']);
        $count = $printing->enqueueToday($data['batch']);

        return back()->with('success', $count.' ticket(s) ajouté(s) à la file d’impression du jour.');
    }

    /** Prints one order's ticket on the chosen printer through the printing agent, without the Windows dialog. */
    public function printOne(Request $request, Order $order, OrderPrintingService $printing): RedirectResponse
    {
        abort_unless($printing->configured(), 503, 'Le poste d’impression doit être configuré.');
        $data = $request->validate(['request' => 'required|uuid']);
        $settings = $printing->settings();
        if ($settings['printer'] === null) {
            return back()->with('error', 'Choisissez d’abord l’imprimante dans « Impression des commandes ».');
        }
        $printing->enqueueOne($order, $data['request']);

        return back()->with('success', $settings['connected']
            ? 'Ticket envoyé à l’imprimante « '.$settings['printer'].' ».'
            : 'Ticket en attente : le poste d’impression n’est pas connecté. Il sera imprimé s’il se reconnecte dans les '.OrderPrintingService::SINGLE_TICKET_TTL_MINUTES.' minutes.');
    }

    public function choosePrinter(Request $request, OrderPrintingService $printing): RedirectResponse
    {
        abort_unless($printing->configured(), 503, 'Le poste d’impression doit être configuré.');
        $data = $request->validate(['printer' => 'required|string|max:255', 'width' => 'required|integer|in:58,80']);
        if (! in_array($data['printer'], $printing->settings()['printers'], true)) {
            return back()->withErrors(['printer' => 'Cette imprimante n’est pas installée sur le poste d’impression.']);
        }
        $printing->choosePrinter($data['printer'], (int) $data['width']);

        return back()->with('success', 'Imprimante enregistrée : « '.$data['printer'].' » ('.$data['width'].' mm).');
    }

    public function retry(int $job, OrderPrintingService $printing): RedirectResponse
    {
        $printing->retry($job);

        return back()->with('success', 'Le ticket sera repris par le poste d’impression.');
    }

    public function claim(Request $request, OrderPrintingService $printing): JsonResponse
    {
        $this->authorizeAgent($request, $printing);
        $data = $request->validate(['printers' => 'sometimes|array|max:50', 'printers.*' => 'string|max:255', 'fallback' => 'sometimes|boolean']);
        $printing->reportAgent(isset($data['printers']) ? array_values($data['printers']) : null);
        $settings = $printing->settings();
        // An agent without its own printer waits for the back-office choice instead of failing every ticket.
        $canPrint = $settings['printer'] !== null || (bool) ($data['fallback'] ?? true);

        return response()->json(['job' => $canPrint ? $printing->claim() : null, 'printer' => $settings['printer'], 'width' => $settings['width']])->header('Cache-Control', 'no-store');
    }

    public function acknowledge(Request $request, int $job, OrderPrintingService $printing): JsonResponse
    {
        $this->authorizeAgent($request, $printing);
        $data = $request->validate(['token' => 'required|uuid', 'success' => 'required|boolean', 'error' => 'nullable|string|max:1000']);
        $printing->acknowledge($job, $data['token'], $data['success'], $data['error'] ?? null);

        return response()->json(['ok' => true]);
    }

    private function authorizeAgent(Request $request, OrderPrintingService $printing): void
    {
        abort_unless($printing->configured() && hash_equals((string) config('restaurant.printing.token'), $request->bearerToken() ?? ''), 401);
    }

    public function today(Request $request, OrderPrintingService $printing): Response
    {
        return $this->tickets($request, $printing->today()->get());
    }

    public function show(Request $request, Order $order): Response
    {
        return $this->tickets($request, collect([$order->load(['slot', 'items'])]));
    }

    /** Same ticket with the dishes' Lao names, for kitchen staff who do not read French (can be switched off in the settings). */
    public function showLao(Request $request, Order $order): Response
    {
        abort_unless(RestaurantSetting::query()->findOrFail(1)->lao_ticket_button, 404);

        return $this->tickets($request, collect([$order->load(['slot', 'items'])]), lao: true);
    }

    /** @param Collection<int, Order> $orders */
    private function tickets(Request $request, Collection $orders, bool $lao = false): Response
    {
        $data = $request->validate(['width' => 'sometimes|integer|in:58,80']);

        return response()->view('restaurant.admin.tickets', [
            'orders' => $orders,
            'width' => (int) ($data['width'] ?? 80),
            'lao' => $lao ? new LaoTicket($orders) : null,
        ])->header('Cache-Control', 'private, no-store');
    }
}
