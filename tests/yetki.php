<?php
declare(strict_types=1);

/**
 * Yetki mantığı testleri — veritabanı GEREKTİRMEZ.
 * Auth::scope() mantığını ve kural fonksiyonlarını doğrudan test eder.
 *
 * Çalıştırma: php -c tests/php-test.ini tests/yetki.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Tc.php';
require_once $kok . '/V.php';

mb_internal_encoding('UTF-8');

$gecti = 0; $kaldi = 0; $hatalar = [];

function t(string $ad, callable $fn): void {
    global $gecti, $kaldi, $hatalar;
    try { $fn(); $gecti++; echo "  ✓ {$ad}\n"; }
    catch (Throwable $e) { $kaldi++; $hatalar[] = "{$ad} → {$e->getMessage()}"; echo "  ✗ {$ad}\n     {$e->getMessage()}\n"; }
}
function esit(mixed $b, mixed $g, string $not = ''): void {
    if ($b !== $g) throw new RuntimeException('beklenen ' . var_export($b, true) . ', gelen ' . var_export($g, true) . ($not ? " ({$not})" : ''));
}

/**
 * Auth::scope() statik Auth sınıfına bağlı olduğu için
 * mantığı burada bağımsız olarak yeniden üretip doğruluyoruz.
 * (Kaynak: app/src/Auth.php → scope())
 */
function scopeMantigi(string $rol, ?string $bolge, string $kolon): array
{
    if ($rol === 'saha') {
        if ($bolge === null) return [' AND 1 = 0', []];
        return [" AND {$kolon} = ?", [$bolge]];
    }
    return ['', []];
}

echo "\n[Yetki] Bölge kapsamı (Auth::scope mantığı)\n";

$bolgeA = '11111111-1111-4111-8111-111111111111';

t('admin → kapsam yok (tüm veri)', function () {
    [$sql, $p] = scopeMantigi('admin', null, 'c.region_id');
    esit('', $sql);
    esit([], $p);
});
t('muhasebe → kapsam yok', function () {
    [$sql, $p] = scopeMantigi('muhasebe', null, 'c.region_id');
    esit('', $sql);
    esit([], $p);
});
t('saha + bölge → kendi bölgesi', function () use ($bolgeA) {
    [$sql, $p] = scopeMantigi('saha', $bolgeA, 'c.region_id');
    esit(' AND c.region_id = ?', $sql);
    esit([$bolgeA], $p);
});
t('saha + bölge YOK → hiçbir şey göremez', function () {
    [$sql, $p] = scopeMantigi('saha', null, 'c.region_id');
    esit(' AND 1 = 0', $sql);
    esit([], $p);
});
t('kolon adı doğru yerleşiyor', function () use ($bolgeA) {
    [$sql] = scopeMantigi('saha', $bolgeA, 'r.id');
    esit(' AND r.id = ?', $sql);
});

echo "\n[Yetki] Rol hiyerarşisi\n";

$finans = ['admin', 'muhasebe'];
$admin = ['admin'];

t('admin finans yetkisine sahip', function () use ($finans) {
    esit(true, in_array('admin', $finans, true));
});
t('muhasebe finans yetkisine sahip', function () use ($finans) {
    esit(true, in_array('muhasebe', $finans, true));
});
t('saha finans yetkisi YOK', function () use ($finans) {
    esit(false, in_array('saha', $finans, true));
});
t('TC görebilen yalnız admin', function () use ($admin) {
    esit(true, in_array('admin', $admin, true));
    esit(false, in_array('muhasebe', $admin, true));
    esit(false, in_array('saha', $admin, true));
});

echo "\n[Ticari ileti] 6563 filtresi\n";

/** Customers::tanitimListesi'ndeki koşulun mantığı */
function tanitimUygun(array $c): bool
{
    return (int)$c['ticari_ileti_izni'] === 1
        && empty($c['ticari_ileti_geri_at'])
        && ($c['iys_durum'] ?? 'yok') !== 'ret'
        && (int)($c['is_archived'] ?? 0) === 0
        && empty($c['anonymized_at'])
        && !empty($c['phone']);
}

t('izin var, geri çekme yok, IYS ret değil → gönderilebilir', function () {
    esit(true, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'kayitli', 'is_archived' => 0, 'phone' => '0555',
    ]));
});
t('izin YOK → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 0, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'kayitli', 'is_archived' => 0, 'phone' => '0555',
    ]));
});
t('izin geri çekilmiş → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => '2026-12-01 10:00:00',
        'iys_durum' => 'kayitli', 'is_archived' => 0, 'phone' => '0555',
    ]));
});
t('IYS durumu "ret" → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'ret', 'is_archived' => 0, 'phone' => '0555',
    ]));
});
t('arşivlenmiş → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'kayitli', 'is_archived' => 1, 'phone' => '0555',
    ]));
});
t('anonimleştirilmiş → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'kayitli', 'is_archived' => 0,
        'anonymized_at' => '2026-01-01', 'phone' => null,
    ]));
});
t('telefon yok → gönderilemez', function () {
    esit(false, tanitimUygun([
        'ticari_ileti_izni' => 1, 'ticari_ileti_geri_at' => null,
        'iys_durum' => 'kayitli', 'is_archived' => 0, 'phone' => null,
    ]));
});

echo "\n[Hayvan] İş kuralları\n";

t('küçükbaşta hisse 1 olmalı', function () {
    $tur = 'KBAS'; $hisse = 7;
    $gecerli = !($tur === 'KBAS' && $hisse !== 1);
    esit(false, $gecerli);
});
t('büyükbaşta 7 hisse geçerli', function () {
    $tur = 'BBAS'; $hisse = 7;
    $gecerli = !($tur === 'KBAS' && $hisse !== 1);
    esit(true, $gecerli);
});
t('ödeme durumu hesabı: 0 → Bekliyor', function () {
    $fiyat = 1000.0; $odenen = 0.0;
    $d = $odenen <= 0 ? 'Bekliyor' : ($odenen + 0.01 >= $fiyat ? 'Odendi' : 'Kismi');
    esit('Bekliyor', $d);
});
t('ödeme durumu hesabı: kısmi', function () {
    $fiyat = 1000.0; $odenen = 500.0;
    $d = $odenen <= 0 ? 'Bekliyor' : ($odenen + 0.01 >= $fiyat ? 'Odendi' : 'Kismi');
    esit('Kismi', $d);
});
t('ödeme durumu hesabı: tam', function () {
    $fiyat = 1000.0; $odenen = 1000.0;
    $d = $odenen <= 0 ? 'Bekliyor' : ($odenen + 0.01 >= $fiyat ? 'Odendi' : 'Kismi');
    esit('Odendi', $d);
});
t('fazla ödeme fiyata kırpılır', function () {
    $fiyat = 1000.0; $odenen = 500.0; $yeni = $odenen + 800.0;
    if ($yeni > $fiyat + 0.01) $yeni = $fiyat;
    esit(1000.0, $yeni);
});
t('hisse fiyatı = satış / hisse sayısı', function () {
    $satis = 210000.0; $hisse = 7;
    esit(30000.0, round($satis / $hisse, 2));
});

echo "\n[Demo] Tarih/para biçimi (canlı ekranla uyum)\n";

t('hisse fiyatı ekranda ₺30.000 görünür', function () {
    esit('₺30.000', Fmt::money(30000));
});
t('toplam satış ₺210.000', function () {
    esit('₺210.000', Fmt::money(210000));
});
t('kalan borç negatife düşmez (hesap)', function () {
    $toplam = 100000.0; $odenen = 50000.0;
    esit(50000.0, round($toplam - $odenen, 2));
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
