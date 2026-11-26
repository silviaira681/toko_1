<?php
// duitku_config.php

define('DUITKU_IS_SANDBOX', (getenv('DUITKU_IS_SANDBOX') ?: 'true') !== 'false');
// Environment variables override these existing sandbox credentials.
define('DUITKU_MERCHANT_CODE', getenv('DUITKU_MERCHANT_CODE') ?: 'DS38588');
define('DUITKU_API_KEY', getenv('DUITKU_API_KEY') ?: '7df07722a237ea17f235e4fdf1f5bf3c');

define(
    'DUITKU_CREATE_INVOICE_URL',
    DUITKU_IS_SANDBOX
        ? 'https://sandbox.duitku.com/webapi/api/merchant/v2/inquiry'
        : 'https://passport.duitku.com/webapi/api/merchant/v2/inquiry'
);

// Harus dapat diakses publik Duitku untuk callback (localhost hanya untuk uji lokal).
define('APP_BASE_URL', rtrim(getenv('APP_BASE_URL') ?: 'http://localhost/db_tokoku', '/'));
define('DUITKU_RETURN_URL', APP_BASE_URL . '/duitku_return.php');
define('DUITKU_CALLBACK_URL', APP_BASE_URL . '/duitku_callback.php');
