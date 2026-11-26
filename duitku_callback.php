<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/duitku_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method Not Allowed'); }
$merchantCode = (string) ($_POST['merchantCode'] ?? '');
$merchantOrderId = (string) ($_POST['merchantOrderId'] ?? '');
$amount = (string) ($_POST['amount'] ?? '');
$signature = (string) ($_POST['signature'] ?? '');
$resultCode = (string) ($_POST['resultCode'] ?? '');
$reference = (string) ($_POST['reference'] ?? '');
$expected = hash_hmac('sha256', DUITKU_MERCHANT_CODE . $amount . $merchantOrderId, DUITKU_API_KEY);
if ($merchantCode !== DUITKU_MERCHANT_CODE || $merchantOrderId === '' || !hash_equals($expected, $signature)) {
    http_response_code(400);
    exit('Invalid signature');
}

try {
    $pdo = tokokuPdo();
    ensurePaymentVerificationSchema($pdo);
    ensureDuitkuSchema($pdo);
    $pdo->beginTransaction();
    $query = $pdo->prepare('SELECT id_transaksi, total_belanja, status_pembayaran FROM tbl_transaksi WHERE duitku_order_id = ? FOR UPDATE');
    $query->execute([$merchantOrderId]);
    $transaction = $query->fetch();
    if (!$transaction || (int) round((float) $transaction['total_belanja']) !== (int) $amount) {
        $pdo->rollBack();
        http_response_code(404);
        exit('Transaction not found');
    }
    if ($resultCode === '00' && $transaction['status_pembayaran'] === 'Menunggu Pembayaran') {
        $update = $pdo->prepare("UPDATE tbl_transaksi SET status_pembayaran = 'Terverifikasi', diverifikasi_oleh = 'Duitku', diverifikasi_pada = NOW(), duitku_reference = ? WHERE id_transaksi = ?");
        $update->execute([$reference, $transaction['id_transaksi']]);
    }
    $pdo->commit();
    header('Content-Type: text/plain; charset=utf-8');
    echo 'SUCCESS';
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Tokoku Duitku callback error: ' . $exception->getMessage());
    http_response_code(500);
    echo 'ERROR';
}
