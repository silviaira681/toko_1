<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    session_start();
}

function tokokuPdo(): PDO
{
    static $pdo;

    if (!$pdo instanceof PDO) {
        $pdo = new PDO(
            'mysql:host=127.0.0.1;dbname=db_tokoku;charset=utf8mb4',
            'root',
            '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    return $pdo;
}

function authCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyAuthCsrf(): bool
{
    return isset($_SESSION['csrf_token'], $_POST['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], (string) $_POST['csrf_token']);
}

function authUser(): ?array
{
    $user = $_SESSION['auth_user'] ?? null;

    return is_array($user) && isset($user['id'], $user['username']) ? $user : null;
}

function requireAuth(): void
{
    if (authUser() === null) {
        header('Location: login.php');
        exit;
    }
}

function authRole(): string
{
    $user = authUser();

    // Sesi lama (sebelum ada peran) dianggap akun admin.
    $role = $user['role'] ?? 'admin';

    return in_array($role, ['pelanggan', 'kasir'], true) ? $role : 'admin';
}

function authHome(): string
{
    return match (authRole()) {
        'pelanggan' => 'pelanggan.php',
        'kasir' => 'kasir.php',
        default => 'index.php?page=dashboard',
    };
}

function requireRole(string|array $roles): void
{
    $allowedRoles = is_array($roles) ? $roles : [$roles];
    if (!in_array(authRole(), $allowedRoles, true)) {
        header('Location: ' . authHome());
        exit;
    }
}

function requireAdmin(): void
{
    requireRole('admin');
}

function requireKasir(): void
{
    requireRole('kasir');
}

function requirePelanggan(): void
{
    requireRole('pelanggan');
}

/**
 * Menambahkan kolom peran (admin / pelanggan) dan relasi ke tbl_pelanggan
 * pada tbl_pengguna bila belum ada. Aman dijalankan berulang kali.
 */
function ensureUserSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $columns = $pdo->query('SHOW COLUMNS FROM tbl_pengguna')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('role', $columns, true)) {
        $pdo->exec(
            "ALTER TABLE tbl_pengguna
             ADD COLUMN role ENUM('admin','pelanggan','kasir') NOT NULL DEFAULT 'admin' AFTER password_hash"
        );
    }
    // Tabel dari versi sebelumnya hanya mengenal admin dan pelanggan.
    $roleColumn = $pdo->query("SHOW COLUMNS FROM tbl_pengguna LIKE 'role'")->fetch();
    if ($roleColumn && !str_contains((string) $roleColumn['Type'], 'kasir')) {
        $pdo->exec(
            "ALTER TABLE tbl_pengguna
             MODIFY COLUMN role ENUM('admin','pelanggan','kasir') NOT NULL DEFAULT 'admin'"
        );
    }
    if (!in_array('id_pelanggan', $columns, true)) {
        $pdo->exec('ALTER TABLE tbl_pengguna ADD COLUMN id_pelanggan INT NULL DEFAULT NULL AFTER role');
        $pdo->exec('ALTER TABLE tbl_pengguna ADD UNIQUE KEY uq_pengguna_pelanggan (id_pelanggan)');
        $pdo->exec(
            'ALTER TABLE tbl_pengguna
             ADD CONSTRAINT fk_pengguna_pelanggan FOREIGN KEY (id_pelanggan)
             REFERENCES tbl_pelanggan (id_pelanggan) ON DELETE CASCADE'
        );
    }

    $done = true;
}

function ensureRfidSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM tbl_pengguna LIKE 'rfid'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE tbl_pengguna ADD COLUMN rfid VARCHAR(50) DEFAULT NULL AFTER username');
        $pdo->exec('CREATE UNIQUE INDEX uq_pengguna_rfid ON tbl_pengguna (rfid)');
    }

    $done = true;
}

function ensureProductImageSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM tbl_produk LIKE 'gambar'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE tbl_produk ADD COLUMN gambar VARCHAR(255) DEFAULT NULL AFTER nama_produk');
    }

    $done = true;
}

function ensureProductBarcodeSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM tbl_produk LIKE 'barcode'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE tbl_produk ADD COLUMN barcode VARCHAR(100) DEFAULT NULL AFTER nama_produk');
    }

    $done = true;
}

function ensurePaymentMethodSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM tbl_transaksi LIKE 'metode_pembayaran'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE tbl_transaksi ADD COLUMN metode_pembayaran VARCHAR(30) DEFAULT NULL AFTER total_belanja');
    }

    $done = true;
}

function ensureCustomerCheckoutSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS tbl_detail_transaksi (
            id_detail INT NOT NULL AUTO_INCREMENT,
            id_transaksi INT NOT NULL,
            id_produk INT NOT NULL,
            jumlah INT NOT NULL,
            harga_satuan DECIMAL(12,2) NOT NULL,
            subtotal DECIMAL(12,2) NOT NULL,
            PRIMARY KEY (id_detail),
            KEY idx_detail_transaksi (id_transaksi),
            KEY idx_detail_produk (id_produk),
            CONSTRAINT fk_detail_transaksi
              FOREIGN KEY (id_transaksi) REFERENCES tbl_transaksi (id_transaksi),
            CONSTRAINT fk_detail_produk
              FOREIGN KEY (id_produk) REFERENCES tbl_produk (id_produk),
            CONSTRAINT chk_detail_jumlah CHECK (jumlah > 0),
            CONSTRAINT chk_detail_harga CHECK (harga_satuan >= 0 AND subtotal >= 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

    $done = true;
}

function ensurePaymentVerificationSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    ensurePaymentMethodSchema($pdo);
    $columns = [
        'status_pembayaran' => "ALTER TABLE tbl_transaksi
            ADD COLUMN status_pembayaran VARCHAR(30) NOT NULL DEFAULT 'Terverifikasi' AFTER metode_pembayaran",
        'bukti_pembayaran' => 'ALTER TABLE tbl_transaksi
            ADD COLUMN bukti_pembayaran VARCHAR(255) DEFAULT NULL AFTER status_pembayaran',
        'diverifikasi_oleh' => 'ALTER TABLE tbl_transaksi
            ADD COLUMN diverifikasi_oleh VARCHAR(100) DEFAULT NULL AFTER bukti_pembayaran',
        'diverifikasi_pada' => 'ALTER TABLE tbl_transaksi
            ADD COLUMN diverifikasi_pada DATETIME DEFAULT NULL AFTER diverifikasi_oleh',
        'catatan_verifikasi' => 'ALTER TABLE tbl_transaksi
            ADD COLUMN catatan_verifikasi VARCHAR(255) DEFAULT NULL AFTER diverifikasi_pada',
    ];
    foreach ($columns as $name => $sql) {
        $column = $pdo->query("SHOW COLUMNS FROM tbl_transaksi LIKE " . $pdo->quote($name))->fetch();
        if (!$column) {
            $pdo->exec($sql);
        }
    }

    $index = $pdo->query(
        "SHOW INDEX FROM tbl_transaksi WHERE Key_name = 'idx_transaksi_status_tanggal'"
    )->fetch();
    if (!$index) {
        $pdo->exec(
            'ALTER TABLE tbl_transaksi
             ADD INDEX idx_transaksi_status_tanggal (status_pembayaran, tanggal)'
        );
    }

    $done = true;
}

function ensureDuitkuSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    foreach ([
        'duitku_order_id' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_order_id VARCHAR(64) DEFAULT NULL',
        'duitku_reference' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_reference VARCHAR(64) DEFAULT NULL',
        'duitku_payment_url' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_payment_url TEXT DEFAULT NULL',
        'duitku_payment_method' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_payment_method VARCHAR(10) DEFAULT NULL',
        'duitku_va_number' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_va_number VARCHAR(50) DEFAULT NULL',
        'duitku_qr_string' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_qr_string TEXT DEFAULT NULL',
        'duitku_app_url' => 'ALTER TABLE tbl_transaksi ADD COLUMN duitku_app_url TEXT DEFAULT NULL',
    ] as $name => $sql) {
        if (!$pdo->query("SHOW COLUMNS FROM tbl_transaksi LIKE " . $pdo->quote($name))->fetch()) $pdo->exec($sql);
    }
    if (!$pdo->query("SHOW INDEX FROM tbl_transaksi WHERE Key_name = 'uq_transaksi_duitku_order'")->fetch()) {
        $pdo->exec('CREATE UNIQUE INDEX uq_transaksi_duitku_order ON tbl_transaksi (duitku_order_id)');
    }
    $done = true;
}

function ensurePaymentSettingsSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS tbl_pengaturan_pembayaran (
            id TINYINT UNSIGNED NOT NULL,
            qris_image VARCHAR(255) DEFAULT NULL,
            nama_bank VARCHAR(100) DEFAULT NULL,
            nomor_rekening VARCHAR(50) DEFAULT NULL,
            nama_pemilik VARCHAR(100) DEFAULT NULL,
            diperbarui_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $pdo->exec('INSERT IGNORE INTO tbl_pengaturan_pembayaran (id) VALUES (1)');

    $done = true;
}
