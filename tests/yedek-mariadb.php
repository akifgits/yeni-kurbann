<?php
declare(strict_types=1);

/**
 * Yedek indirme ucu testi (gerçek MariaDB + gerçek HTTP isteği).
 *
 * VERİTABANI GEREKTİRİR: yalnız ayrık test veritabanında koşulur; canlıya asla bağlanmaz.
 * Bu dosya tests/run.php toplamına katılmaz; bağımsız koşulur.
 *
 * Çalıştırma (bu makinede pdo_mysql varsayılan kapalı; -d ile geçici yüklenir):
 *   php -d extension_dir="<php>\ext" -d extension=pdo_mysql -d extension=mbstring -d extension=openssl ^
 *       tests\yedek-mariadb.php
 *
 * Ortam değişkenleri: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS,
 * CKTEST_ALLOW_DISPOSABLE=1.
 * Hiçbir değer (host/kullanıcı/şifre/bilet/anahtar) ekrana basılmaz.
 *
 * Uç nokta gerçek PHP yerleşik sunucusunda çalıştırılır; böylece durum kodu,
 * yanıt başlıkları ve SQL gövdesi gerçek istekten doğrulanır.
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';

mb_internal_encoding('UTF-8');

// ---------------------------------------------------------------------------
// Test düzeni (mevcut tests/*.php dosyalarıyla aynı kalıp: t() / esit())
// ---------------------------------------------------------------------------

$gecti = 0;
$kaldi = 0;
$hatalar = [];

function t(string $ad, callable $fn): void
{
    global $gecti, $kaldi, $hatalar;
    try {
        $fn();
        $gecti++;
        echo "  ✓ {$ad}\n";
    } catch (Throwable $e) {
        $kaldi++;
        $hatalar[] = "{$ad} → " . guvenliMesaj($e->getMessage());
        echo "  ✗ {$ad}\n     " . guvenliMesaj($e->getMessage()) . "\n";
    }
}

function esit(mixed $beklenen, mixed $gelen, string $not = ''): void
{
    if ($beklenen !== $gelen) {
        $b = var_export($beklenen, true);
        $g = var_export($gelen, true);
        throw new RuntimeException("beklenen {$b}, gelen {$g}" . ($not !== '' ? " ({$not})" : ''));
    }
}

function dur(string $mesaj): never
{
    echo "\nDURDU: {$mesaj}\n";
    exit(1);
}

function koruyucu(bool $kosul, string $mesaj): void
{
    if (!$kosul) {
        echo "  ✗ {$mesaj}\n";
        dur('koruyucu denetim geçmedi');
    }
    echo "  ✓ {$mesaj}\n";
}

/** Hata mesajından kimlik bilgilerini ve bağlantı değerlerini temizler. */
function guvenliMesaj(string $m, int $sinir = 300): string
{
    foreach (['DB_PASS', 'DB_USER', 'DB_HOST', 'DB_NAME'] as $ad) {
        $v = getenv($ad);
        if (is_string($v) && strlen($v) >= 3) {
            $m = str_replace($v, '***', $m);
        }
    }
    $m = preg_replace('/\s+/', ' ', $m) ?? $m;
    return mb_substr($m, 0, $sinir);
}

function surumUygun(string $surum): bool
{
    if (!preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $surum, $m)) {
        return false;
    }
    $ana = (int)$m[1];
    $alt = (int)$m[2];
    $yama = (int)($m[3] ?? 0);
    if (stripos($surum, 'mariadb') !== false) {
        return $ana > 10 || ($ana === 10 && $alt >= 4);
    }
    // MySQL 8.0.16+ (CHECK kısıtları için)
    return $ana > 8 || ($ana === 8 && ($alt > 0 || $yama >= 16));
}

// ---------------------------------------------------------------------------
// Yerel HTTP sunucusu (gerçek uç nokta)
// ---------------------------------------------------------------------------

/**
 * PHP yerleşik sunucusunu başlatır; /api/* isteklerini uygulamanın tek giriş
 * noktasına yönlendirir. Port hazır olana kadar bekler.
 *
 * @return array{surec:resource,port:int,log:string}
 */
