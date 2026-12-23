<?php
declare(strict_types=1);

/**
 * Genel ayarlar. SIR YOK.
 * Sırlar: config/config.local.php (repoya girmez).
 * Veya ortam değişkenleri: DB_HOST, DB_NAME, DB_USER, DB_PASS,
 * TC_ENCRYPTION_KEY, TC_HASH_PEPPER, APP_BASE_URL
 */
return [
    'app' => [
        'name'          => 'ÇATI Kurban',
        'debug'         => false,      // canlıda MUTLAKA false
        'base_url'      => 'https://ornek.liveblog365.com',
        'timezone'      => 'Europe/Istanbul',
        'session_hours' => 12,
    ],

    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'cati_kurban',
        'user' => '',
        'pass' => '',
    ],

    // TC şifreleme anahtarları — config.local.php'de doldurulur
    'tc' => [
        'key'    => '',   // base64 kodlanmış 32 bayt
        'pepper' => '',   // rastgele uzun metin
    ],

    'guvenlik' => [
        'giris_deneme'     => 10,   // 10 dakikada
        'giris_pencere'    => 600,  // saniye
        'genel_istek'      => 120,  // dakikada
        'genel_pencere'    => 60,
        'misafir_deneme'   => 60,   // dakikada (imzalı misafir hisse sayfası)
        'misafir_pencere'  => 60,   // saniye
    ],

    // Misafir hisse bağlantısı imzası: boşsa tc.key'den türetilir
    // (sha256(tc.key . '|qr-imza-v1')). IMZA_ANAHTAR ortam değişkeni önceliklidir.
    'imza' => [
        'anahtar' => '',
    ],
];
