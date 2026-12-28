<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Services\PaymentGateway\PaymentGatewayFactory;
use App\Modules\Finance\Services\PaymentCollector;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditController extends Controller
{
    /**
     * GET /v1/credits/rates — Get active exchange rates.
     */
    public function rates()
    {
        $rates = ExchangeRate::where('active', true)->get();
        return response()->json(['data' => $rates]);
    }

    /**
     * POST /v1/credits/purchase — Achat de crédits via la passerelle de paiement.
     * Le montant en devise étrangère est converti en XAF, puis encaissé via NotchPay.
     * Le wallet n'est crédité qu'à la confirmation du webhook (aucun crédit gratuit).
     */
    public function purchase(Request $request, PaymentCollector $collector)
    {
        $request->validate([
            'amount' => 'required|numeric|min:1',
            'from_currency' => 'required|string|max:3',
            'method' => ['required', Rule::in(PaymentGatewayFactory::methods())],
            'phone_number' => 'required_if:method,momo,om|string',
        ]);

        $rate = ExchangeRate::where('from_currency', $request->from_currency)
            ->where('to_currency', 'XAF')
            ->where('active', true)
            ->firstOrFail();

        // XAF est une devise sans décimales : NotchPay rejette tout montant fractionnaire.
        $creditAmount = (float) round($request->amount * $rate->rate);

        // Le portefeuille n'est crédité qu'une fois le paiement confirmé par le prestataire.
        $result = $collector->start($request->user(), $request->method, (int) $creditAmount, $request->phone_number, [
            'type' => 'credit_purchase',
            'from_currency' => $request->from_currency,
            'original_amount' => (float) $request->amount,
            'rate' => $rate->rate,
        ], 'Achat de credits Reliance');
        $payment = $result['payment'];

        if ($payment->status === 'failed') {
            return response()->json([
                'message' => $result['message'] ?? 'Échec de l\'initiation du paiement',
                'payment_id' => $payment->id,
                'status' => 'failed',
            ], 422);
        }

        return response()->json([
            'message' => 'Paiement initié — crédits ajoutés après confirmation',
            'payment_id' => $payment->id,
            'credit_amount' => $creditAmount,
            'rate_used' => $rate->rate,
            'status' => $payment->status,
            'instructions' => $result['instructions'],
        ]);
    }

    // ── Admin endpoints ──────────────────────────────────────

    /**
     * GET /v1/admin/credits/rates — All exchange rates (including inactive).
     */
    public function adminRates()
    {
        $rates = ExchangeRate::orderBy('created_at', 'desc')->get();
        return response()->json(['data' => $rates]);
    }

    /**
     * POST /v1/admin/credits/rates — Set a new exchange rate.
     */
    public function setRate(Request $request)
    {
        $request->validate([
            'from_currency' => 'required|string|max:3',
            'to_currency' => 'required|string|max:3',
            'rate' => 'required|numeric|min:0.0001',
        ]);

        // Deactivate current rate for this pair
        ExchangeRate::where('from_currency', $request->from_currency)
            ->where('to_currency', $request->to_currency)
            ->where('active', true)
            ->update(['active' => false]);

        $rate = ExchangeRate::create([
            'from_currency' => $request->from_currency,
            'to_currency' => $request->to_currency,
            'rate' => $request->rate,
            'active' => true,
            'set_by' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'Taux de change défini',
            'data' => $rate,
        ], 201);
    }
}
