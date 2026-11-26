<?php
declare(strict_types=1);

require_once __DIR__ . '/duitku_config.php';

function duitkuSupportedPaymentMethods(): array
{
    return [
        'BC' => 'BCA Virtual Account',
        'M2' => 'Mandiri Virtual Account',
        'I1' => 'BNI Virtual Account',
        'BR' => 'BRI Virtual Account',
        'BT' => 'Permata Virtual Account',
        'VA' => 'Maybank Virtual Account',
        'B1' => 'CIMB Niaga Virtual Account',
        'NQ' => 'QRIS Nobu',
        'SQ' => 'QRIS Nusapay',
        'SP' => 'QRIS ShopeePay',
    ];
}

function duitkuPaymentMethodLabel(string $code): string
{
    return [
        'BC' => 'BCA VA', 'M2' => 'Mandiri VA', 'I1' => 'BNI VA', 'BR' => 'BRI VA',
        'BT' => 'Permata VA', 'VA' => 'Maybank VA', 'B1' => 'CIMB Niaga VA',
        'NQ' => 'QRIS Nobu', 'SQ' => 'QRIS Nusapay', 'SP' => 'QRIS ShopeePay',
    ][$code] ?? '';
}

function duitkuRequest(string $url, array $payload, array $headers = [], bool $formEncoded = false): array
{
    if (DUITKU_MERCHANT_CODE === '' || DUITKU_API_KEY === '') {
        throw new RuntimeException('Konfigurasi Duitku belum diisi pada environment server.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi PHP cURL harus diaktifkan untuk Duitku.');
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $formEncoded ? http_build_query($payload) : json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => array_merge(
            [$formEncoded ? 'Content-Type: application/x-www-form-urlencoded' : 'Content-Type: application/json'],
            $headers
        ),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    $response = is_string($body) ? json_decode($body, true) : null;
    if ($status < 200 || $status >= 300 || !is_array($response)) {
        $message = is_array($response)
            ? (string) ($response['Message'] ?? $response['message'] ?? $response['statusMessage'] ?? 'Duitku menolak permintaan.')
            : 'Respons Duitku tidak dapat dibaca.';
        error_log('Duitku API failure: HTTP ' . $status . ' ' . $error . ' ' . substr((string) $body, 0, 1000));
        throw new RuntimeException('Duitku gagal membuat tagihan (HTTP ' . $status . '): ' . $message);
    }
    if (!is_array($response)) throw new RuntimeException('Respons Duitku tidak dapat dibaca.');
    return $response;
}

function duitkuCreateInvoice(array $order, array $customer, string $paymentMethod): array
{
    if (!array_key_exists($paymentMethod, duitkuSupportedPaymentMethods())) {
        throw new RuntimeException('Metode pembayaran tidak didukung. Pilih ulang metode pembayaran.');
    }
    $merchantOrderId = (string) $order['duitku_order_id'];
    $amount = (int) round((float) $order['total_belanja']);
    $payload = [
        'merchantCode' => DUITKU_MERCHANT_CODE,
        'paymentAmount' => $amount,
        'paymentMethod' => $paymentMethod,
        'merchantOrderId' => $merchantOrderId,
        'productDetails' => 'Pesanan TokoKita #' . $order['id_transaksi'],
        'customerVaName' => mb_substr((string) $customer['nama_pelanggan'], 0, 20),
        'email' => (string) ($customer['email'] ?? 'pelanggan@tokoku.local'),
        'callbackUrl' => DUITKU_CALLBACK_URL,
        'returnUrl' => DUITKU_RETURN_URL . '?id=' . (int) $order['id_transaksi'],
        'expiryPeriod' => 60,
        // Send a single discounted line so Duitku's item sum equals paymentAmount.
        'itemDetails' => [[
            'name' => mb_substr('Pesanan TokoKita #' . $order['id_transaksi'], 0, 50),
            'price' => $amount,
            'quantity' => 1,
        ]],
    ];
    $payload['signature'] = hash_hmac('sha256', DUITKU_MERCHANT_CODE . $merchantOrderId . $amount, DUITKU_API_KEY);
    $response = duitkuRequest(DUITKU_CREATE_INVOICE_URL, $payload);
    if (($response['statusCode'] ?? '') !== '00') {
        throw new RuntimeException('Duitku menolak tagihan: ' . (string) ($response['statusMessage'] ?? 'status tidak berhasil.'));
    }
    $directPaymentDetail = in_array($paymentMethod, ['NQ', 'SQ', 'SP'], true)
        ? !empty($response['qrString'])
        : !empty($response['vaNumber']);
    if (!$directPaymentDetail) {
        throw new RuntimeException('Duitku tidak mengembalikan detail QR atau nomor Virtual Account untuk metode ini.');
    }
    return $response;
}

function duitkuGetTransactionStatus(string $merchantOrderId): array
{
    $signature = hash_hmac('sha256', DUITKU_MERCHANT_CODE . $merchantOrderId, DUITKU_API_KEY);
    // Use the same API host as the v2 inquiry endpoint. The older sandbox.duitku.com
    // hostname can fail DNS resolution from local XAMPP installations.
    $url = (DUITKU_IS_SANDBOX ? 'https://api-sandbox.duitku.com' : 'https://api-prod.duitku.com')
        . '/api/merchant/transactionStatus';
    return duitkuRequest($url, [
        'merchantCode' => DUITKU_MERCHANT_CODE,
        'merchantOrderId' => $merchantOrderId,
        'signature' => $signature,
    ]);
}
