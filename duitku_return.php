<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/duitku_lib.php';
requireAuth();
$transactionId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$transactionId || $transactionId < 1) {
    http_response_code(400);
    exit('Nomor transaksi tidak valid.');
}

try {
    $pdo = tokokuPdo();
    ensurePaymentVerificationSchema($pdo);
    ensureDuitkuSchema($pdo);
    $query = $pdo->prepare(
        'SELECT id_transaksi, id_pelanggan, total_belanja, status_pembayaran, duitku_order_id
         FROM tbl_transaksi WHERE id_transaksi = ?'
    );
    $query->execute([$transactionId]);
    $transaction = $query->fetch();
    if (!$transaction || (authRole() === 'pelanggan'
            && (int) $transaction['id_pelanggan'] !== (int) (authUser()['id_pelanggan'] ?? 0))) {
        http_response_code(404);
        exit('Transaksi tidak ditemukan.');
    }

    // Return URL parameters are controlled by the browser; confirm the result server-to-server.
    if ($transaction['status_pembayaran'] === 'Menunggu Pembayaran'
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
        }
    }
} catch (Throwable $exception) {
    // A delayed/unavailable status API should not prevent the customer from seeing the receipt.
    error_log('Tokoku Duitku return status check failed: ' . $exception->getMessage());
}

header('Location: struk.php?id=' . $transactionId, true, 303);
exit;
