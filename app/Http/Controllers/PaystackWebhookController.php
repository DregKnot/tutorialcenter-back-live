<?php

namespace App\Http\Controllers;

use App\Services\PaystackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaystackWebhookController extends Controller
{
    protected PaystackService $paystackService;

    public function __construct(PaystackService $paystackService)
    {
        $this->paystackService = $paystackService;
    }

    /**
     * Handle incoming webhook requests from Paystack.
     */
    public function handle(Request $request): JsonResponse
    {
        $rawPayload = $request->getContent();
        $signature = $request->header('x-paystack-signature');

        if (!$this->paystackService->validateWebhookSignature($rawPayload, $signature)) {
            Log::warning('Paystack webhook received with invalid signature', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $event = json_decode($rawPayload, true);
        if (!is_array($event) || !is_string($event['event'] ?? null) || $event['event'] === '') {
            return response()->json(['message' => 'Empty or invalid event payload.'], 400);
        }

        if ($event['event'] === 'charge.success') {
            $data = $event['data'] ?? null;
            $reference = is_array($data) ? ($data['reference'] ?? null) : null;
            $amount = is_array($data) ? ($data['amount'] ?? null) : null;
            $channel = is_array($data) ? ($data['channel'] ?? null) : null;
            if (!is_string($reference) || trim($reference) === ''
                || !(is_int($amount) || (is_string($amount) && ctype_digit($amount))) || (int) $amount <= 0
                || ($data['status'] ?? null) !== 'success' || ($data['currency'] ?? null) !== 'NGN'
                || !is_string($channel) || trim($channel) === '') {
                Log::warning('Paystack charge.success event is incomplete or unsupported');
                return response()->json(['message' => 'Invalid or unsupported successful charge.'], 400);
            }

            try {
                $result = $this->paystackService->processSuccessfulPayment($data);
                Log::info('Paystack charge recorded', [
                    'reference' => $reference,
                    'already_processed' => $result['already_processed'] ?? false,
                ]);
            } catch (\Throwable $e) {
                Log::error('Paystack charge received but not recorded', [
                    'reference' => $reference,
                    'error_type' => get_class($e),
                    'error_code' => $e->getCode(),
                ]);

                // Retry delivery without disclosing internal SQL or customer data.
                return response()->json(['message' => 'Error recording payment.'], 500);
            }
        }

        return response()->json(['status' => 'success'], 200);
    }
}
