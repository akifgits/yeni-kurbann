<?php
declare(strict_types=1);

/**
 * Misafir hisse ucu testi (gerçek MariaDB + gerçek HTTP isteği).
 *
 * VERİTABANI GEREKTİRİR: yalnız ayrık test veritabanında koşulur; canlıya asla bağlanmaz.
 * Bu dosya tests/run.php toplamına katılmaz; bağımsız koşulur.
 *
 * Çalıştırma (bu makinede pdo_mysql varsayılan kapalı; -d ile geçici yüklenir):
 *   php -d extension_dir="<php>\ext" -d extension=pdo_mysql -d extension=mbstring -d extension=openssl ^
 *       tests\imza-misafir-mariadb.php
 *
 * Ortam değişkenleri: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS,
 * CKTEST_ALLOW_DISPOSABLE=1.
 * Hiçbir değer (host/kullanıcı/şifre/bilet/anahtar) ekrana basılmaz.
 *
 * Doğrulananlar:
 * - geçerli imza → tam alanlar (hisse no, kesim sırası, aşama, teslim durumu,
 *   müşteri, telefon, adres)
 * - yanlış imza → maskeli (baş harfler + telefonun son 2 hanesi; adres yok)
 * - süresi geçmiş imza → maskeli
 * - bilinmeyen hisse → genel 404
 * - yazma yok: hisse satırı ve audit sayısı değişmez
 * - hız sınırı: IP başına dakikada 60 → 61. istek 429
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';
require_once $kok . '/Imza.php';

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
    return $ana > 8 || ($ana === 8 && ($alt > 0 || $yama >= 16));
}

// ---------------------------------------------------------------------------
// Yerel HTTP sunucusu (gerçek uç nokta)
// ---------------------------------------------------------------------------

/**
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
function httpIste(string $adres): array
{
    $baglam = stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => "Accept: application/json\r\n",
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

/** Hız sınırı sayacı dosyası (RateLimit: sys_get_temp_dir()/ck_rl/sha1(anahtar).json). */
function hizDosyasi(): string
{
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ck_rl'
        . DIRECTORY_SEPARATOR . sha1('misafir-hisse:127.0.0.1') . '.json';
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
$hayvanId = null;
$musteriId = null;
$hisseId = null;
$sunucu = null;

$musteriAdi = null;
$telefon = null;
$adres = null;
$kesim = null;

@unlink(hizDosyasi()); // önceki koşumdan kalan sayaç yeni testi etkilemesin

$gecici = rtrim((string)(getenv('TEMP') ?: sys_get_temp_dir()), '\\/')
    . DIRECTORY_SEPARATOR . 'ckurban-imza-misafir-' . bin2hex(random_bytes(4));
if (!is_dir($gecici) && !mkdir($gecici, 0700, true)) {
    dur('geçici klasör oluşturulamadı');
}

try {
    $damga = bin2hex(random_bytes(4));

    $donemId = Db::uuid();
    $testYili = random_int(2000, 2100);
    while ((int)Db::val('SELECT COUNT(*) FROM periods WHERE year = ?', [$testYili]) > 0) {
        $testYili = random_int(2000, 2100);
    }
    Db::exec(
        'INSERT INTO periods (id, name, year, is_active) VALUES (?,?,?,0)',
        [$donemId, 'Misafir Test Dönemi ' . $damga, $testYili]
    );

    $bolgeId = Db::uuid();
    Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$bolgeId, 'Misafir Test Bölgesi ' . $damga]);

    $hayvanId = Db::uuid();
    $kesim = 12.5;
    Db::exec(
        "INSERT INTO animals (id, period_id, type, tag_no, share_count, sale_price, kesim_sirasi)
         VALUES (?,?,'KBAS',?,1,1500.50,?)",
        [$hayvanId, $donemId, 'KUPE-M-' . $damga, $kesim]
    );

    $musteriAdi = 'Misafir Test Müşterisi';
    $telefon = '05559998877';
    $adres = 'Misafir Mahallesi 5. Sokak No:9 ' . $damga;
    $musteriId = Db::uuid();
    Db::exec(
        'INSERT INTO customers (id, name, phone, address, region_id) VALUES (?,?,?,?,?)',
        [$musteriId, $musteriAdi, $telefon, $adres, $bolgeId]
    );

    $hisseId = Db::uuid();
    Db::exec(
        "INSERT INTO shares (id, animal_id, share_no, customer_id, price, paid_amount, stage)
         VALUES (?,?,1,?,1500.50,0,'DagitimBolgesineVerildi')",
        [$hisseId, $hayvanId, $musteriId]
    );

    echo "  · Dönem, bölge, hayvan, müşteri (telefon + adres) ve satılmış hisse eklendi.\n";

    $sunucu = sunucuBaslat($gecici);
    $adresUc = 'http://127.0.0.1:' . $sunucu['port'] . '/api/public/hisse';
    $iste = static function (array $p) use ($adresUc): array {
        return httpIste($adresUc . '?' . http_build_query($p));
    };
    $hisse = static function (array $yanit): array {
        $v = json_decode($yanit['govde'], true);
        if (!is_array($v) || !isset($v['hisse']) || !is_array($v['hisse'])) {
            throw new RuntimeException('yanıtta hisse yok: ' . substr($yanit['govde'], 0, 120));
        }
        return $v['hisse'];
    };
    echo "  · Test HTTP sunucusu hazır (yalnız 127.0.0.1).\n";

    // ---------------------------------------------------------------
    echo "\n[Geçerli İmza] Tam Bilgi\n";

    $bitis = time() + 3600;
    $imza = Imza::uret($hisseId, $bitis);
    $gecerli = $iste(['h' => $hisseId, 'b' => $bitis, 'i' => $imza]);

    t('geçerli imza 200 döner', function () use ($gecerli): void {
        esit(200, $gecerli['durum']);
        esit('application/json; charset=utf-8', baslikBul($gecerli, 'Content-Type'));
    });
    t('Cache-Control: no-store', function () use ($gecerli): void {
        esit(true, str_contains((string)baslikBul($gecerli, 'Cache-Control'), 'no-store'));
    });
    t('geçerli imza tam alanları döner', function () use ($gecerli, $hisse, $musteriAdi, $telefon, $adres, $kesim): void {
        $h = $hisse($gecerli);
        esit(false, $h['maskeli']);
        esit(1, $h['hisse_no']);
        esit($kesim, $h['kesim_sirasi']);
        esit('DagitimBolgesineVerildi', $h['asama']);
        esit('Dağıtım Bölgesine Verildi', $h['asama_etiket']);
        esit('Bekliyor', $h['teslim_durumu']);
        esit($musteriAdi, $h['musteri']);
        esit($telefon, $h['telefon']);
        esit($adres, $h['adres']);
        // Geri verilmemesi gerekenler
        foreach (['tc_enc', 'tc_hash', 'price', 'paid_amount', 'payment_status'] as $alan) {
            esit(false, array_key_exists($alan, $h), $alan);
        }
    });
    t('teslim kaydı varsa teslim durumu "Teslim edildi"', function () use ($iste, $hisse, $hisseId, $bitis, $imza, $sunucu): void {
        Db::exec(
            "INSERT INTO distributions (share_id, recipient, method) VALUES (?,?, 'Elden')",
            [$hisseId, 'Teslim Alan Kişi']
        );
        try {
            $h = $hisse($iste(['h' => $hisseId, 'b' => $bitis, 'i' => $imza]));
            esit('Teslim edildi', $h['teslim_durumu']);
        } finally {
            Db::exec('DELETE FROM distributions WHERE share_id = ?', [$hisseId]);
        }
    });

    // ---------------------------------------------------------------
    echo "\n[Yanlış / Süresi Geçmiş İmza] Maskeleme\n";

    $yanlisImza = str_repeat('0', 64);
    $yanlis = $iste(['h' => $hisseId, 'b' => $bitis, 'i' => $yanlisImza]);
    t('yanlış imza 200 + maskeli döner', function () use ($yanlis, $hisse): void {
        esit(200, $yanlis['durum']);
        esit(true, $hisse($yanlis)['maskeli']);
    });
    t('maskeli yanıt yalnız baş harfleri ve son 2 haneyi taşır', function () use ($yanlis, $hisse, $musteriAdi, $telefon, $adres): void {
        $h = $hisse($yanlis);
        esit('M. T. M.', $h['musteri']);   // "Misafir Test Müşterisi ..." baş harfleri
        esit(true, str_ends_with((string)$h['telefon'], '77'));
        esit(false, str_contains((string)$h['telefon'], '999'));
        esit(false, array_key_exists('adres', $h), 'maskeli yolda adres var');
        foreach (['hisse_no', 'kesim_sirasi', 'asama', 'asama_etiket', 'teslim_durumu'] as $alan) {
            esit(false, array_key_exists($alan, $h), $alan);
        }
        $govde = (string)json_encode($h, JSON_UNESCAPED_UNICODE);
        esit(false, str_contains($govde, $musteriAdi), 'tam ad sızdı');
        esit(false, str_contains($govde, $telefon), 'tam telefon sızdı');
        esit(false, str_contains($govde, $adres), 'adres sızdı');
    });
    t('imza parametresi boşsa maskeli döner', function () use ($iste, $hisse, $hisseId, $bitis): void {
        $h = $hisse($iste(['h' => $hisseId, 'b' => $bitis, 'i' => '']));
        esit(true, $h['maskeli']);
    });
    t('b parametresi bozuksa maskeli döner', function () use ($iste, $hisse, $hisseId): void {
        $h = $hisse($iste(['h' => $hisseId, 'b' => 'abc', 'i' => str_repeat('a', 64)]));
        esit(true, $h['maskeli']);
    });

    $gecmisBitis = time() - 60;
    $gecmis = $iste(['h' => $hisseId, 'b' => $gecmisBitis, 'i' => Imza::uret($hisseId, $gecmisBitis)]);
    t('süresi geçmiş imza (imza doğru olsa da) maskeli döner', function () use ($gecmis, $hisse, $musteriAdi, $adres): void {
        esit(200, $gecmis['durum']);
        $h = $hisse($gecmis);
        esit(true, $h['maskeli']);
        esit(false, array_key_exists('adres', $h));
        $govde = (string)json_encode($h, JSON_UNESCAPED_UNICODE);
        esit(false, str_contains($govde, $musteriAdi));
        esit(false, str_contains($govde, $adres));
    });

    // ---------------------------------------------------------------
    echo "\n[Bilinmeyen Hisse] Genel 404\n";

    $bilinmeyenId = Db::uuid();
    $yok = $iste(['h' => $bilinmeyenId, 'b' => $bitis, 'i' => Imza::uret($bilinmeyenId, $bitis)]);
    t('bilinmeyen hisse 404 döner', function () use ($yok): void {
        esit(404, $yok['durum']);
        $v = json_decode($yok['govde'], true);
        esit(true, is_array($v) && isset($v['error']));
    });
    t('404 yanıtı kişisel veri taşımaz', function () use ($yok, $musteriAdi, $telefon, $adres): void {
        esit(false, str_contains($yok['govde'], $musteriAdi));
        esit(false, str_contains($yok['govde'], $telefon));
        esit(false, str_contains($yok['govde'], $adres));
        esit(false, str_contains($yok['govde'], 'maskeli'));
    });
    t('bozuk hisse kimliği de 404 döner', function () use ($iste, $bitis): void {
        esit(404, $iste(['h' => 'kisa-123', 'b' => $bitis, 'i' => str_repeat('a', 64)])['durum']);
    });

    // ---------------------------------------------------------------
    echo "\n[Yazma Yok] Yalnız okuma\n";

    t('istekler hisse satırını ve audit kaydını değiştirmez', function () use ($iste, $hisseId, $bitis, $imza, $bilinmeyenId): void {
        $once = Db::one('SELECT * FROM shares WHERE id = ?', [$hisseId]);
        $auditOnce = (int)Db::val('SELECT COUNT(*) FROM audit_log');

        $iste(['h' => $hisseId, 'b' => $bitis, 'i' => $imza]);
        $iste(['h' => $hisseId, 'b' => $bitis, 'i' => str_repeat('0', 64)]);
        $iste(['h' => $bilinmeyenId, 'b' => $bitis, 'i' => str_repeat('a', 64)]);

        $sonra = Db::one('SELECT * FROM shares WHERE id = ?', [$hisseId]);
        esit($once, $sonra, 'hisse satırı değişti');
        esit($auditOnce, (int)Db::val('SELECT COUNT(*) FROM audit_log'), 'audit kaydı eklendi');
    });

    // ---------------------------------------------------------------
    echo "\n[Hız Sınırı] IP başına dakikada 60\n";

    t('60 istekten sonra 61. istek 429 alır', function () use ($iste, $hisseId, $bitis, $imza): void {
        @unlink(hizDosyasi()); // sayacı bu bölüm için sıfırla
        $ilk429 = null;
        for ($n = 1; $n <= 62; $n++) {
            $r = $iste(['h' => $hisseId, 'b' => $bitis, 'i' => $imza]);
            if ($n <= 60) {
                esit(200, $r['durum'], 'istek ' . $n);
            }
            if ($r['durum'] === 429) {
                $ilk429 = $n;
                break;
            }
        }
        esit(61, $ilk429, 'ilk 429 isteği');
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

    @unlink(hizDosyasi());

    try {
        if (is_string($hisseId)) {
            Db::exec('DELETE FROM distributions WHERE share_id = ?', [$hisseId]);
            Db::exec('DELETE FROM shares WHERE id = ?', [$hisseId]);
        }
        if (is_string($hayvanId)) {
            Db::exec('DELETE FROM animals WHERE id = ?', [$hayvanId]);
        }
        if (is_string($donemId)) {
            Db::exec('DELETE FROM periods WHERE id = ?', [$donemId]);
        }
        if (is_string($musteriId)) {
            Db::exec('DELETE FROM customers WHERE id = ?', [$musteriId]);
        }
        if (is_string($bolgeId)) {
            Db::exec('DELETE FROM regions WHERE id = ?', [$bolgeId]);
        }
        echo "  · Tohum satırları silindi (shares → animals → periods → customers → regions).\n";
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
