<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class ChapaService
{
    protected $baseUrl;
    protected $secretKey;

    public function __construct()
    {
        $this->baseUrl = config('services.chapa.base_url', 'https://api.chapa.co/v1');
        $this->secretKey = config('services.chapa.secret_key', env('CHAPA_SECRET_KEY'));
    }

    public function initializePayment(array $data)
    {
        return Http::withToken($this->secretKey)
            ->timeout(20)
            ->retry(2, 250)
            ->post($this->baseUrl . '/transaction/initialize', $data)
            ->json();
    }

    public function verifyPayment($tx_ref)
    {
        return Http::withToken($this->secretKey)
            ->timeout(20)
            ->retry(2, 250)
            ->get($this->baseUrl . '/transaction/verify/' . $tx_ref)
            ->json();
    }
}