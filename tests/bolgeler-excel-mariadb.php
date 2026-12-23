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
 * müşteri satırları (hisseli + hissesiz), kolon başlıkları ve BİREBİR sırası
 * (Kesim Sırası · Hisse No · Müşteri · Telefon · Adres · QR),
 * kaldırılan kolonların (Bölge/Aşama/Fiyat/Ödenen/Kalan) yokluğu, kesim sırası,
 * sıralama; bölge seçimi (?region_id: yalnız o bölgenin satırları; saha
 * başka bölgeyi istese bile o bölgeyi göremez; geçersiz kimlik 422);
 * XLSX başlıkları; ZIP imzası;
 * hisse başına imzalı misafir bağlantısı QR'ı (hissesiz satırda adres olsa da
 * yok), QR PNG'lerinin ve anchor'ların tek tip ölçüsü; QR içeriğinin
 * hisse.html?h=...&b=...&i=... olduğu; site QR ucu; drawing parçası ve sayfa
 * bağlantısı.
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';
require_once $kok . '/Qr.php';
require_once $kok . '/Imza.php';
require_once $kok . '/Xlsx.php';
require_once $kok . '/BolgelerExcel.php';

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

/** Sayfa XML'inde verilen metni içeren <row ...>...</row> parçasını döndürür. */
function satirBul(string $sheet, string $metin): ?string
{
    foreach (explode('</row>', $sheet) as $parca) {
        if (str_contains($parca, $metin)) {
            return $parca;
        }
    }
    return null;
}

/** Satırdaki sayısal hücrenin ham değeri (yoksa null). */
function hucreSayi(string $satir, string $kolon): ?string
{
    if (!preg_match('/<c r="' . $kolon . '\d+"[^>]*><v>([^<]*)<\/v><\/c>/', $satir, $m)) {
        return null;
    }
    return $m[1];
}