function sunucuBaslat(string $gecici): array
{
    $uygulama = dirname(__DIR__);
    $giris = var_export(
        $uygulama . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'index.php',
        true
    );

    $yonlendirici = $gecici . DIRECTORY_SEPARATOR . 'yonlendirici.php';
    file_put_contents($yonlendirici, <<<PHP
<?php
\$yol = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (function_exists('getallheaders')) {
    foreach (getallheaders() as \$ad => \$deger) {
        \$anahtar = 'HTTP_' . strtoupper(str_replace('-', '_', (string)\$ad));
        if (!isset(\$_SERVER[\$anahtar]) || \$_SERVER[\$anahtar] === '') {
            \$_SERVER[\$anahtar] = \$deger;
        }
    }
}
if (\$yol === '/api' || str_starts_with(\$yol, '/api/')) {
    require {$giris};
    return true;
}
http_response_code(404);
echo 'bulunamadi';
PHP);

    $log = $gecici . DIRECTORY_SEPARATOR . 'sunucu.log';

    for ($deneme = 1; $deneme <= 3; $deneme++) {
        $port = random_int(20000, 45000);
        $komut = [
            PHP_BINARY, '-n',
            '-d', 'extension_dir=' . ini_get('extension_dir'),
            '-d', 'extension=pdo_mysql',
            '-d', 'extension=mbstring',
            '-d', 'extension=openssl',
            '-S', '127.0.0.1:' . $port, $yonlendirici,
        ];
        $tanim = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $ortam = getenv();
        foreach (array_keys($ortam) as $anahtar) {
            if (str_starts_with((string)$anahtar, 'CK_')) {
                unset($ortam[$anahtar]);
            }
        }
        $surec = proc_open($komut, $tanim, $borular, $uygulama, $ortam);
        if (!is_resource($surec)) {
            continue;
        }
        fclose($borular[0]);

        $bitis = microtime(true) + 10.0;
        while (microtime(true) < $bitis) {
            $baglanti = @fsockopen('127.0.0.1', $port, $hataNo, $hataMetin, 0.25);
            if (is_resource($baglanti)) {
                fclose($baglanti);
                return ['surec' => $surec, 'port' => $port, 'log' => $log];
            }
            $durum = proc_get_status($surec);
            if (!$durum['running']) {
                break;
            }
            usleep(50000);
        }
        proc_terminate($surec);
        proc_close($surec);
    }

    throw new RuntimeException('test HTTP sunucusu başlatılamadı');
}

function sunucuDurdur(array $sunucu): void
{
    $surec = $sunucu['surec'];
    proc_terminate($surec);
    $bitis = microtime(true) + 5.0;
    while (microtime(true) < $bitis) {
        $durum = proc_get_status($surec);
        if (!$durum['running']) {
            break;
        }
        usleep(50000);
    }
    proc_close($surec);
}

/**
 * @return array{durum:int,basliklar:array<int,string>,govde:string}
 */
function httpIste(string $adres, ?string $bilet): array
{
    $baslik = "Accept: application/sql, application/json\r\n";
    if ($bilet !== null) {
        $baslik .= 'Authorization: Bearer ' . $bilet . "\r\n";
    }
    $baglam = stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => $baslik,
        'ignore_errors' => true,
        'timeout'       => 60,
    ]]);
    $govde = file_get_contents($adres, false, $baglam);
    if ($govde === false) {
        throw new RuntimeException('HTTP isteği başarısız');
    }

    $durum = 0;
    $basliklar = [];
    foreach ($http_response_header ?? [] as $satir) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $satir, $m)) {
            $durum = (int)$m[1];
            $basliklar = [];
        } else {
            $basliklar[] = $satir;
        }
    }
    return ['durum' => $durum, 'basliklar' => $basliklar, 'govde' => $govde];
}

