<?php
declare(strict_types=1);

/**
 * Bölgeler Excel ucu testi (gerçek MariaDB + gerçek HTTP isteği).
 *
 * VERİTABANI GEREKTİRİR: yalnız ayrık test veritabanında koşulur; canlıya asla bağlanmaz.
 * Bu dosya tests/run.php toplamına katılmaz; bağımsız koşulur.
 *
 * Çalıştırma (bu makinede pdo_mysql varsayılan kapalı; -d ile geçici yüklenir):
 *   php -d extension_dir="<php>\ext" -d extension=pdo_mysql -d extension=mbstring -d extension=openssl ^
 *       tests\bolgeler-excel-mariadb.php
 *
 * Ortam değişkenleri: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS,
 * CKTEST_ALLOW_DISPOSABLE=1.
 * Hiçbir değer (host/kullanıcı/şifre/bilet/anahtar) ekrana basılmaz.
 *
 * Doğrulananlar: yetkisiz çağrı reddi; admin/muhasebe 200; saha kapsamı;
 * XLSX başlıkları; ZIP imzası; QR PNG'si (boyut + içerik birebir);
 * drawing parçası ve sayfa bağlantısı.
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';
require_once $kok . '/Qr.php';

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
    $baslik = "Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json\r\n";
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

/**
 * Depolamalı (stored) ZIP'i yerel başlıklardan okur.
 *
 * @return array<string,string> yol => içerik baytları
 */
function zipOku(string $zip): array
{
    if (substr($zip, 0, 4) !== "PK\x03\x04") {
        throw new RuntimeException('ZIP imzası yok');
    }
    $konum = 0;
    $parcalar = [];
    while (substr($zip, $konum, 4) === "PK\x03\x04") {
        $h = unpack(
            'Vsig/vsurum/vbayrak/vyontem/vzaman/vtarih/Vcrc/Vsikisik/Vham/vadUzun/vekUzun',
            substr($zip, $konum, 30)
        );
        if ($h === false) {
            throw new RuntimeException('ZIP yerel başlığı okunamadı');
        }
        if ($h['yontem'] !== 0) {
            throw new RuntimeException('depolamalı olmayan ZIP girdisi');
        }
        $ad = substr($zip, $konum + 30, $h['adUzun']);
        $veri = substr($zip, $konum + 30 + $h['adUzun'] + $h['ekUzun'], $h['sikisik']);
        $parcalar[$ad] = $veri;
        $konum += 30 + $h['adUzun'] + $h['ekUzun'] + $h['sikisik'];
    }
    if ($parcalar === []) {
        throw new RuntimeException('ZIP boş');
    }
    if (substr($zip, $konum, 4) !== "PK\x01\x02") {
        throw new RuntimeException('ZIP merkezi dizini bulunamadı');
    }
    if (strpos($zip, "PK\x05\x06", $konum) === false) {
        throw new RuntimeException('ZIP bitiş kaydı bulunamadı');
    }
    return $parcalar;
}

/** PNG IHDR: [genişlik, yükseklik] */
function pngBoyut(string $png): array
{
    if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n" || substr($png, 12, 4) !== 'IHDR') {
        throw new RuntimeException('geçerli PNG değil');
    }
    $v = unpack('Ngenislik/Nyukseklik', substr($png, 16, 8));
    return [(int)$v['genislik'], (int)$v['yukseklik']];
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

$SITE = 'https://ckurban.liveblog365.com';

$adminId = null;
$muhasebeId = null;
$sahaId = null;
$bolgeAId = null;
$bolgeBId = null;
$musteriId = null;
$biletAdmin = null;
$biletMuhasebe = null;
$biletSaha = null;
$adminSifre = bin2hex(random_bytes(8));
$bolgeA = null;
$bolgeB = null;
$surucuAdi = null;
$sunucu = null;

$gecici = rtrim((string)(getenv('TEMP') ?: sys_get_temp_dir()), '\\/')
    . DIRECTORY_SEPARATOR . 'ckurban-bolge-excel-' . bin2hex(random_bytes(4));
if (!is_dir($gecici) && !mkdir($gecici, 0700, true)) {
    dur('geçici klasör oluşturulamadı');
}

