<?php
declare(strict_types=1);

/**
 * Gerçek MariaDB eşzamanlılık, kilit aşımı ve muhasebe yetim provası (Şart 5).
 *
 * VERİTABANI GEREKTİRİR: yalnız ayrık test veritabanında koşulur; canlıya asla bağlanmaz.
 * Bu dosya tests/run.php toplamına katılmaz; bağımsız koşulur.
 *
 * Çalıştırma (bu makinede pdo_mysql varsayılan kapalı; -d ile geçici yüklenir):
 *   php -d extension_dir="<php>\ext" -d extension=pdo_mysql -d extension=mbstring -d extension=openssl ^
 *       tests\eszamanlilik-mariadb.php
 *
 * Ortam değişkenleri: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS,
 * CKTEST_ALLOW_DISPOSABLE=1, TC_ENCRYPTION_KEY, TC_HASH_PEPPER.
 * Hiçbir değer (host/kullanıcı/şifre/bilet/anahtar) ekrana basılmaz.
 *
 * İşçi kipi ana süreç tarafından başlatılır:
 *   php tests\eszamanlilik-mariadb.php --worker
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';
require_once $kok . '/V.php';
require_once $kok . '/Repo.php';
require_once $kok . '/Auth.php';
require_once $kok . '/Periods.php';
require_once $kok . '/Audit.php';
require_once $kok . '/Animals.php';

mb_internal_encoding('UTF-8');

// ---------------------------------------------------------------------------
// Test düzeni (mevcut tests/*.php dosyalarıyla aynı kalıp: t() / esit())
// ---------------------------------------------------------------------------

$sayac = [
    'ana'   => ['gecti' => 0, 'kaldi' => 0],
    'kilit' => ['gecti' => 0, 'kaldi' => 0],
];
$aktifBolum = 'ana';
$hatalar = [];

function t(string $ad, callable $fn): void
{
    global $sayac, $aktifBolum, $hatalar;
    try {
        $fn();
        $sayac[$aktifBolum]['gecti']++;
        echo "  ✓ {$ad}\n";
    } catch (Throwable $e) {
        $sayac[$aktifBolum]['kaldi']++;
        $hatalar[] = "[{$aktifBolum}] {$ad} → " . guvenliMesaj($e->getMessage());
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

function yaklasik(float $beklenen, float $gelen, string $not = ''): void
{
    if (abs($beklenen - $gelen) > 0.005) {
        throw new RuntimeException("beklenen ~{$beklenen}, gelen {$gelen}" . ($not !== '' ? " ({$not})" : ''));
    }
}

// ---------------------------------------------------------------------------
// Koruyucu yardımcılar
// ---------------------------------------------------------------------------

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

function bariyerBekle(string $dosya, float $saniye): void
{
    $bitis = microtime(true) + $saniye;
    while (!is_file($dosya)) {
        if (microtime(true) >= $bitis) {
            throw new RuntimeException('bariyer zaman aşımı');
        }
        usleep(20000);
    }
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
// İşçi kipi (ayrı süreç): tek iş dener, sonucu JSON dosyasına yazar.
// Tohum yazmaz, temizlik yapmaz, hiçbir değer basmaz.
// ---------------------------------------------------------------------------

function isciKip(): never
{
    $is = (string)(getenv('CK_WORKER_KIND') ?: 'bilinmiyor');
    $sonucDosya = (string)(getenv('CK_RESULT') ?: '');
    $sonuc = ['is' => $is, 'sonuc' => 'diger', 'sinif' => 'Bilinmeyen', 'mesaj' => 'sonuç üretilmedi'];

    try {
        $bilet = (string)(getenv('CK_TOKEN') ?: '');
        if ($bilet !== '') {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bilet;
        }
        $bariyer = getenv('CK_BARRIER');
        if (is_string($bariyer) && $bariyer !== '') {
            bariyerBekle($bariyer, 15.0);
        }

        switch ($is) {
            case 'satis':
            case 'kilit-bekleyen':
                if ($is === 'kilit-bekleyen') {
                    $esik = max(1, (int)(getenv('CK_LOCK_TIMEOUT') ?: 2));
                    Db::conn()->exec('SET SESSION innodb_lock_wait_timeout = ' . $esik);
                }
                Animals::hisseSat((string)getenv('CK_ANIMAL_ID'), [
                    'share_no'    => (int)getenv('CK_SHARE_NO'),
                    'customer_id' => (string)getenv('CK_CUSTOMER_ID'),
                    'price'       => (float)getenv('CK_PRICE'),
                    'paid_amount' => (float)getenv('CK_PAID'),
                ]);
                $sonuc = ['is' => $is, 'sonuc' => 'basari'];
                break;

            case 'kilit-tutucu':
                $pdo = Db::conn();
                $pdo->beginTransaction();
                $hisse = Db::one(
                    'SELECT id FROM shares WHERE animal_id = ? AND share_no = ? FOR UPDATE',
                    [(string)getenv('CK_ANIMAL_ID'), (int)getenv('CK_SHARE_NO')]
                );
                if ($hisse === null) {
                    throw new RuntimeException('kilitlenecek hisse bulunamadı');
                }
                $hazir = (string)(getenv('CK_READY') ?: '');
                if ($hazir !== '') {
                    file_put_contents($hazir, '1');
                }
                usleep(max(1, (int)(getenv('CK_HOLD_MS') ?: 5000)) * 1000);
                $pdo->rollBack();
                $sonuc = ['is' => $is, 'sonuc' => 'basarili', 'kilit_tutuldu' => true];
                break;

            case 'iptal':
                Animals::hisseIptal((string)getenv('CK_ANIMAL_ID'), (int)getenv('CK_SHARE_NO'));
                $sonuc = ['is' => $is, 'sonuc' => 'basari'];
                break;

            default:
                throw new RuntimeException('bilinmeyen işçi kipi');
        }
    } catch (AppError $e) {
        $sonuc = ['is' => $is, 'sonuc' => 'app_error', 'kod' => $e->httpKod, 'mesaj' => $e->getMessage()];
    } catch (PDOException $e) {
        $sonuc = [
            'is'          => $is,
            'sonuc'       => 'pdo_hata',
            'sqlstate'    => (string)$e->getCode(),
            'surucu_kodu' => isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : null,
            'mesaj'       => guvenliMesaj((string)$e->getMessage()),
        ];
    } catch (Throwable $e) {
        $sonuc = [
            'is'    => $is,
            'sonuc' => 'diger',
            'sinif' => get_class($e),
            'mesaj' => guvenliMesaj($e->getMessage()),
        ];
    }

    if ($sonucDosya !== '') {
        file_put_contents($sonucDosya, json_encode($sonuc, JSON_UNESCAPED_UNICODE));
    }
    exit(0);
}

// ---------------------------------------------------------------------------
// Süreç yardımcıları (yalnız ana süreç)
// ---------------------------------------------------------------------------

function isciBaslat(array $ortamEk, string $sonucDosya): array
{
    $komut = [
        PHP_BINARY, '-n',
        '-d', 'extension_dir=' . ini_get('extension_dir'),
        '-d', 'extension=pdo_mysql',
        '-d', 'extension=mbstring',
        __FILE__, '--worker',
    ];
    $ortam = getenv();
    foreach (array_keys($ortam) as $anahtar) {
        if (str_starts_with((string)$anahtar, 'CK_')) {
            unset($ortam[$anahtar]);
        }
    }
    $ortam = array_merge($ortam, $ortamEk, ['CK_RESULT' => $sonucDosya]);
    $tanim = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $surec = proc_open($komut, $tanim, $borular, null, $ortam);
    if (!is_resource($surec)) {
        throw new RuntimeException('işçi süreci başlatılamadı');
    }
    fclose($borular[0]);
    return ['surec' => $surec, 'borular' => $borular, 'sonuc_dosya' => $sonucDosya];
}

function isciBekle(array $isci, float $saniye = 60.0): array
{
    $surec = $isci['surec'];
    $bitis = microtime(true) + $saniye;
    $zamanAsimi = false;
    while (true) {
        $durum = proc_get_status($surec);
        if (!$durum['running']) {
            break;
        }
        if (microtime(true) >= $bitis) {
            $zamanAsimi = true;
            proc_terminate($surec);
            usleep(100000);
            break;
        }
        usleep(20000);
    }
    $cikti = (string)stream_get_contents($isci['borular'][1]);
    $hata = (string)stream_get_contents($isci['borular'][2]);
    fclose($isci['borular'][1]);
    fclose($isci['borular'][2]);
    $kod = proc_close($surec);
    if ($zamanAsimi) {
        throw new RuntimeException('işçi zaman aşımına uğradı ve durduruldu');
    }
    $sonuc = null;
    if (is_file($isci['sonuc_dosya'])) {
        $okunan = json_decode((string)file_get_contents($isci['sonuc_dosya']), true);
        if (is_array($okunan)) {
            $sonuc = $okunan;
        }
    }
    return ['sonuc' => $sonuc, 'cikis' => $kod, 'cikti' => $cikti, 'hata' => $hata];
}

function sinifla(?array $sonuc): string
{
    if ($sonuc === null) {
        return 'sonuc_yok';
    }
    $s = $sonuc['sonuc'] ?? '';
    if ($s === 'basari') {
        return 'basari';
    }
    if ($s === 'app_error' && (int)($sonuc['kod'] ?? 0) === 409) {
        return '409';
    }
    return 'diger';
}

function sonucEtiketi(?array $sonuc): string
{
    if ($sonuc === null) {
        return 'sonuç dosyası yok';
    }
    $s = $sonuc['sonuc'] ?? '?';
    if ($s === 'app_error') {
        return 'app_error ' . ($sonuc['kod'] ?? '?') . ' "' . ($sonuc['mesaj'] ?? '') . '"';
    }
    if ($s === 'pdo_hata') {
        return 'pdo_hata SQLSTATE ' . ($sonuc['sqlstate'] ?? '?') . ', sürücü kodu ' . ($sonuc['surucu_kodu'] ?? '?');
    }
    if ($s === 'diger') {
        return 'diğer (' . ($sonuc['sinif'] ?? '?') . ')';
    }
    return (string)$s;
}

// ---------------------------------------------------------------------------
// Yetim kontrol dosyasının özet sorguları (1, 2, 3) test veritabanında koşulur
// ---------------------------------------------------------------------------

function yetimOzetleri(): array
{
    $yol = dirname(__DIR__) . '/deploy/muhasebe-yetim-kontrol.sql';
    $sql = file_get_contents($yol);
    if ($sql === false) {
        throw new RuntimeException('muhasebe-yetim-kontrol.sql okunamadı');
    }
    $ozet = [];
    foreach (explode(';', $sql) as $parca) {
        if (!preg_match('/--\s*(\d+b?)\)/u', $parca, $m)) {
            continue;
        }
        $etiket = $m[1];
        if (!in_array($etiket, ['1', '2', '3'], true)) {
            continue;
        }
        // Başlık yorumları kendi içinde noktalı virgül taşıyabilir; yalnız SELECT gövdesini al.
        $sorgu = trim((string)preg_replace('/^\s*--.*$/m', '', $parca));
        $selectBas = stripos($sorgu, 'SELECT');
        if ($selectBas === false) {
            continue;
        }
        $sorgu = substr($sorgu, $selectBas);
        $satir = Db::one($sorgu);
        if ($satir === null) {
            throw new RuntimeException("özet {$etiket} sonuç döndürmedi");
        }
        $ozet[$etiket] = $satir;
    }
    foreach (['1', '2', '3'] as $etiket) {
        if (!isset($ozet[$etiket])) {
            throw new RuntimeException("özet {$etiket} bulunamadı");
        }
    }
    return $ozet;
}

function ozetSifir(array $ozet, string $etiket, string $sayiAlan, string $tutarAlan): void
{
    esit(0, (int)($ozet[$etiket][$sayiAlan] ?? -1), "özet {$etiket} sayı");
    yaklasik(0.0, (float)($ozet[$etiket][$tutarAlan] ?? -1), "özet {$etiket} tutar");
}

// ---------------------------------------------------------------------------
// Kip ayrımı: --worker ise yalnız işçi işi yapılır.
// ---------------------------------------------------------------------------

if (in_array('--worker', $argv ?? [], true)) {
    isciKip();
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

echo "\n[Tohum]\n";
$kalinti = (int)Db::val(
    'SELECT (SELECT COUNT(*) FROM periods) + (SELECT COUNT(*) FROM regions) + (SELECT COUNT(*) FROM users) +
            (SELECT COUNT(*) FROM customers) + (SELECT COUNT(*) FROM animals)'
);
koruyucu($kalinti === 0, 'test veritabanında önceki tohum kalıntısı yok');

$gecici = rtrim((string)(getenv('TEMP') ?: sys_get_temp_dir()), '\\/')
    . DIRECTORY_SEPARATOR . 'ckurban-esz-' . bin2hex(random_bytes(4));
if (!is_dir($gecici) && !mkdir($gecici, 0700, true)) {
    dur('geçici klasör oluşturulamadı');
}

$donemId = null;
$bolgeId = null;
$kullaniciId = null;
$musteriA = null;
$musteriB = null;
$hayvanId = null;
$hayvan2Id = null;
$bilet = null;

try {
    $damga = bin2hex(random_bytes(4));

    // --- Tohum ---------------------------------------------------------
    $donemId = Db::uuid();
    Db::exec(
        'INSERT INTO periods (id, name, year, is_active, started_at) VALUES (?,?,?,1,?)',
        [$donemId, 'Eşzamanlılık Test Dönemi', 2027, Fmt::now()]
    );

    $bolgeId = Db::uuid();
    Db::exec(
        'INSERT INTO regions (id, name) VALUES (?,?)',
        [$bolgeId, 'Eşzamanlılık Bölgesi ' . $damga]
    );

    $kullaniciId = Db::uuid();
    Db::exec(
        'INSERT INTO users (id, email, password_hash, full_name, role, is_active)
         VALUES (?,?,?,?,?,1)',
        [
            $kullaniciId,
            'esztest-' . $damga . '@example.invalid',
            password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT),
            'Eşzamanlılık Test Yöneticisi',
            'admin',
        ]
    );

    // Oturum bileti yalnız bellekte/ortamda yaşar; sessions.id = sha256(bilet) (Auth deseni).
    $bilet = bin2hex(random_bytes(32));
    Db::exec(
        'INSERT INTO sessions (id, user_id, expires_at, user_agent)
         VALUES (?,?,DATE_ADD(NOW(), INTERVAL 2 HOUR),?)',
        [hash('sha256', $bilet), $kullaniciId, 'eszamanlilik-test']
    );

    $musteriA = Db::uuid();
    $musteriB = Db::uuid();
    Db::exec('INSERT INTO customers (id, name, region_id) VALUES (?,?,?)', [$musteriA, 'Test Müşteri A ' . $damga, $bolgeId]);
    Db::exec('INSERT INTO customers (id, name, region_id) VALUES (?,?,?)', [$musteriB, 'Test Müşteri B ' . $damga, $bolgeId]);

    $hayvanId = Db::uuid();
    Db::exec(
        'INSERT INTO animals (id, period_id, type, tag_no, sale_price, share_count) VALUES (?,?,?,?,?,?)',
        [$hayvanId, $donemId, 'BBAS', 'ESZTEST-' . $damga, 7000.00, 7]
    );
    for ($i = 1; $i <= 7; $i++) {
        Db::exec('INSERT INTO shares (id, animal_id, share_no) VALUES (?,?,?)', [Db::uuid(), $hayvanId, $i]);
    }

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bilet;

    t('tohum: yönetici oturumu doğrulandı', function (): void {
        esit('admin', Auth::rol());
    });

    // --- Yarış: share_no=1, iki ayrı süreç -----------------------------
    echo "\n[Yarış] share_no=1 · iki ayrı PHP süreci\n";

    $bariyer = $gecici . DIRECTORY_SEPARATOR . 'bariyer-' . $damga;
    $sonuc1 = $gecici . DIRECTORY_SEPARATOR . 'yaris-1-' . $damga . '.json';
    $sonuc2 = $gecici . DIRECTORY_SEPARATOR . 'yaris-2-' . $damga . '.json';
    $ortak = [
        'CK_TOKEN'      => $bilet,
        'CK_ANIMAL_ID'  => $hayvanId,
        'CK_SHARE_NO'   => '1',
        'CK_PRICE'      => '1000',
        'CK_PAID'       => '1000',
        'CK_BARRIER'    => $bariyer,
    ];
    $isci1 = isciBaslat($ortak + ['CK_WORKER_KIND' => 'satis', 'CK_CUSTOMER_ID' => $musteriA], $sonuc1);
    $isci2 = isciBaslat($ortak + ['CK_WORKER_KIND' => 'satis', 'CK_CUSTOMER_ID' => $musteriB], $sonuc2);
    usleep(500000); // iki işçi de bariyerde bekliyor olsun
    file_put_contents($bariyer, 'git');
    $r1 = isciBekle($isci1);
    $r2 = isciBekle($isci2);

    $s1 = sinifla($r1['sonuc']);
    $s2 = sinifla($r2['sonuc']);

    t('yarış: tam 1 başarı, tam 1 kez 409, başka hata yok', function () use ($s1, $s2): void {
        $liste = [$s1, $s2];
        sort($liste);
        esit(['409', 'basari'], $liste);
    });

    t('yarış: kaybeden 409 mesajı "Bu hisse zaten satılmış."', function () use ($r1, $r2, $s1): void {
        $kaybeden = $s1 === '409' ? $r1['sonuc'] : $r2['sonuc'];
        esit('Bu hisse zaten satılmış.', $kaybeden['mesaj'] ?? null);
    });

    $kazananMusteri = null;
    if ($s1 === 'basari') {
        $kazananMusteri = $musteriA;
    }
    if ($s2 === 'basari') {
        $kazananMusteri = $musteriB;
    }
    $kaybedenMusteri = $kazananMusteri === $musteriA ? $musteriB : $musteriA;

    $hisse1 = Db::one('SELECT * FROM shares WHERE animal_id = ? AND share_no = 1', [$hayvanId]) ?? [];
    $odeme1 = isset($hisse1['id']) ? Db::one('SELECT * FROM payments WHERE share_id = ?', [$hisse1['id']]) : null;

    t('yarış: hisse sahibi kazanan; fiyat ve ödenen 1000', function () use ($hisse1, $kazananMusteri): void {
        esit(true, isset($hisse1['id']));
        esit($kazananMusteri, $hisse1['customer_id'] ?? null);
        yaklasik(1000.0, (float)($hisse1['price'] ?? -1));
        yaklasik(1000.0, (float)($hisse1['paid_amount'] ?? -1));
    });

    t('yarış: payments 1 satır, tutar 1000, kazananın müşterisi', function () use ($hisse1, $odeme1, $kazananMusteri): void {
        esit(1, (int)Db::val('SELECT COUNT(*) FROM payments WHERE share_id = ?', [$hisse1['id'] ?? '']));
        esit(true, $odeme1 !== null);
        yaklasik(1000.0, (float)($odeme1['amount'] ?? 0));
        esit($kazananMusteri, $odeme1['customer_id'] ?? null);
    });

    t('yarış: muhasebe aynası 1 satır (kazanan ödeme kimliğiyle)', function () use ($odeme1, $donemId): void {
        esit(1, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE source = 'hisse_tahsilat' AND source_id = ?", [$odeme1['id'] ?? '']));
        esit(1, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE period_id = ? AND source = 'hisse_tahsilat'", [$donemId]));
    });

    t('yarış: audit hisse_satis 1', function () use ($hisse1): void {
        esit(1, (int)Db::val("SELECT COUNT(*) FROM audit_log WHERE action = 'hisse_satis' AND entity = 'shares' AND entity_id = ?", [$hisse1['id'] ?? '']));
    });

    t('yarış: kaybedenin ödeme/muhasebe izi yok', function () use ($kaybedenMusteri, $donemId): void {
        esit(0, (int)Db::val('SELECT COUNT(*) FROM payments WHERE customer_id = ?', [$kaybedenMusteri]));
        esit(0, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE period_id = ? AND source = 'hisse_tahsilat' AND source_id NOT IN (SELECT id FROM payments)", [$donemId]));
    });

    t('yarış: share_no 2..7 değişmedi', function () use ($hayvanId): void {
        esit(6, (int)Db::val('SELECT COUNT(*) FROM shares WHERE animal_id = ? AND share_no BETWEEN 2 AND 7', [$hayvanId]));
        esit(0, (int)Db::val('SELECT COUNT(*) FROM shares WHERE animal_id = ? AND share_no BETWEEN 2 AND 7 AND (customer_id IS NOT NULL OR price <> 0 OR paid_amount <> 0)', [$hayvanId]));
    });

    // --- Kilit aşımı: share_no=2 (ayrı sayaç) ---------------------------
    echo "\n[Kilit Aşımı] ayrı sayaç · share_no=2\n";
    $aktifBolum = 'kilit';

    $kilitHazir = $gecici . DIRECTORY_SEPARATOR . 'kilit-hazir-' . $damga;
    $tutucuSonuc = $gecici . DIRECTORY_SEPARATOR . 'kilit-tutucu-' . $damga . '.json';
    $bekleyenSonuc = $gecici . DIRECTORY_SEPARATOR . 'kilit-bekleyen-' . $damga . '.json';

    $tutucu = isciBaslat([
        'CK_WORKER_KIND' => 'kilit-tutucu',
        'CK_TOKEN'       => $bilet,
        'CK_ANIMAL_ID'   => $hayvanId,
        'CK_SHARE_NO'    => '2',
        'CK_READY'       => $kilitHazir,
        'CK_HOLD_MS'     => '5000',
    ], $tutucuSonuc);

    $bitis = microtime(true) + 10.0;
    while (!is_file($kilitHazir) && microtime(true) < $bitis) {
        usleep(20000);
    }

    t('kilit: tutucu işlem kilidi aldı (hazır işareti)', function () use ($kilitHazir): void {
        esit(true, is_file($kilitHazir));
    });

    $bekleyen = isciBaslat([
        'CK_WORKER_KIND'  => 'kilit-bekleyen',
        'CK_TOKEN'        => $bilet,
        'CK_ANIMAL_ID'    => $hayvanId,
        'CK_SHARE_NO'     => '2',
        'CK_CUSTOMER_ID'  => $musteriA,
        'CK_PRICE'        => '1000',
        'CK_PAID'         => '1000',
        'CK_LOCK_TIMEOUT' => '2',
    ], $bekleyenSonuc);

    $tutucuR = isciBekle($tutucu);
    $bekleyenR = isciBekle($bekleyen);

    echo '  · Bekleyen satışın kaydedilen sonucu: ' . sonucEtiketi($bekleyenR['sonuc']) . "\n";

    t('kilit: bekleyen satış başarılı OLMADI (yanlış başarı yok)', function () use ($bekleyenR): void {
        esit(false, sinifla($bekleyenR['sonuc']) === 'basari');
    });

    t('kilit: tutucu işlemi geri verdi', function () use ($tutucuR): void {
        esit('basarili', $tutucuR['sonuc']['sonuc'] ?? null);
    });

    t('kilit: share 2 için ödeme ve muhasebe aynası yok', function () use ($hayvanId, $donemId): void {
        $h = Db::one('SELECT id FROM shares WHERE animal_id = ? AND share_no = 2', [$hayvanId]) ?? [];
        esit(true, isset($h['id']));
        esit(0, (int)Db::val('SELECT COUNT(*) FROM payments WHERE share_id = ?', [$h['id']]));
        esit(0, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE period_id = ? AND source = 'hisse_tahsilat' AND source_id NOT IN (SELECT id FROM payments)", [$donemId]));
    });

    t('kilit: sonra share 2 hâlâ boş (müşteri, fiyat, ödenen yok)', function () use ($hayvanId): void {
        $h = Db::one('SELECT * FROM shares WHERE animal_id = ? AND share_no = 2', [$hayvanId]);
        esit(true, $h !== null);
        esit(null, $h['customer_id'] ?? null);
        yaklasik(0.0, (float)($h['price'] ?? -1));
        yaklasik(0.0, (float)($h['paid_amount'] ?? -1));
    });

    $aktifBolum = 'ana';

    // --- Yetim provası: share_no=3 sat, iptal et -----------------------
    echo "\n[Yetim Provası] share_no=3 · iptal ve muhasebe aynası\n";

    Animals::hisseSat($hayvanId, [
        'share_no'    => 3,
        'customer_id' => $musteriA,
        'price'       => 1000,
        'paid_amount' => 600,
    ]);
    $hisse3 = Db::one('SELECT * FROM shares WHERE animal_id = ? AND share_no = 3', [$hayvanId]) ?? [];
    $odeme3 = isset($hisse3['id']) ? Db::one('SELECT * FROM payments WHERE share_id = ?', [$hisse3['id']]) : null;

    t('yetim: share 3 satıldı; 1 ödeme ve 1 ayna yazıldı', function () use ($hisse3, $odeme3): void {
        esit(true, isset($hisse3['id']));
        esit(true, $odeme3 !== null);
        yaklasik(600.0, (float)($odeme3['amount'] ?? 0));
        esit(1, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE source = 'hisse_tahsilat' AND source_id = ?", [$odeme3['id'] ?? '']));
    });

    t('yetim: iptal öncesi ters yön özet 3 → 0', function (): void {
        $o = yetimOzetleri();
        ozetSifir($o, '3', 'aynasiz_odeme_sayisi', 'aynasiz_tutar');
    });

    $iptalSonuc = $gecici . DIRECTORY_SEPARATOR . 'iptal-' . $damga . '.json';
    $iptal = isciBaslat([
        'CK_WORKER_KIND' => 'iptal',
        'CK_TOKEN'       => $bilet,
        'CK_ANIMAL_ID'   => $hayvanId,
        'CK_SHARE_NO'    => '3',
    ], $iptalSonuc);
    $iptalR = isciBekle($iptal);

    t('yetim: iptal işçisi başarılı', function () use ($iptalR): void {
        esit('basari', $iptalR['sonuc']['sonuc'] ?? null);
    });

    t('yetim: hisse boşaldı (müşteri/fiyat/ödenen yok, aşama Kesimhane)', function () use ($hayvanId): void {
        $h = Db::one('SELECT * FROM shares WHERE animal_id = ? AND share_no = 3', [$hayvanId]) ?? [];
        esit(true, isset($h['id']));
        esit(null, $h['customer_id'] ?? null);
        yaklasik(0.0, (float)($h['price'] ?? -1));
        yaklasik(0.0, (float)($h['paid_amount'] ?? -1));
        esit('Kesimhane', $h['stage'] ?? null);
    });

    t('yetim: ödeme silindi', function () use ($hisse3): void {
        esit(0, (int)Db::val('SELECT COUNT(*) FROM payments WHERE share_id = ?', [$hisse3['id'] ?? '']));
    });

    t('yetim: muhasebe aynası silindi', function () use ($odeme3): void {
        esit(0, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE source = 'hisse_tahsilat' AND source_id = ?", [$odeme3['id'] ?? '']));
    });

    t('yetim: audit hisse_iptal silinen kimlikleri ve toplamı taşıyor', function () use ($hisse3, $odeme3): void {
        $kayit = Db::one("SELECT * FROM audit_log WHERE action = 'hisse_iptal' AND entity = 'shares' AND entity_id = ?", [$hisse3['id'] ?? '']);
        esit(true, $kayit !== null);
        $once = json_decode((string)($kayit['before_json'] ?? 'null'), true);
        esit([$odeme3['id'] ?? 'yok'], $once['silinen_odeme_idleri'] ?? null);
        yaklasik(600.0, (float)($once['silinen_odeme_toplami'] ?? 0));
    });

    t('yetim: iptal sonrası özet 1/2/3 → 0/0', function (): void {
        $o = yetimOzetleri();
        ozetSifir($o, '1', 'yetim_sayisi', 'yetim_tutar');
        ozetSifir($o, '2', 'yetim_sayisi', 'yetim_tutar');
        ozetSifir($o, '3', 'aynasiz_odeme_sayisi', 'aynasiz_tutar');
    });

    // --- Negatif kontrol: dedektör gerçekten görüyor mu? --------------
    $negatifMuhasebe = [];
    $negatifOdeme = null;

    t('negatif kontrol: dedektör sahte yetimleri görüyor', function () use (&$negatifMuhasebe, &$negatifOdeme, $donemId, $musteriB): void {
        $negatifMuhasebe = [Db::uuid(), Db::uuid()];
        $negatifOdeme = Db::uuid();
        Db::exec(
            "INSERT INTO accounting (id, period_id, type, category, amount, entry_date, description, source, source_id)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$negatifMuhasebe[0], $donemId, 'gelir', 'Negatif Kontrol', 123.45, Fmt::today(), 'negatif kontrol', 'hisse_tahsilat', Db::uuid()]
        );
        Db::exec(
            "INSERT INTO accounting (id, period_id, type, category, amount, entry_date, description, source, source_id)
             VALUES (?,?,?,?,?,?,?,?,?)",
            [$negatifMuhasebe[1], $donemId, 'gider', 'Negatif Kontrol', 50.00, Fmt::today(), 'negatif kontrol', 'hayvan_alim', Db::uuid()]
        );
        Db::exec(
            'INSERT INTO payments (id, period_id, customer_id, share_id, paid_at, amount, method, description)
             VALUES (?,?,?,NULL,?,?,?,?)',
            [$negatifOdeme, $donemId, $musteriB, Fmt::now(), 25.00, 'Nakit', 'negatif kontrol aynasız ödeme']
        );
        $o = yetimOzetleri();
        esit(1, (int)$o['1']['yetim_sayisi']);
        yaklasik(123.45, (float)$o['1']['yetim_tutar']);
        esit(1, (int)$o['2']['yetim_sayisi']);
        yaklasik(50.0, (float)$o['2']['yetim_tutar']);
        esit(1, (int)$o['3']['aynasiz_odeme_sayisi']);
        yaklasik(25.0, (float)$o['3']['aynasiz_tutar']);
    });

    t('negatif kontrol temizlendi: özet 1/2/3 → 0/0', function () use (&$negatifMuhasebe, &$negatifOdeme): void {
        foreach ($negatifMuhasebe as $id) {
            Db::exec('DELETE FROM accounting WHERE id = ?', [$id]);
        }
        if (is_string($negatifOdeme)) {
            Db::exec('DELETE FROM payments WHERE id = ?', [$negatifOdeme]);
        }
        $negatifMuhasebe = [];
        $negatifOdeme = null;
        $o = yetimOzetleri();
        ozetSifir($o, '1', 'yetim_sayisi', 'yetim_tutar');
        ozetSifir($o, '2', 'yetim_sayisi', 'yetim_tutar');
        ozetSifir($o, '3', 'aynasiz_odeme_sayisi', 'aynasiz_tutar');
    });

    // --- İkinci hayvan: alış aynası hayvan silinince kalmamalı -------
    t('ikinci hayvan: buy_price>0 ile eklendi, alış aynası 1', function () use (&$hayvan2Id, $damga): void {
        $h = Animals::ekle([
            'type'        => 'BBAS',
            'tag_no'      => 'ESZTEST-' . $damga . '-2',
            'buy_price'   => 777.77,
            'sale_price'  => 1400,
            'share_count' => 2,
        ]);
        $hayvan2Id = (string)$h['id'];
        esit(1, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE source = 'hayvan_alim' AND source_id = ?", [$hayvan2Id]));
    });

    t('ikinci hayvan: satmadan silindi; alış aynası kalmadı; özet 2 → 0/0', function () use (&$hayvan2Id): void {
        esit(true, is_string($hayvan2Id) && $hayvan2Id !== '');
        Animals::sil($hayvan2Id);
        esit(0, (int)Db::val('SELECT COUNT(*) FROM animals WHERE id = ?', [$hayvan2Id]));
        esit(0, (int)Db::val("SELECT COUNT(*) FROM accounting WHERE source = 'hayvan_alim' AND source_id = ?", [$hayvan2Id]));
        $o = yetimOzetleri();
        ozetSifir($o, '2', 'yetim_sayisi', 'yetim_tutar');
    });
} catch (Throwable $e) {
    $sayac['ana']['kaldi']++;
    $hatalar[] = 'Akış hatası → ' . guvenliMesaj($e->getMessage());
    echo "\n  ✗ Akış hatası: " . guvenliMesaj($e->getMessage()) . "\n";
} finally {
    // --- Temizlik: yabancı anahtar sırasıyla yalnız kendi tohum satırlarımız ---
    echo "\n[Temizlik]\n";
    try {
        if (is_string($donemId)) {
            Db::exec('DELETE FROM accounting WHERE period_id = ?', [$donemId]);
            Db::exec('DELETE FROM payments WHERE period_id = ?', [$donemId]);
            Db::exec('DELETE FROM shares WHERE animal_id IN (SELECT id FROM animals WHERE period_id = ?)', [$donemId]);
            Db::exec('DELETE FROM animals WHERE period_id = ?', [$donemId]);
        }
        if (is_string($kullaniciId)) {
            Db::exec('DELETE FROM sessions WHERE user_id = ?', [$kullaniciId]);
            Db::exec('DELETE FROM users WHERE id = ?', [$kullaniciId]);
        }
        if (is_string($bolgeId)) {
            Db::exec('DELETE FROM customers WHERE region_id = ?', [$bolgeId]);
            Db::exec('DELETE FROM regions WHERE id = ?', [$bolgeId]);
        }
        if (is_string($donemId)) {
            Db::exec('DELETE FROM periods WHERE id = ?', [$donemId]);
        }
        echo "  · Tohum satırları silindi (accounting → payments → shares → animals → sessions/users → customers → regions → periods).\n";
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
echo "ANA:                 GEÇTİ: {$sayac['ana']['gecti']}   KALDI: {$sayac['ana']['kaldi']}\n";
echo "KİLİT AŞIMI (ayrı):  GEÇTİ: {$sayac['kilit']['gecti']}   KALDI: {$sayac['kilit']['kaldi']}\n";
if ($hatalar !== []) {
    echo "\nBaşarısız:\n";
    foreach ($hatalar as $h) {
        echo " - {$h}\n";
    }
}
echo str_repeat('=', 52) . "\n";

exit($sayac['ana']['kaldi'] === 0 ? 0 : 1);
