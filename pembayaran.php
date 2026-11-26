<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/duitku_lib.php';
requireAuth();
requirePelanggan();

function pembayaranEscape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function pembayaranRupiah(mixed $value): string
{
    return 'Rp ' . number_format((float) $value, 0, ',', '.');
}

$transactionId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$transactionId || $transactionId < 1) { http_response_code(400); exit('Nomor transaksi tidak valid.'); }
try {
    $pdo = tokokuPdo();
    ensurePaymentVerificationSchema($pdo);
    ensureDuitkuSchema($pdo);
    $query = $pdo->prepare(
        'SELECT t.id_transaksi, t.total_belanja, t.status_pembayaran,
                t.duitku_payment_method, t.duitku_va_number, t.duitku_qr_string,
                t.duitku_app_url, t.duitku_reference, t.duitku_order_id, p.nama_pelanggan
         FROM tbl_transaksi t JOIN tbl_pelanggan p ON p.id_pelanggan = t.id_pelanggan
         WHERE t.id_transaksi = ? AND t.id_pelanggan = ?'
    );
    $query->execute([$transactionId, (int) (authUser()['id_pelanggan'] ?? 0)]);
    $payment = $query->fetch();
} catch (Throwable $exception) {
    error_log('Tokoku payment page error: ' . $exception->getMessage());
    http_response_code(500);
    exit('Instruksi pembayaran belum dapat dimuat.');
}
if (!$payment) { http_response_code(404); exit('Transaksi tidak ditemukan.'); }
$methodName = duitkuSupportedPaymentMethods()[$payment['duitku_payment_method'] ?? ''] ?? 'Duitku';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f4f0">
    <title>Instruksi Pembayaran — TokoKita</title>
    <link rel="stylesheet" href="style.css?v=<?= (int) filemtime(__DIR__ . '/style.css') ?>">
    <style>
        .own-payment-page{min-height:100vh;background:#f5f4f0;padding:48px 18px;color:#17231f;font-family:Arial,sans-serif}
        .own-payment-card{max-width:560px;margin:0 auto;padding:32px;background:#fff;border:1px solid #e5e7e2;border-radius:20px;box-shadow:0 16px 44px #18231b12}
        .own-payment-card h1{margin:0 0 8px;font-size:26px}.own-payment-muted{color:#68736d;line-height:1.55}
        .own-payment-total{display:flex;justify-content:space-between;margin:24px 0;padding:18px 0;border-block:1px solid #e8ebe6;font-size:18px}
        .own-payment-total strong{font-size:21px}.own-payment-code{display:flex;gap:10px;align-items:center;margin:12px 0;padding:14px;background:#f4f7f4;border-radius:12px;font-size:20px;font-weight:700;word-break:break-all}
        .own-payment-code button,.own-payment-actions a{border:0;border-radius:9px;background:#183d31;color:#fff;padding:11px 15px;text-decoration:none;font-weight:700;cursor:pointer;white-space:nowrap}
        #duitku-qr{display:flex;justify-content:center;margin:24px auto;padding:12px;width:max-content;background:#fff;border:1px solid #e5e7e2;border-radius:14px}
        .own-payment-actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:24px}.own-payment-actions button{border:0;border-radius:9px;background:#183d31;color:#fff;padding:11px 15px;text-decoration:none;font-weight:700;cursor:pointer}.own-payment-actions button:disabled{opacity:.6;cursor:wait}.own-payment-success{padding:14px;background:#eaf7ef;border-radius:10px;color:#185c35}
        @media(max-width:520px){.own-payment-card{padding:22px}.own-payment-code{font-size:16px}.own-payment-page{padding:24px 12px}}
    </style>
</head>
<body>
<main class="own-payment-page">
    <section class="own-payment-card">
        <a href="pelanggan.php#pesanan" class="own-payment-muted">← Kembali ke toko</a>
        <p class="store-overline" style="margin-top:24px">PEMBAYARAN TOKOKITA</p>
        <h1>Instruksi pembayaran</h1>
        <p class="own-payment-muted">Invoice #<?= pembayaranEscape($payment['id_transaksi']) ?> · <?= pembayaranEscape($methodName) ?></p>
        <div class="own-payment-total"><span>Total tagihan</span><strong><?= pembayaranRupiah($payment['total_belanja']) ?></strong></div>
        <div id="payment-success" class="own-payment-success" role="status" aria-live="polite" <?= $payment['status_pembayaran'] === 'Terverifikasi' ? '' : 'hidden' ?>>
            <strong style="font-size:22px">✓ Pembayaran berhasil</strong><br>Terima kasih. Anda akan diarahkan ke nota pembayaran.
        </div>
        <?php if ($payment['status_pembayaran'] === 'Terverifikasi'): ?>
            <p class="own-payment-muted">Pembayaran sudah diterima, <?= pembayaranEscape($payment['nama_pelanggan']) ?>.</p>
        <?php else: ?>
            <div id="payment-instructions">
                <p class="own-payment-muted">Status: <strong id="payment-status-label"><?= pembayaranEscape($payment['status_pembayaran']) ?></strong>. Selesaikan pembayaran memakai detail berikut.</p>
                <?php if (!empty($payment['duitku_va_number'])): ?>
                    <h2>Nomor Virtual Account</h2>
                    <div class="own-payment-code"><span id="payment-code"><?= pembayaranEscape($payment['duitku_va_number']) ?></span><button type="button" onclick="copyPaymentCode()">Salin</button></div>
                    <p class="own-payment-muted">Bayar sesuai nominal tagihan melalui bank atau kanal yang mendukung Virtual Account ini.</p>
                    <?php if (DUITKU_IS_SANDBOX): ?>
                        <div class="own-payment-success" style="margin-top:18px;background:#fff8e8;color:#674b10">
                            <strong>Uji coba sandbox</strong><br>Nomor VA yang tampil belum berarti sudah dibayar. Selesaikan simulasi pembayaran melalui <a href="https://sandbox.duitku.com/payment/demo/demosuccesstransaction.aspx" target="_blank" rel="noopener">simulator resmi Duitku</a>, lalu masukkan salah satu kode ini:
                            <div style="margin-top:10px">ID merchant: <strong><?= pembayaranEscape($payment['duitku_order_id']) ?></strong><br>Reference Duitku: <strong><?= pembayaranEscape($payment['duitku_reference']) ?></strong></div>
                        </div>
                    <?php endif; ?>
                <?php elseif (!empty($payment['duitku_qr_string'])): ?>
                    <h2>Bayar dengan QRIS</h2>
                    <div id="duitku-qr" aria-label="Kode QR pembayaran"></div>
                    <p class="own-payment-muted">Pindai QR di atas dengan aplikasi pembayaran. Pastikan nominal sesuai tagihan.</p>
                    <details><summary>Tampilkan teks QR</summary><p class="own-payment-muted" style="word-break:break-all"><?= pembayaranEscape($payment['duitku_qr_string']) ?></p></details>
                <?php else: ?>
                    <p class="own-payment-muted">Instruksi pembayaran tidak tersedia untuk kanal ini. Silakan hubungi admin toko.</p>
                <?php endif; ?>
                <p id="payment-check-message" class="own-payment-muted" aria-live="polite"></p>
            </div>
        <?php endif; ?>
        <div class="own-payment-actions">
            <?php if ($payment['status_pembayaran'] !== 'Terverifikasi'): ?>
                <input type="hidden" id="csrf-token" value="<?= pembayaranEscape(authCsrfToken()) ?>">
                <button id="check-payment" type="button">Perbarui status pembayaran</button>
            <?php endif; ?>
            <a href="struk.php?id=<?= (int) $payment['id_transaksi'] ?>">Lihat struk</a>
        </div>
    </section>
</main>
<?php if (!empty($payment['duitku_qr_string']) && $payment['status_pembayaran'] !== 'Terverifikasi'): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<?php endif; ?>
<script>
const transactionId = <?= (int) $transactionId ?>;
const alreadyPaid = <?= $payment['status_pembayaran'] === 'Terverifikasi' ? 'true' : 'false' ?>;
const autoCheckForLocalDemo = <?= DUITKU_IS_SANDBOX && in_array(strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)), ['localhost', '127.0.0.1', '::1'], true) ? 'true' : 'false' ?>;
let paymentRedirecting = false;
let automaticStatusChecks = 0;
let lastStatusInquiryAt = 0;
function markPaymentSuccessful(receiptUrl) {
    if (paymentRedirecting) return;
    paymentRedirecting = true;
    document.getElementById('payment-success').hidden = false;
    const instructions = document.getElementById('payment-instructions');
    if (instructions) instructions.hidden = true;
    const checkButton = document.getElementById('check-payment');
    if (checkButton) checkButton.hidden = true;
    window.setTimeout(() => { window.location.href = receiptUrl || ('struk.php?id=' + transactionId); }, 3200);
}
async function refreshPaymentStatus(checkWithDuitku = false) {
    const url = 'duitku_status.php?id=' + transactionId;
    const options = {headers: {'Accept': 'application/json'}};
    if (checkWithDuitku) {
        options.method = 'POST';
        options.headers['Content-Type'] = 'application/x-www-form-urlencoded';
        options.body = new URLSearchParams({id: String(transactionId), csrf_token: document.getElementById('csrf-token').value});
    }
    const response = await fetch(url, options);
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Status belum dapat diperbarui.');
    if (result.paid) markPaymentSuccessful(result.receiptUrl);
    else if (checkWithDuitku) document.getElementById('payment-check-message').textContent = 'Pembayaran belum terkonfirmasi. Coba perbarui lagi setelah membayar.';
}
async function checkDuitkuStatus() {
    if (Date.now() - lastStatusInquiryAt < 10000) return refreshPaymentStatus(false);
    lastStatusInquiryAt = Date.now();
    return refreshPaymentStatus(true);
}
const checkButton = document.getElementById('check-payment');
if (checkButton) checkButton.addEventListener('click', async () => {
    checkButton.disabled = true;
    document.getElementById('payment-check-message').textContent = 'Memeriksa status pembayaran…';
    try { await checkDuitkuStatus(); }
    catch (error) { document.getElementById('payment-check-message').textContent = error.message; }
    finally { checkButton.disabled = false; }
});
if (alreadyPaid) markPaymentSuccessful('struk.php?id=' + transactionId);
else {
    // Read the local database frequently for a fast callback response.
    window.setInterval(() => refreshPaymentStatus().catch(() => {}), 4000);
    // When returning from Duitku's sandbox simulator tab, verify immediately.
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !paymentRedirecting) checkDuitkuStatus().catch(error => {
            const message = document.getElementById('payment-check-message');
            if (message) message.textContent = error.message;
        });
    });
    // Localhost cannot receive Duitku callbacks, so sandbox demo pages make only a few
    // spaced status inquiries. Public deployments rely on the signed callback instead.
    if (autoCheckForLocalDemo) window.setInterval(() => {
        if (automaticStatusChecks >= 3 || paymentRedirecting) return;
        automaticStatusChecks++;
        checkDuitkuStatus().catch(error => {
            const message = document.getElementById('payment-check-message');
            if (message && automaticStatusChecks === 3) message.textContent = error.message;
        });
    }, 30000);
}
<?php if (!empty($payment['duitku_qr_string']) && $payment['status_pembayaran'] !== 'Terverifikasi'): ?>
const qrText = <?= json_encode((string) $payment['duitku_qr_string'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
if (window.QRCode) new QRCode(document.getElementById('duitku-qr'), {text: qrText, width: 230, height: 230});
else document.getElementById('duitku-qr').textContent = 'QR tidak dapat dimuat. Muat ulang halaman.';
<?php endif; ?>
<?php if (!empty($payment['duitku_va_number'])): ?>
function copyPaymentCode(){navigator.clipboard.writeText(document.getElementById('payment-code').textContent);}
<?php endif; ?>
</script>
</body>
</html>