try {
    $damga = bin2hex(random_bytes(4));

    $bolgeA = 'Excel Test A ' . $damga;
    $bolgeB = 'Excel Test B ' . $damga;
    $bolgeAId = Db::uuid();
    $bolgeBId = Db::uuid();
    Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$bolgeAId, $bolgeA]);
    Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$bolgeBId, $bolgeB]);

    $surucuAdi = 'Sürücü Bir ' . $damga;
    Db::exec(
        'INSERT INTO region_drivers (id, region_id, name) VALUES (?,?,?)',
        [Db::uuid(), $bolgeAId, $surucuAdi]
    );
    Db::exec(
        'INSERT INTO region_drivers (id, region_id, name) VALUES (?,?,?)',
        [Db::uuid(), $bolgeAId, 'Sürücü İki ' . $damga]
    );

    $musteriId = Db::uuid();
    Db::exec(
        'INSERT INTO customers (id, name, region_id) VALUES (?,?,?)',
        [$musteriId, 'Excel Test Müşteri ' . $damga, $bolgeAId]
    );

    $adminId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, is_active)
         VALUES (?,?,?,?,?,1)',
        [
            $adminId,
            'excel-admin-' . $damga . '@example.invalid',
            password_hash($adminSifre, PASSWORD_BCRYPT),
            'Excel Test Yöneticisi',
            'admin',
        ]
    );
    $biletAdmin = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $biletAdmin), $adminId, 'bolge-excel-admin']
    );

    $muhasebeId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, is_active)
         VALUES (?,?,?,?,?,1)',
        [
            $muhasebeId,
            'excel-muh-' . $damga . '@example.invalid',
            password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            'Excel Test Muhasebe',
            'muhasebe',
        ]
    );
    $biletMuhasebe = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $biletMuhasebe), $muhasebeId, 'bolge-excel-muhasebe']
    );

    // Saha yalnız A bölgesine bağlı: Excel'de B görünmemeli.
    $sahaId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, region_id, is_active)
         VALUES (?,?,?,?,?,?,1)',
        [
            $sahaId,
            'excel-saha-' . $damga . '@example.invalid',
            password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            'Excel Test Saha',
            'saha',
            $bolgeAId,
        ]
    );
    $biletSaha = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $biletSaha), $sahaId, 'bolge-excel-saha']
    );

    echo "  · İki bölge, iki sürücü, bir müşteri ve üç oturum bileti eklendi.\n";

    $sunucu = sunucuBaslat($gecici);
    $adres = 'http://127.0.0.1:' . $sunucu['port'] . '/api/regions/excel';
    echo "  · Test HTTP sunucusu hazır (yalnız 127.0.0.1).\n";

    // ---------------------------------------------------------------
    echo "\n[Yetkisiz Çağrılar]\n";

    $oturumsuz = httpIste($adres, null);
    t('oturumsuz çağrı 401/403 döner', function () use ($oturumsuz): void {
        esit(true, in_array($oturumsuz['durum'], [401, 403], true), 'durum: ' . $oturumsuz['durum']);
    });
    t('oturumsuz çağrı XLSX gövdesi döndürmez', function () use ($oturumsuz): void {
        esit(false, str_starts_with($oturumsuz['govde'], "PK\x03\x04"));
    });

    // ---------------------------------------------------------------
    echo "\n[Admin İndirmesi]\n";

    $yanit = httpIste($adres, $biletAdmin);
    $xlsx = $yanit['govde'];

    t('admin oturumla 200 döner', function () use ($yanit): void {
        esit(200, $yanit['durum']);
    });
    t('Content-Type: XLSX', function () use ($yanit): void {
        esit(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            baslikBul($yanit, 'Content-Type')
        );
    });
    t('Content-Disposition: attachment + tarihli .xlsx adı', function () use ($yanit): void {
        $cd = (string)baslikBul($yanit, 'Content-Disposition');
        esit(true, str_contains($cd, 'attachment'));
        esit(1, preg_match('/filename="bolgeler-\d{8}\.xlsx"/', $cd));
    });
    t('Cache-Control: no-store', function () use ($yanit): void {
        esit(true, str_contains((string)baslikBul($yanit, 'Cache-Control'), 'no-store'));
    });
    t('gövde ZIP imzasıyla başlar', function () use ($xlsx): void {
        esit("PK\x03\x04", substr($xlsx, 0, 4));
    });

    $parcalar = zipOku($xlsx);

    t('gerekli OOXML parçaları var', function () use ($parcalar): void {
        foreach ([
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/_rels/sheet1.xml.rels',
            'xl/styles.xml',
            'xl/drawings/drawing1.xml',
            'xl/drawings/_rels/drawing1.xml.rels',
        ] as $ad) {
            esit(true, isset($parcalar[$ad]), $ad);
        }
    });

    $medya = array_values(array_filter(
        array_keys($parcalar),
        static fn(string $ad): bool => str_starts_with($ad, 'xl/media/')
    ));

    t('xl/media altında tek PNG var', function () use ($medya): void {
        esit(1, count($medya));
        esit(true, str_ends_with($medya[0], '.png'));
    });

    $qrPng = $parcalar[$medya[0]] ?? '';

    t('gömülü görsel geçerli PNG', function () use ($qrPng): void {
        pngBoyut($qrPng); // imza + IHDR yoksa hata fırlatır
    });
    t('QR PNG karesi ve anlamlı boyutta', function () use ($qrPng): void {
        [$g, $y] = pngBoyut($qrPng);
        esit($g, $y, 'kare değil');
        esit(true, $g >= 100, "çok küçük: {$g}");
        esit(true, $g <= 500, "çok büyük: {$g}");
    });
    t('QR PNG tam sayı modül boyutunda ve içeriği site adresi', function () use ($qrPng, $SITE): void {
        [$g] = pngBoyut($qrPng);
        $modulSayisi = count(Qr::matris($SITE)) + 8; // 4 modül sessiz alan × 2
        esit(0, $g % $modulSayisi, 'modül boyutu tam sayı değil');
        $modul = intdiv($g, $modulSayisi);
        esit(true, $modul >= 2, 'modül çok küçük');
        esit(Qr::png($SITE, $modul), $qrPng, 'PNG site adresinin QR\'ı değil');
    });

    $sheet = (string)($parcalar['xl/worksheets/sheet1.xml'] ?? '');
    $drawing = (string)($parcalar['xl/drawings/drawing1.xml'] ?? '');
    $drawingRels = (string)($parcalar['xl/drawings/_rels/drawing1.xml.rels'] ?? '');
    $sheetRels = (string)($parcalar['xl/worksheets/_rels/sheet1.xml.rels'] ?? '');

    t('sayfa iki bölgeyi ve sürücü adını içerir', function () use ($sheet, $bolgeA, $bolgeB, $surucuAdi): void {
        esit(true, str_contains($sheet, (string)$bolgeA));
        esit(true, str_contains($sheet, (string)$bolgeB));
        esit(true, str_contains($sheet, (string)$surucuAdi));
    });
    t('sayfada site adresi metni var', function () use ($sheet, $SITE): void {
        esit(true, str_contains($sheet, $SITE));
    });
    t('sayfa drawing parçasına bağlı', function () use ($sheet, $sheetRels): void {
        esit(true, str_contains($sheet, '<drawing r:id="rId1"/>'));
        esit(true, str_contains($sheetRels, '../drawings/drawing1.xml'));
        esit(true, str_contains($sheetRels, 'relationships/drawing'));
    });
    t('drawing tek görseli gömer ve medyaya bağlar', function () use ($drawing, $drawingRels, $medya): void {
        esit(1, substr_count($drawing, '<xdr:oneCellAnchor>'));
        esit(true, str_contains($drawing, '<a:blip r:embed="rId1"/>'));
        esit(true, str_contains($drawingRels, 'relationships/image'));
        esit(true, str_contains($drawingRels, '../media/' . basename($medya[0])));
    });
    t('QR görseli listenin son satırına çapalanır', function () use ($sheet, $drawing): void {
        preg_match_all('/<row r="(\d+)"/', $sheet, $m);
        $sonSatir = max(array_map('intval', $m[1]));
        esit(true, str_contains($drawing, '<xdr:row>' . ($sonSatir - 1) . '</xdr:row>'));
    });

    // ---------------------------------------------------------------
    echo "\n[Yetki: liste düzeyi]\n";

    $muhasebeYanit = httpIste($adres, $biletMuhasebe);
    t('muhasebe oturumu 200 alır (liste düzeyi)', function () use ($muhasebeYanit): void {
        esit(200, $muhasebeYanit['durum']);
    });

    $sahaYanit = httpIste($adres, $biletSaha);
    t('saha oturumu 200 alır', function () use ($sahaYanit): void {
        esit(200, $sahaYanit['durum']);
    });
    t('saha Excel\'inde yalnız kendi bölgesi var', function () use ($sahaYanit, $bolgeA, $bolgeB): void {
        $sahaParcalar = zipOku($sahaYanit['govde']);
        $sahaSheet = (string)($sahaParcalar['xl/worksheets/sheet1.xml'] ?? '');
        esit(true, str_contains($sahaSheet, (string)$bolgeA));
        esit(false, str_contains($sahaSheet, (string)$bolgeB));
    });

    // ---------------------------------------------------------------
    echo "\n[Denetim] İndirme kaydı\n";

    $kayit = Db::one("SELECT * FROM audit_log WHERE action = 'bolge_excel_indir' ORDER BY id DESC LIMIT 1");
    t('audit_log bolge_excel_indir kaydı var', function () use ($kayit): void {
        esit(true, $kayit !== null);
        esit('regions', $kayit['entity'] ?? null);
    });
    t('denetim kaydı oturum biletini taşımıyor', function () use ($kayit, $biletAdmin, $adminSifre): void {
        $metin = (string)json_encode($kayit, JSON_UNESCAPED_UNICODE);
        esit(false, str_contains($metin, (string)$biletAdmin));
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
        foreach ([$sahaId, $muhasebeId, $adminId] as $uid) {
            if (is_string($uid)) {
                Db::exec('DELETE FROM sessions WHERE user_id = ?', [$uid]);
                Db::exec('DELETE FROM users WHERE id = ?', [$uid]);
            }
        }
        if (is_string($musteriId)) {
            Db::exec('DELETE FROM customers WHERE id = ?', [$musteriId]);
        }
        foreach ([$bolgeAId, $bolgeBId] as $bid) {
            if (is_string($bid)) {
                Db::exec('DELETE FROM regions WHERE id = ?', [$bid]);
            }
        }
        echo "  · Tohum satırları silindi (sessions/users → customers → regions).\n";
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
