<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FlutterwaveService
{
    protected $secretKey;
    protected $publicKey;
    protected $baseUrl = 'https://api.flutterwave.com/v3';

    public function __construct()
    {
        $this->secretKey = config('services.flutterwave.secret_key');
        $this->publicKey = config('services.flutterwave.public_key');
    }

    public function initializePayment(array $data)
    {
        if (blank($this->secretKey)) {
            Log::error('Flutterwave secret key is not configured.');
            return ['status' => 'error', 'message' => 'Flutterwave is not configured.'];
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(30)
                ->retry(2, 500)
                ->post("{$this->baseUrl}/payments", [
                    'tx_ref'          => $data['tx_ref'],
                    'amount'          => $data['amount'],
                    'currency'        => $data['currency'] ?? 'UGX',
                    'redirect_url'    => $data['redirect_url'],
                    'customer'        => [
                        'email'        => $data['email'],
                        'phonenumber'  => $data['phone'] ?? '',
                        'name'         => $data['name'],
                    ],
                    'customizations' => [
                        'title'       => config('app.name', 'Akavaako'),
                        'description' => $data['description'] ?? 'Event Ticket Payment',
                    ],
                    'meta' => $data['meta'] ?? [],
                ]);

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Flutterwave Initialization Failed', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return ['status' => 'error', 'message' => 'Failed to initialize payment'];

        } catch (\Exception $e) {
            Log::error('Flutterwave Service Error', ['error' => $e->getMessage()]);
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    public function verifyTransaction($transactionId)
    {
        if (blank($this->secretKey)) {
            Log::error('Flutterwave secret key is not configured.');
            return null;
        }

        try {
            $response = Http::withToken($this->secretKey)
                ->acceptJson()
                ->timeout(30)
                ->retry(2, 500)
                ->get("{$this->baseUrl}/transactions/{$transactionId}/verify");

            if ($response->successful()) {
                return $response->json();
            }

            Log::error('Flutterwave Verification Failed', [
                'id'     => $transactionId,
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            return null;
        } catch (\Exception $e) {
            Log::error('Flutterwave Verification Error', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