/** Yanıt başlıklarından tek bir başlığın değeri (yoksa null). */
function baslikBul(array $yanit, string $ad): ?string
{
    foreach ($yanit['basliklar'] as $satir) {
        $iki = strpos($satir, ':');
        if ($iki === false) {
            continue;
        }
        if (strcasecmp(trim(substr($satir, 0, $iki)), $ad) === 0) {
            return trim(substr($satir, $iki + 1));
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// ANA KİP
// ---------------------------------------------------------------------------

echo "\n[Koruyucu Denetimler]\n";

koruyucu(extension_loaded('pdo_mysql'), 'pdo_mysql eklentisi yüklü');
koruyucu(in_array('mysql', PDO::getAvailableDrivers(), true), 'PDO mysql sürücüsü hazır');

foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $ad) {
    $v = getenv($ad);
    koruyucu($v !== false && $v !== '', "{$ad} dolu");
}
$dbAdi = (string)getenv('DB_NAME');

koruyucu(preg_match('/(?:^|[_-])test(?:[_-]|$)/i', $dbAdi) === 1, 'veritabanı adı test desenine uyuyor');
koruyucu(getenv('CKTEST_ALLOW_DISPOSABLE') === '1', 'CKTEST_ALLOW_DISPOSABLE=1 açık onayı verilmiş');

echo "\n[Bağlantı]\n";
try {
    Db::conn();
} catch (Throwable $e) {
    dur('veritabanına bağlanılamadı (' . guvenliMesaj($e->getMessage()) . ')');
}

koruyucu((string)Db::val('SELECT DATABASE()') === $dbAdi, 'SELECT DATABASE() ortamdaki adla eşleşiyor');

$sunucuSurumu = (string)Db::val('SELECT VERSION()');
echo "  · Sunucu sürümü: {$sunucuSurumu}\n";
koruyucu(surumUygun($sunucuSurumu), 'sunucu sürümü MariaDB 10.4+ / MySQL 8.0.16+');
koruyucu(
    (int)Db::val(
        "SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
    ) === 16,
    'test şemasında 16 tablo var'
);

echo "\n[Tohum]\n";

$donemId = null;
$bolgeId = null;
$adminId = null;
$muhasebeId = null;
$bilet = null;
$biletMuhasebe = null;
$bolgeAdi = null;
$adminSifre = bin2hex(random_bytes(8));
$sunucu = null;

$gecici = rtrim((string)(getenv('TEMP') ?: sys_get_temp_dir()), '\\/')
    . DIRECTORY_SEPARATOR . 'ckurban-yedek-' . bin2hex(random_bytes(4));
if (!is_dir($gecici) && !mkdir($gecici, 0700, true)) {
    dur('geçici klasör oluşturulamadı');
}

try {
    $damga = bin2hex(random_bytes(4));

    // Aktif dönem yuvası (tek aktif) başka testin kalıntısıyla çakışmasın diye is_active=0.
    $donemId = Db::uuid();
    Db::exec(
        'INSERT INTO periods (id, name, year, is_active, started_at) VALUES (?,?,?,0,?)',
        [$donemId, 'Yedek Test Dönemi ' . $damga, random_int(2050, 2090), Fmt::now()]
    );

    $bolgeAdi = 'Yedek Test Bölgesi ' . $damga;
    $bolgeId = Db::uuid();
    Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$bolgeId, $bolgeAdi]);

    $adminId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, is_active)
         VALUES (?,?,?,?,?,1)',
        [
            $adminId,
            'yedektest-' . $damga . '@example.invalid',
            password_hash($adminSifre, PASSWORD_BCRYPT),
            'Yedek Test Yöneticisi',
            'admin',
        ]
    );

    // Oturum bileti yalnız bellekte/ortamda yaşar; sessions.id = sha256(bilet) (Auth deseni).
    $bilet = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $bilet), $adminId, 'yedek-test']
    );

    // Admin olmayan oturum: 403 yolunu gerçek istekte doğrular.
    $muhasebeId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, is_active)
         VALUES (?,?,?,?,?,1)',
        [
            $muhasebeId,
            'yedektest-muh-' . $damga . '@example.invalid',
            password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            'Yedek Test Muhasebe',
            'muhasebe',
        ]
    );
    $biletMuhasebe = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $biletMuhasebe), $muhasebeId, 'yedek-test-muhasebe']
    );

    echo "  · Dönem, bölge, admin + muhasebe kullanıcısı ve oturum biletleri eklendi.\n";

    $sunucu = sunucuBaslat($gecici);
    $adres = 'http://127.0.0.1:' . $sunucu['port'] . '/api/admin/yedek';
    echo "  · Test HTTP sunucusu hazır (yalnız 127.0.0.1).\n";

    // ---------------------------------------------------------------
    echo "\n[Yetkisiz Çağrılar]\n";

    $oturumsuz = httpIste($adres, null);
    t('oturumsuz çağrı 401/403 döner', function () use ($oturumsuz): void {
        esit(true, in_array($oturumsuz['durum'], [401, 403], true), 'durum: ' . $oturumsuz['durum']);
    });
    t('oturumsuz çağrıda SQL gövdesi yok', function () use ($oturumsuz): void {
        esit(false, str_contains($oturumsuz['govde'], 'CREATE TABLE'));
    });

    $muhasebeYanit = httpIste($adres, $biletMuhasebe);
    t('admin olmayan oturum 403 alır', function () use ($muhasebeYanit): void {
        esit(403, $muhasebeYanit['durum']);
    });
    t('admin olmayan çağrıda SQL gövdesi yok', function () use ($muhasebeYanit): void {
        esit(false, str_contains($muhasebeYanit['govde'], 'CREATE TABLE'));
    });

    // ---------------------------------------------------------------
    echo "\n[Admin İndirmesi]\n";

    $yanit = httpIste($adres, $bilet);
    $sql = $yanit['govde'];

    t('admin oturumla 200 döner', function () use ($yanit): void {
        esit(200, $yanit['durum']);
    });
    t('Content-Type: application/sql; charset=utf-8', function () use ($yanit): void {
        esit('application/sql; charset=utf-8', baslikBul($yanit, 'Content-Type'));
    });
    t('Content-Disposition: attachment + tarihli .sql adı', function () use ($yanit): void {
        $cd = (string)baslikBul($yanit, 'Content-Disposition');
        esit(true, str_contains($cd, 'attachment'));
        esit(1, preg_match('/filename="yedek_\d{4}-\d{2}-\d{2}\.sql"/', $cd));
    });
    t('Cache-Control: no-store', function () use ($yanit): void {
        esit(true, str_contains((string)baslikBul($yanit, 'Cache-Control'), 'no-store'));
    });

    t('gövde SQL başlığıyla başlar', function () use ($sql): void {
        esit(true, str_starts_with($sql, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;"));
    });
    t('CREATE TABLE sayısı 16 (şemadaki tablo sayısı)', function () use ($sql): void {
        esit(16, preg_match_all('/^CREATE TABLE /m', $sql));
    });
    t('DROP TABLE IF EXISTS sayısı 16', function () use ($sql): void {
        esit(16, preg_match_all('/^DROP TABLE IF EXISTS /m', $sql));
    });
    t('CREATE TRIGGER sayısı 3', function () use ($sql): void {
        esit(3, preg_match_all('/^CREATE TRIGGER /m', $sql));
    });
    t('DROP TRIGGER IF EXISTS sayısı 3', function () use ($sql): void {
        esit(3, preg_match_all('/^DROP TRIGGER IF EXISTS /m', $sql));
    });
    t('INSERT satırları üretildi', function () use ($sql): void {
        esit(true, preg_match_all('/^INSERT INTO /m', $sql) > 0);
    });
    t('üretilen kolonlar INSERT listesinde yok (geri yükleme reddeder)', function () use ($sql): void {
        $beklenen = ['periods' => 'active_slot', 'regions' => 'name_norm', 'animals' => 'share_price'];
        $kontrol = 0;
        foreach ($beklenen as $tablo => $kolon) {
            if (preg_match('/^INSERT INTO `' . $tablo . '` \(([^)]*)\)/m', $sql, $m)) {
                esit(false, in_array('`' . $kolon . '`', explode(',', $m[1]), true), "{$tablo}.{$kolon}");
                $kontrol++;
            }
        }
        esit(true, $kontrol >= 2, 'en az periods ve regions INSERT satırı denetlendi');
    });
    t('tohum bölgesi dökümde (veri satırları gerçekten yazıldı)', function () use ($sql, $bolgeAdi): void {
        esit(true, str_contains($sql, (string)$bolgeAdi));
    });
    t('sonda kapanış satırı var', function () use ($sql): void {
        esit(true, str_ends_with(trim($sql), 'SET FOREIGN_KEY_CHECKS=1;'));
    });

    // ---------------------------------------------------------------
    echo "\n[Gizlilik] Çıktıda sır yok\n";

    $sirlar = ['admin düz şifresi' => $adminSifre];
    $dbSifre = getenv('DB_PASS');
    if (is_string($dbSifre) && $dbSifre !== '') {
        $sirlar['veritabanı şifresi'] = $dbSifre;
    }
    $tcAnahtar = Config::get('tc.key');
    if (is_string($tcAnahtar) && $tcAnahtar !== '') {
        $sirlar['TC anahtarı'] = $tcAnahtar;
    }
    $tcPepper = Config::get('tc.pepper');
    if (is_string($tcPepper) && $tcPepper !== '') {
        $sirlar['TC pepper'] = $tcPepper;
    }
    $sirlar['admin oturum bileti'] = $bilet;
    $sirlar['muhasebe oturum bileti'] = $biletMuhasebe;

    foreach ($sirlar as $ad => $deger) {
        t("çıktıda {$ad} yok", function () use ($sql, $deger): void {
            esit(false, str_contains($sql, (string)$deger));
        });
    }

    // ---------------------------------------------------------------
    echo "\n[Denetim] İndirme kaydı\n";

    $kayit = Db::one("SELECT * FROM audit_log WHERE action = 'yedek_indir' ORDER BY id DESC LIMIT 1");
    t('audit_log yedek_indir kaydı var', function () use ($kayit): void {
        esit(true, $kayit !== null);
        esit('database', $kayit['entity'] ?? null);
    });
    t('denetim kaydı kimlik bilgisi taşımıyor', function () use ($kayit, $bilet, $adminSifre): void {
        $metin = (string)json_encode($kayit, JSON_UNESCAPED_UNICODE);
        esit(false, str_contains($metin, (string)$bilet));
        esit(false, str_contains($metin, $adminSifre));
    });
} catch (Throwable $e) {
    $kaldi++;
    $hatalar[] = 'Akış hatası → ' . guvenliMesaj($e->getMessage());
    echo "\n  ✗ Akış hatası: " . guvenliMesaj($e->getMessage()) . "\n";
} finally {
    echo "\n[Temizlik]\n";

    if (is_array($sunucu)) {
        sunucuDurdur($sunucu);
        echo "  · Test HTTP sunucusu durduruldu.\n";
    }

    try {
        if (is_string($muhasebeId)) {
            Db::exec('DELETE FROM sessions WHERE user_id = ?', [$muhasebeId]);
            Db::exec('DELETE FROM users WHERE id = ?', [$muhasebeId]);
        }
        if (is_string($adminId)) {
            Db::exec('DELETE FROM sessions WHERE user_id = ?', [$adminId]);
            Db::exec('DELETE FROM users WHERE id = ?', [$adminId]);
        }
        if (is_string($bolgeId)) {
            Db::exec('DELETE FROM regions WHERE id = ?', [$bolgeId]);
        }
        if (is_string($donemId)) {
            Db::exec('DELETE FROM periods WHERE id = ?', [$donemId]);
        }
        echo "  · Tohum satırları silindi (sessions/users → regions → periods).\n";
    } catch (Throwable $e) {
        echo '  ✗ Temizlik hatası: ' . guvenliMesaj($e->getMessage()) . "\n";
    }

    foreach (glob($gecici . DIRECTORY_SEPARATOR . '*') ?: [] as $dosya) {
        @unlink($dosya);
    }
    @rmdir($gecici);

    $kalanAudit = (int)Db::val('SELECT COUNT(*) FROM audit_log');
    echo "  · audit_log: {$kalanAudit} satır kaldı — bilerek bırakıldı (silinemez; test veritabanı atılacak).\n";
}

echo "\n" . str_repeat('=', 52) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($hatalar !== []) {
    echo "\nBaşarısız:\n";
    foreach ($hatalar as $h) {
        echo " - {$h}\n";
    }
}
echo str_repeat('=', 52) . "\n";

exit($kaldi === 0 ? 0 : 1);
