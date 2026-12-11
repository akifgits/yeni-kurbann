<?php
declare(strict_types=1);

/**
 * Gerçek MySQL bağlantı testi.
 * Kullanım: php -c tests/php-test.ini tests/db-test.php
 *
 * Sırlar gizli/config.local.php'den okunur; ekrana YAZDIRILMAZ.
 */

$ayar = require 'C:/Users/user/isler/gizli/config.local.php';

echo "=== YAPILANDIRMA ===\n";
echo "host     : {$ayar['db']['host']}\n";
echo "port     : {$ayar['db']['port']}\n";
echo "veritabanı: {$ayar['db']['name']}\n";
echo "kullanıcı : {$ayar['db']['user']}\n";
echo "şifre     : " . (strlen($ayar['db']['pass']) > 0 ? 'DOLU (' . strlen($ayar['db']['pass']) . ' karakter)' : 'BOŞ') . "\n";
echo "debug     : " . var_export($ayar['app']['debug'], true) . "\n";

$keyHam = base64_decode($ayar['tc']['key'], true);
echo "tc.key    : " . (($keyHam !== false && strlen($keyHam) === 32) ? 'GEÇERLİ (32 bayt)' : 'HATALI') . "\n";
echo "tc.pepper : " . (strlen($ayar['tc']['pepper']) >= 32 ? 'GEÇERLİ' : 'HATALI') . "\n";

echo "\n=== BAĞLANTI ===\n";

$dsn = sprintf(
    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
    $ayar['db']['host'],
    (int)$ayar['db']['port'],
    $ayar['db']['name']
);

try {
    $pdo = new PDO($dsn, $ayar['db']['user'], $ayar['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    echo "✓ BAĞLANTI BAŞARILI\n";

    $surum = $pdo->query('SELECT VERSION()')->fetchColumn();
    echo "  MySQL sürümü : {$surum}\n";

    // Sürüm kontrolü (CHECK kısıtları için 8.0.16+ / MariaDB 10.2+ gerekli)
    $mariadb = stripos((string)$surum, 'mariadb') !== false;
    $uygun = false;
    if ($mariadb) {
        preg_match('/^(\d+)\.(\d+)\.(\d+)/', (string)$surum, $m);
        $uygun = ((int)$m[1] > 10) || ((int)$m[1] === 10 && (int)$m[2] >= 2);
    } else {
        preg_match('/^(\d+)\.(\d+)\.(\d+)/', (string)$surum, $m);
        $uygun = ((int)$m[1] > 8)
            || ((int)$m[1] === 8 && (int)$m[2] > 0)
            || ((int)$m[1] === 8 && (int)$m[2] === 0 && (int)$m[3] >= 16);
    }
    echo '  CHECK desteği: ' . ($uygun ? '✓ VAR' : '✗ YOK (PHP doğrulaması tek savunma olur)') . "\n";

    $ver = $pdo->query('SELECT DATABASE()')->fetchColumn();
    echo "  Aktif veritabanı: {$ver}\n";

    // Yazma izni
    $pdo->exec('CREATE TEMPORARY TABLE _test_yetki (id INT)');
    $pdo->exec('INSERT INTO _test_yetki VALUES (1)');
    $n = (int)$pdo->query('SELECT COUNT(*) FROM _test_yetki')->fetchColumn();
    $pdo->exec('DROP TEMPORARY TABLE _test_yetki');
    echo "  Yazma izni   : " . ($n === 1 ? '✓ VAR' : '✗ YOK') . "\n";

    // Mevcut tablolar
    $tablolar = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    echo "  Mevcut tablo : " . count($tablolar) . "\n";
    if ($tablolar) {
        echo '    ' . implode(', ', $tablolar) . "\n";
    } else {
        echo "    (boş — şema yüklenmemiş)\n";
    }

    // Karakter seti
    $cs = $pdo->query("SHOW VARIABLES LIKE 'character_set_database'")->fetch(PDO::FETCH_ASSOC);
    echo '  Karakter seti: ' . ($cs['Value'] ?? '?') . "\n";

    // Saat dilimi
    $tz = $pdo->query("SHOW VARIABLES LIKE 'time_zone'")->fetch(PDO::FETCH_ASSOC);
    echo '  Saat dilimi  : ' . ($tz['Value'] ?? '?') . "\n";

    echo "\n=== SONUÇ: HAZIR ===\n";
    exit(0);

} catch (PDOException $e) {
    echo "✗ BAĞLANTI BAŞARISIZ\n";
    echo "  Kod    : " . $e->getCode() . "\n";
    echo "  Mesaj  : " . $e->getMessage() . "\n\n";

    // Sık karşılaşılan hatalar
    $m = $e->getMessage();
    if (stripos($m, 'Access denied') !== false) {
        echo "→ Kullanıcı adı veya şifre yanlış.\n";
        echo "  vPanel → MySQL Databases → kullanıcının veritabanına yetkili olduğunu kontrol et.\n";
    } elseif (stripos($m, 'Unknown database') !== false) {
        echo "→ Veritabanı adı yanlış. Panelde tam adı kontrol et.\n";
    } elseif (stripos($m, 'getaddrinfo') !== false || stripos($m, 'Name or service not known') !== false) {
        echo "→ Sunucu adı çözülemiyor. 'sql204.ezyro.com' doğru mu?\n";
    } elseif (stripos($m, 'Connection refused') !== false || stripos($m, 'timed out') !== false) {
        echo "→ Sunucuya ulaşılamıyor. MySQL uzaktan erişime kapalı olabilir.\n";
        echo "  (ProFreeHost ücretsiz planda uzak MySQL erişimi kapalı olabilir — normaldir.)\n";
    } elseif (stripos($m, 'not allowed') !== false) {
        echo "→ Bu IP'den bağlantıya izin verilmiyor.\n";
        echo "  ProFreeHost ücretsiz planı uzak MySQL bağlantısını desteklemiyor olabilir.\n";
        echo "  Bu durumda testi sunucuda yapmak gerekir.\n";
    }

    exit(1);
}
