<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/duitku_lib.php';
requireAuth();
requirePelanggan();
header('Content-Type: application/json; charset=utf-8');

$transactionId = filter_var($_POST['id'] ?? $_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$transactionId || $transactionId < 1) {
    http_response_code(400);
    echo json_encode(['error' => 'Nomor transaksi tidak valid.']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyAuthCsrf()) {
    http_response_code(403);
    echo json_encode(['error' => 'Sesi tidak valid. Muat ulang halaman.']);
    exit;
}

try {
    $pdo = tokokuPdo();
    ensurePaymentVerificationSchema($pdo);
    ensureDuitkuSchema($pdo);
    $query = $pdo->prepare(
        'SELECT id_transaksi, id_pelanggan, total_belanja, status_pembayaran,
                duitku_order_id, duitku_reference
         FROM tbl_transaksi WHERE id_transaksi = ? AND id_pelanggan = ?'
    );
    $query->execute([$transactionId, (int) (authUser()['id_pelanggan'] ?? 0)]);
    $transaction = $query->fetch();
    if (!$transaction) {
        http_response_code(404);
        echo json_encode(['error' => 'Transaksi tidak ditemukan.']);
        exit;
    }

    // Only the explicit button performs a status inquiry. Normal page polling reads the database,
    // which is updated by Duitku's signed callback and avoids repeatedly calling Duitku.
    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && $transaction['status_pembayaran'] === 'Menunggu Pembayaran'
        && !empty($transaction['duitku_order_id'])) {
        $status = duitkuGetTransactionStatus((string) $transaction['duitku_order_id']);
        $paidAmount = (int) ($status['amount'] ?? 0);
        if (($status['statusCode'] ?? '') === '00'
            && $paidAmount === (int) round((float) $transaction['total_belanja'])) {
            $update = $pdo->prepare(
                "UPDATE tbl_transaksi
                 SET status_pembayaran = 'Terverifikasi', diverifikasi_oleh = 'Duitku',
                     diverifikasi_pada = NOW(), duitku_reference = ?
                 WHERE id_transaksi = ? AND status_pembayaran = 'Menunggu Pembayaran'"
            );
            $update->execute([(string) ($status['reference'] ?? ''), $transactionId]);
            $transaction['status_pembayaran'] = 'Terverifikasi';
        }
    }

    echo json_encode([
        'status' => $transaction['status_pembayaran'],
        'paid' => $transaction['status_pembayaran'] === 'Terverifikasi',
        'receiptUrl' => 'struk.php?id=' . $transactionId,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    error_log('Tokoku Duitku status check failed: ' . $exception->getMessage());
    http_response_code(502);
    echo json_encode(['error' => 'Status belum dapat diperbarui. ' . $exception->getMessage()]);
}