/** Satırdaki metin hücresinin çözülmüş değeri (yoksa null). */
function hucreMetin(string $satir, string $kolon): ?string
{
    if (!preg_match('/<c r="' . $kolon . '\d+"[^>]*><is><t[^>]*>([^<]*)<\/t><\/is><\/c>/', $satir, $m)) {
        return null;
    }
    return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Başlık satırındaki (1) hücreleri kolon harfi => metin olarak döndürür. */
function basliklar(string $sheet): array
{
    if (!preg_match('/<row r="1">(.*?)<\/row>/s', $sheet, $m)) {
        throw new RuntimeException('başlık satırı yok');
    }
    preg_match_all('/<c r="([A-F])1"[^>]*><is><t[^>]*>([^<]*)<\/t><\/is><\/c>/', $m[1], $h, PREG_SET_ORDER);
    $sonuc = [];
    foreach ($h as $c) {
        $sonuc[$c[1]] = html_entity_decode($c[2], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
    return $sonuc;
}

/** Müşteri adının bulunduğu sayfa satır numarası. */
function musteriSatirNo(string $sheet, string $musteri): int
{
    $satir = satirBul($sheet, $musteri);
    if ($satir === null || !preg_match('/<row r="(\d+)"/', $satir, $m)) {
        throw new RuntimeException('müşteri satırı yok: ' . $musteri);
    }
    return (int)$m[1];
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
$musteri2Id = null;
$musteriBId = null;
$donemId = null;
$hayvanAId = null;
$hayvanBId = null;
$hisseAId = null;
$hisseBId = null;
$biletAdmin = null;
$biletMuhasebe = null;
$biletSaha = null;
$adminSifre = bin2hex(random_bytes(8));
$bolgeA = null;
$bolgeB = null;
$surucuAdi = null;
$kupeA = null;
$kupeB = null;
$musteriA1 = null;
$musteriA2 = null;
$musteriB1 = null;
$telefonA = null;
$telefonA2 = null;
$adresA = null;
$adresA2 = null;
$adresB = null;
$kesimA = null;
$kesimB = null;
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

    // Dönem + hayvan + hisse: Excel'de hisseli müşteri satırı doğrulansın.
    $donemId = Db::uuid();
    do {
        $testYili = random_int(2000, 2100);
    } while ((int)Db::val('SELECT COUNT(*) FROM periods WHERE year = ?', [$testYili]) > 0);
    Db::exec(
        'INSERT INTO periods (id, name, year, is_active) VALUES (?,?,?,0)',
        [$donemId, 'Excel Test Dönemi ' . $damga, $testYili]
    );

    $kupeA = 'KUPE-A-' . $damga;
    $kupeB = 'KUPE-B-' . $damga;
    $hayvanAId = Db::uuid();
    $hayvanBId = Db::uuid();
    $kesimA = 12.5;
    $kesimB = 20;
    Db::exec(
        "INSERT INTO animals (id, period_id, type, tag_no, share_count, sale_price, kesim_sirasi)
         VALUES (?,?,'KBAS',?,1,1500.50,?)",
        [$hayvanAId, $donemId, $kupeA, $kesimA]
    );
    Db::exec(
        "INSERT INTO animals (id, period_id, type, tag_no, share_count, sale_price, kesim_sirasi)
         VALUES (?,?,'KBAS',?,1,2000.00,?)",
        [$hayvanBId, $donemId, $kupeB, $kesimB]
    );

    // Aynı bölgede iki müşteri (biri hisseli, biri hissesiz) + B bölgesinde bir müşteri.
    // Adlar bilerek ters: sıralama müşteri adına göre doğrulansın.
    $musteriA1 = 'B Müşteri Hisseli ' . $damga;
    $musteriA2 = 'A Müşteri Hissesiz ' . $damga;
    $musteriB1 = 'A Müşteri B Bölge ' . $damga;
    $telefonA = '05551110001';
    $telefonA2 = '05551110002';
    // Adresler bilerek farklı uzunlukta: QR sürümleri farklı çıkar, buna
    // karşın Excel'deki görüntü ve anchor boyutları aynı kalmalı.
    $adresA = 'Kısa Sokak 1 ' . $damga;
    $adresA2 = 'Hissesiz Müşteri Adresi 2 ' . $damga;
    $adresB = 'Uzun Mahalle 2. Sokak No:2 ' . $damga . ' ' . str_repeat('Uzun', 25);

    $musteriId = Db::uuid();
    Db::exec(
        'INSERT INTO customers (id, name, phone, address, region_id) VALUES (?,?,?,?,?)',
        [$musteriId, $musteriA1, $telefonA, $adresA, $bolgeAId]
    );
    // Hissesiz müşterinin de adresi var: QR artık adrese değil hisseye bağlı,
    // bu satırda QR/anchor OLMAMALI.
    $musteri2Id = Db::uuid();
    Db::exec(
        'INSERT INTO customers (id, name, phone, address, region_id) VALUES (?,?,?,?,?)',
        [$musteri2Id, $musteriA2, $telefonA2, $adresA2, $bolgeAId]
    );
    $musteriBId = Db::uuid();
    Db::exec(
        'INSERT INTO customers (id, name, address, region_id) VALUES (?,?,?,?)',
        [$musteriBId, $musteriB1, $adresB, $bolgeBId]
    );

    $hisseAId = Db::uuid();
    Db::exec(
        "INSERT INTO shares (id, animal_id, share_no, customer_id, price, paid_amount, stage)
         VALUES (?,?,1,?,1500.50,500.25,'DagitimBolgesineVerildi')",
        [$hisseAId, $hayvanAId, $musteriId]
    );
    $hisseBId = Db::uuid();
    Db::exec(
        "INSERT INTO shares (id, animal_id, share_no, customer_id, price, paid_amount, stage)
         VALUES (?,?,1,?,2000.00,2000.00,'TeslimEdildi')",
        [$hisseBId, $hayvanBId, $musteriBId]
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

    echo "  · İki bölge, iki sürücü, üç müşteri (biri hissesiz), iki hisse, iki kesim sırası ve üç oturum bileti eklendi.\n";

    $sunucu = sunucuBaslat($gecici);
    $adres = 'http://127.0.0.1:' . $sunucu['port'] . '/api/regions/excel';
    $qrAdres = 'http://127.0.0.1:' . $sunucu['port'] . '/api/qr.png';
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
    echo "\n[Site QR Ucu]\n";

    $qrOturumsuz = httpIste($qrAdres, null);
    t('QR ucu oturumsuz 401/403 döner', function () use ($qrOturumsuz): void {
        esit(true, in_array($qrOturumsuz['durum'], [401, 403], true), 'durum: ' . $qrOturumsuz['durum']);
    });

    $qrYanit = httpIste($qrAdres, $biletAdmin);
    t('QR ucu admin oturumla 200 ve image/png döner', function () use ($qrYanit): void {
        esit(200, $qrYanit['durum']);
        esit('image/png', baslikBul($qrYanit, 'Content-Type'));
        esit(true, str_contains((string)baslikBul($qrYanit, 'Cache-Control'), 'no-store'));
    });
    t('QR PNG tam olarak site adresinin QR\'ı', function () use ($qrYanit, $SITE): void {
        esit(Qr::png($SITE, 8, 4), $qrYanit['govde']);
    });

    // ---------------------------------------------------------------
    echo "\n[Admin İndirmesi]\n";

    // QR içeriği zamana bağlı (30 gün): istek penceresi testte saklanır.
    $t0 = time();
    $yanit = httpIste($adres, $biletAdmin);
    $t1 = time();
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

    // Tohum: iki hisseli satır (A ve B bölgesi) + bir hissesiz müşteri.
    // Hissesiz müşterinin adresi de dolu; QR artık hisseye bağlı olduğundan
    // o satırda QR/anchor olmamalı.
    $hisseSatirSayisi = 2;

    t('xl/media altında hisseli satır sayısı kadar PNG var', function () use ($medya, $hisseSatirSayisi): void {
        esit($hisseSatirSayisi, count($medya));
        foreach ($medya as $ad) {
            esit(true, str_ends_with($ad, '.png'), $ad);
        }
    });
    t('gömülü görseller geçerli, kare ve tek tip boyutta', function () use ($parcalar, $medya): void {
        $ilk = null;
        foreach ($medya as $ad) {
            [$g, $y] = pngBoyut($parcalar[$ad]);
            esit($g, $y, 'kare değil: ' . $ad);
            esit(BolgelerExcel::QR_TUVAL_PX, $g, 'tuval dışı: ' . $ad);
            if ($ilk === null) {
                $ilk = $g;
            }
            esit($ilk, $g, 'boyutlar farklı: ' . $ad);
        }
    });
    t('farklı QR sürümleri aynı PNG boyutuna getirildi', function (): void {
        // Kısa içerik küçük sürüm, uzun içerik büyük sürüm: tuval yine sabit.
        $kisa = 'k';
        $uzun = str_repeat('a', 180);
        esit(false, count(Qr::matris($kisa)) === count(Qr::matris($uzun)), 'QR sürümleri aynı çıktı; boyut kanıtı zayıf olur');
        esit(
            pngBoyut(Qr::png($kisa, BolgelerExcel::QR_MODUL, 4, BolgelerExcel::QR_TUVAL_PX)),
            pngBoyut(Qr::png($uzun, BolgelerExcel::QR_MODUL, 4, BolgelerExcel::QR_TUVAL_PX))
        );
    });

    $sheet = (string)($parcalar['xl/worksheets/sheet1.xml'] ?? '');
    $drawing = (string)($parcalar['xl/drawings/drawing1.xml'] ?? '');
    $drawingRels = (string)($parcalar['xl/drawings/_rels/drawing1.xml.rels'] ?? '');
    $sheetRels = (string)($parcalar['xl/worksheets/_rels/sheet1.xml.rels'] ?? '');

    t('sayfa üç müşteriyi içerir, bölge adları yazılmaz', function () use ($sheet, $bolgeA, $bolgeB, $musteriA1, $musteriA2, $musteriB1): void {
        esit(true, str_contains($sheet, (string)$musteriA1));
        esit(true, str_contains($sheet, (string)$musteriA2));
        esit(true, str_contains($sheet, (string)$musteriB1));
        // Bölge kolonu kalktı: bölge adı dosyada hiç geçmez.
        esit(false, str_contains($sheet, (string)$bolgeA), 'bölge adı hâlâ yazılı');
        esit(false, str_contains($sheet, (string)$bolgeB), 'bölge adı hâlâ yazılı');
    });
    t('Excel kolon başlıkları birebir ve sırayla', function () use ($sheet): void {
        $gelen = basliklar($sheet);
        esit(range('A', 'F'), array_keys($gelen), 'kolon harfleri');
        esit(
            ['Kesim Sırası', 'Hisse No', 'Müşteri', 'Telefon', 'Adres', 'QR'],
            array_values($gelen)
        );
        esit(true, str_contains($sheet, '<dimension ref="A1:F'));
    });
    t('Bölge, Aşama, Fiyat, Ödenen, Kalan kolonları kalktı', function () use ($sheet): void {
        foreach (['Aşama', 'Fiyat', 'Ödenen', 'Kalan'] as $ad) {
            esit(false, str_contains($sheet, $ad), $ad);
        }
        // Bölge yalnız başlık listesinde değil, hiçbir kolonda yok.
        esit(false, in_array('Bölge', array_values(basliklar($sheet)), true), 'Bölge başlığı var');
        // Veri satırlarında F ve sonrası hücre yok; QR yalnız drawing'de.
        preg_match_all('/<row r="(\d+)"[^>]*>(.*?)<\/row>/s', $sheet, $m, PREG_SET_ORDER);
        foreach ($m as $satir) {
            if ($satir[1] === '1') {
                continue;
            }
            esit(false, (bool)preg_match('/<c r="[F-K]\d+"/', $satir[2]), 'fazladan hücre: satır ' . $satir[1]);
        }
    });
    t('Küpe No kolonu ve küpe değeri yok', function () use ($sheet, $kupeA, $kupeB): void {
        esit(false, str_contains($sheet, 'Küpe No'));
        esit(false, str_contains($sheet, (string)$kupeA));
        esit(false, str_contains($sheet, (string)$kupeB));
    });
    t('hisseli müşteri satırı kesim sırası, hisse no ve iletişim bilgisini taşır', function () use (
        $sheet, $musteriA1, $kesimA, $telefonA, $adresA
    ): void {
        $satir = satirBul($sheet, (string)$musteriA1);
        esit(true, $satir !== null, 'müşteri satırı yok');
        esit((string)$kesimA, hucreSayi($satir, 'A'));
        esit('1', hucreSayi($satir, 'B'));
        esit($musteriA1, hucreMetin($satir, 'C'));
        esit($telefonA, hucreMetin($satir, 'D'));
        esit($adresA, hucreMetin($satir, 'E'));
        esit(false, (bool)preg_match('/<c r="[F-K]\d+"/', $satir), 'E sonrası hücre var');
    });
    t('B bölgesi satırı kendi kesim sırasını taşır', function () use ($sheet, $musteriB1, $kesimB): void {
        $satir = satirBul($sheet, (string)$musteriB1);
        esit(true, $satir !== null, 'müşteri satırı yok');
        esit((string)$kesimB, hucreSayi($satir, 'A'));
    });
    t('hissesi olmayan müşteri de görünür, kesim/hisse kolonları boş', function () use ($sheet, $musteriA2, $telefonA2): void {
        $satir = satirBul($sheet, (string)$musteriA2);
        esit(true, $satir !== null, 'müşteri satırı yok');
        esit($telefonA2, hucreMetin($satir, 'D'));
        esit(false, (bool)preg_match('/<c r="[AB]\d+"/', $satir), 'kesim/hisse kolonu dolu');
        esit(false, (bool)preg_match('/<c r="[F-K]\d+"/', $satir), 'E sonrası hücre var');
    });
    t('sıralama: bölge, sonra müşteri adı', function () use ($sheet, $musteriA1, $musteriA2, $musteriB1): void {
        $pA1 = strpos($sheet, (string)$musteriA1);
        $pA2 = strpos($sheet, (string)$musteriA2);
        $pB1 = strpos($sheet, (string)$musteriB1);
        esit(true, $pA1 !== false && $pA2 !== false && $pB1 !== false);
        esit(true, $pA2 < $pA1, 'aynı bölgede müşteri adı sıralı değil');
        esit(true, $pA1 < $pB1, 'bölge sırası değil');
    });
    t('site QR satırı ve açıklaması kaldırıldı', function () use ($sheet, $SITE): void {
        esit(false, str_contains($sheet, 'Telefonla okutunca site açılır.'));
        esit(false, str_contains($sheet, $SITE));
        preg_match_all('/<row r="(\d+)"/', $sheet, $m);
        esit(4, max(array_map('intval', $m[1])), 'fazladan alt satır var');
    });
    t('sayfa drawing parçasına bağlı', function () use ($sheet, $sheetRels): void {
        esit(true, str_contains($sheet, '<drawing r:id="rId1"/>'));
        esit(true, str_contains($sheetRels, '../drawings/drawing1.xml'));
        esit(true, str_contains($sheetRels, 'relationships/drawing'));
    });
    t('drawing her hisseli satır için bir anchor gömer (F sütunu)', function () use ($drawing, $hisseSatirSayisi): void {
        esit($hisseSatirSayisi, substr_count($drawing, '<xdr:oneCellAnchor>'));
        esit($hisseSatirSayisi, substr_count($drawing, '<xdr:col>5</xdr:col>'));
    });
    t('bütün anchor ext ölçüleri aynı', function () use ($drawing, $hisseSatirSayisi): void {
        preg_match_all('/<xdr:ext cx="(\d+)" cy="(\d+)"\/>/', $drawing, $m, PREG_SET_ORDER);
        esit($hisseSatirSayisi, count($m));
        $beklenen = (string)(BolgelerExcel::QR_TUVAL_PX * 9525);
        foreach ($m as $e) {
            esit($beklenen, $e[1]);
            esit($beklenen, $e[2]);
        }
    });
    t('anchor\'lar hisseli satırlara hizalı, hissesiz satırda (adres olsa da) yok', function () use ($sheet, $drawing, $musteriA1, $musteriB1, $musteriA2): void {
        foreach ([$musteriA1, $musteriB1] as $ad) {
            $r = musteriSatirNo($sheet, (string)$ad);
            esit(true, str_contains($drawing, '<xdr:row>' . ($r - 1) . '</xdr:row>'), $ad);
        }
        $r = musteriSatirNo($sheet, (string)$musteriA2);
        esit(false, str_contains($drawing, '<xdr:row>' . ($r - 1) . '</xdr:row>'), 'hissesiz satırda anchor var');
    });
    t('drawing ilişkileri her görseli medyaya bağlar', function () use ($drawingRels, $medya): void {
        esit(count($medya), substr_count($drawingRels, 'relationships/image'));
        foreach ($medya as $ad) {
            esit(true, str_contains($drawingRels, '../media/' . basename($ad)), $ad);
        }
    });
    t('QR içeriği imzalı misafir bağlantısı (bayt birebir)', function () use (
        $parcalar, $sheet, $musteriA1, $musteriB1, $hisseAId, $hisseBId, $t0, $t1
    ): void {
        foreach ([[$musteriA1, $hisseAId], [$musteriB1, $hisseBId]] as [$ad, $hisseId]) {
            $r = musteriSatirNo($sheet, (string)$ad);
            $png = $parcalar['xl/media/qr-satir-' . $r . '.png'] ?? null;
            esit(true, $png !== null, 'medya yok: ' . $ad);

            // b, istek anında time()+30 gün: istek penceresindeki adayları dene.
            $ilk = $t0 + Imza::GECERLILIK;
            $son = min($t1, $t0 + 120) + Imza::GECERLILIK;
            $bulunan = null;
            for ($b = $ilk; $b <= $son; $b++) {
                $beklenen = Qr::png(
                    Imza::baglantiAdresi((string)$hisseId, $b),
                    BolgelerExcel::QR_MODUL,
                    4,
                    BolgelerExcel::QR_TUVAL_PX
                );
                if ($beklenen === $png) {
                    $bulunan = $b;
                    break;
                }
            }
            esit(true, $bulunan !== null, 'QR imzalı bağlantıyla eşleşmedi: ' . $ad);
        }
    });
    t('imzalı bağlantı biçimi ve imza doğrulaması', function () use ($hisseAId): void {
        $bitis = time() + Imza::GECERLILIK;
        $url = Imza::baglantiAdresi((string)$hisseAId, $bitis);
        esit(1, preg_match('#/hisse\.html\?h=([0-9a-f-]{36})&b=(\d+)&i=([a-f0-9]{64})$#', $url, $m), $url);
        esit($hisseAId, $m[1]);
        esit($bitis, (int)$m[2]);
        esit(true, Imza::dogrula($m[1], (int)$m[2], $m[3]));
    });

    // ---------------------------------------------------------------
    echo "\n[Bölge Seçimi]\n";

    $tekA = httpIste($adres . '?region_id=' . $bolgeAId, $biletAdmin);
    t('region_id ile tek bölge 200 döner', function () use ($tekA): void {
        esit(200, $tekA['durum']);
    });
    t('tek bölge Excel\'i yalnız o bölgenin müşterilerini taşır', function () use (
        $tekA, $musteriA1, $musteriA2, $musteriB1, $adresA, $adresB, $bolgeA, $bolgeB
    ): void {
        $p = zipOku($tekA['govde']);
        $s = (string)($p['xl/worksheets/sheet1.xml'] ?? '');
        esit(true, str_contains($s, (string)$musteriA1));
        esit(true, str_contains($s, (string)$musteriA2));
        esit(true, str_contains($s, (string)$adresA));
        esit(false, str_contains($s, (string)$musteriB1), 'başka bölgenin müşterisi var');
        esit(false, str_contains($s, (string)$adresB), 'başka bölgenin adresi var');
        esit(false, str_contains($s, (string)$bolgeA), 'bölge adı yazılı');
        esit(false, str_contains($s, (string)$bolgeB), 'bölge adı yazılı');
        $medya = array_filter(array_keys($p), static fn(string $ad): bool => str_starts_with($ad, 'xl/media/'));
        esit(1, count($medya), 'A bölgesinde hisseli tek satır var');
        esit(1, substr_count((string)($p['xl/drawings/drawing1.xml'] ?? ''), '<xdr:oneCellAnchor>'));
    });
    $tekB = httpIste($adres . '?region_id=' . $bolgeBId, $biletAdmin);
    t('B bölgesi seçilince yalnız B satırı ve tek QR gelir', function () use (
        $tekB, $musteriA1, $musteriB1, $adresB
    ): void {
        esit(200, $tekB['durum']);
        $p = zipOku($tekB['govde']);
        $s = (string)($p['xl/worksheets/sheet1.xml'] ?? '');
        esit(true, str_contains($s, (string)$musteriB1));
        esit(true, str_contains($s, (string)$adresB));
        esit(false, str_contains($s, (string)$musteriA1), 'başka bölgenin müşterisi var');
        $medya = array_filter(array_keys($p), static fn(string $ad): bool => str_starts_with($ad, 'xl/media/'));
        esit(1, count($medya));
    });
    $sahaB = httpIste($adres . '?region_id=' . $bolgeBId, $biletSaha);
    t('saha başka bölgeyi istese bile o bölgeyi göremez', function () use (
        $sahaB, $musteriA1, $musteriB1, $adresB
    ): void {
        esit(200, $sahaB['durum']);
        $p = zipOku($sahaB['govde']);
        $s = (string)($p['xl/worksheets/sheet1.xml'] ?? '');
        // İstenen bölge kapsam dışı: kesişim boş. Kendi bölgesi de zorla dönmez.
        esit(false, str_contains($s, (string)$musteriB1), 'saha başka bölgeyi gördü');
        esit(false, str_contains($s, (string)$adresB), 'saha başka bölgenin adresini gördü');
        esit(false, str_contains($s, (string)$musteriA1), 'istenen bölge dışında kendi satırı da gelmemeli');
    });
    $gecersiz = httpIste($adres . '?region_id=kisa-123', $biletAdmin);
    t('geçersiz region_id 422 döner, XLSX üretmez', function () use ($gecersiz): void {
        esit(422, $gecersiz['durum']);
        esit(false, str_starts_with($gecersiz['govde'], "PK\x03\x04"));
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
    t('saha Excel\'inde yalnız kendi bölgesinin müşterileri var', function () use (
        $sahaYanit, $musteriA1, $musteriA2, $musteriB1, $adresB
    ): void {
        $sahaParcalar = zipOku($sahaYanit['govde']);
        $sahaSheet = (string)($sahaParcalar['xl/worksheets/sheet1.xml'] ?? '');
        esit(true, str_contains($sahaSheet, (string)$musteriA1));
        esit(true, str_contains($sahaSheet, (string)$musteriA2));
        esit(false, str_contains($sahaSheet, (string)$musteriB1));
        esit(false, str_contains($sahaSheet, (string)$adresB));

        // Saha bölgesinde hisseli tek satır var: tek QR.
        $sahaMedya = array_filter(
            array_keys($sahaParcalar),
            static fn(string $ad): bool => str_starts_with($ad, 'xl/media/')
        );
        esit(1, count($sahaMedya));
        esit(1, substr_count((string)($sahaParcalar['xl/drawings/drawing1.xml'] ?? ''), '<xdr:oneCellAnchor>'));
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
    t('denetim kaydı müşteri adı/telefonu taşımıyor', function () use ($kayit, $musteriA1, $telefonA): void {
        $metin = (string)json_encode($kayit, JSON_UNESCAPED_UNICODE);
        esit(false, str_contains($metin, (string)$musteriA1));
        esit(false, str_contains($metin, (string)$telefonA));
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
        foreach ([$hisseAId, $hisseBId] as $sid) {
            if (is_string($sid)) {
                Db::exec('DELETE FROM shares WHERE id = ?', [$sid]);
            }
        }
        foreach ([$hayvanAId, $hayvanBId] as $aid) {
            if (is_string($aid)) {
                Db::exec('DELETE FROM animals WHERE id = ?', [$aid]);
            }
        }
        if (is_string($donemId)) {
            Db::exec('DELETE FROM periods WHERE id = ?', [$donemId]);
        }
        foreach ([$musteriId, $musteri2Id, $musteriBId] as $cid) {
            if (is_string($cid)) {
                Db::exec('DELETE FROM customers WHERE id = ?', [$cid]);
            }
        }
        foreach ([$bolgeAId, $bolgeBId] as $bid) {
            if (is_string($bid)) {
                Db::exec('DELETE FROM regions WHERE id = ?', [$bid]);
            }
        }
        echo "  · Tohum satırları silindi (sessions/users → shares → animals → periods → customers → regions).\n";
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
