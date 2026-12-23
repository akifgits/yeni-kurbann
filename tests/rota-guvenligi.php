<?php
declare(strict_types=1);

/**
 * Yönlendirici güvenlik testi — her rota kayıtlı mı ve varsayılan korumalı mı?
 *
 * Bu test, "Auth::require() unutuldu" sınıfı hataları yakalar.
 * Çalıştırma: php -c tests/php-test.ini tests/rota-guvenligi.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';

mb_internal_encoding('UTF-8');

$gecti = 0; $kaldi = 0; $hatalar = [];
function t(string $ad, callable $fn): void {
    global $gecti, $kaldi, $hatalar;
    try { $fn(); $gecti++; echo "  ✓ {$ad}\n"; }
    catch (Throwable $e) { $kaldi++; $hatalar[] = "{$ad} → {$e->getMessage()}"; echo "  ✗ {$ad}\n     {$e->getMessage()}\n"; }
}
function esit(mixed $b, mixed $g): void {
    if ($b !== $g) throw new RuntimeException('beklenen ' . var_export($b, true) . ', gelen ' . var_export($g, true));
}

/** Reflection ile rota listesini al */
function rotalariAl(Api $api): array
{
    $r = new ReflectionProperty(Api::class, 'rotalar');
    $r->setAccessible(true);
    return $r->getValue($api);
}

/** Kaynak dosyalardan $acik=true kullanan rotaları bul */
function acikRotalar(): array
{
    $dizin = dirname(__DIR__) . '/app/api';
    $acik = [];
    foreach (glob($dizin . '/*.php') as $f) {
        $icerik = file_get_contents($f);
        // $api->post('/giris', ..., true);
        if (preg_match_all(
            '/\$api->(?:get|post|put|delete)\(\s*[\'"]([^\'"]+)[\'"].*?,\s*true\s*\)\s*;/s',
            $icerik,
            $m
        )) {
            foreach ($m[1] as $yol) {
                $acik[] = $yol;
            }
        }
    }
    return $acik;
}

/** Kaynak dosyalardan tüm rota yollarını çıkar */
function tumRotalar(): array
{
    $dizin = dirname(__DIR__) . '/app/api';
    $yollar = [];
    foreach (glob($dizin . '/*.php') as $f) {
        $icerik = file_get_contents($f);
        if (preg_match_all(
            '/\$api->(get|post|put|delete)\(\s*[\'"]([^\'"]+)[\'"]/',
            $icerik,
            $m,
            PREG_SET_ORDER
        )) {
            foreach ($m as $e) {
                $yollar[] = strtoupper($e[1]) . ' /api' . $e[2];
            }
        }
    }
    return $yollar;
}

echo "\n[Rota Güvenliği] Kayıt ve varsayılan koruma\n";

$tum = tumRotalar();
$acik = acikRotalar();

t('rota listesi okunabiliyor', function () use ($tum) {
    esit(true, count($tum) > 50);
});
t('toplam rota sayısı 60+', function () use ($tum) {
    esit(true, count($tum) >= 60);
});

echo "\n[Rota Güvenliği] Açık rotalar (beyaz liste)\n";

t('yalnız 3 rota açık: /saglik, /giris ve /public/hisse', function () use ($acik) {
    sort($acik);
    $beklenen = ['/giris', '/saglik', '/public/hisse'];
    sort($beklenen);
    esit($beklenen, $acik);
});
t('/saglik açık listede', function () use ($acik) {
    esit(true, in_array('/saglik', $acik, true));
});
t('/giris açık listede', function () use ($acik) {
    esit(true, in_array('/giris', $acik, true));
});
t('/public/hisse açık listede (imzalı bağlantı, hesap gerekmez)', function () use ($acik) {
    esit(true, in_array('/public/hisse', $acik, true));
});
t('/public/hisse yalnız GET: yazma rotası yok', function () {
    $kaynak = file_get_contents(dirname(__DIR__) . '/app/api/routes-misafir.php');
    if ($kaynak === false) throw new RuntimeException('routes-misafir.php okunamadı');
    esit(1, preg_match_all('/\$api->get\(\s*[\'"]\/public\/hisse[\'"]/', $kaynak));
    esit(0, preg_match('/\$api->(post|put|delete)\(/', $kaynak));
});
t('/public/hisse kaynağı veri yazmıyor (yalnız okuma)', function () {
    $kaynak = file_get_contents(dirname(__DIR__) . '/app/api/routes-misafir.php');
    if ($kaynak === false) throw new RuntimeException('routes-misafir.php okunamadı');
    esit(0, preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE)\b/i', $kaynak));
});

echo "\n[Rota Güvenliği] Daha önce açık kalmış uçlar KAPALI mı?\n";

$kritik = [
    '/etiket/{shareId}',
    '/etiket/{shareId}/qr',
    '/etiket/{shareId}/yazdir',
    '/musteriler',
    '/musteriler/{id}',
    '/hayvanlar',
    '/kullanicilar',
    '/muhasebe',
    '/rapor/ozet',
    '/tanitim-listesi',
    '/musteriler/anonim-adaylar',
    '/musteriler/{id}/anonimlestir',
    '/dagitim',
    '/kesim-planlari',
    '/admin/yedek',
    '/regions/excel',
    '/qr.png',
];

foreach ($kritik as $yol) {
    t("{$yol} açık DEĞİL (giriş zorunlu)", function () use ($acik, $yol) {
        esit(false, in_array($yol, $acik, true));
    });
}

echo "\n[Rota Güvenliği] Merkezî kontrol mekanizması\n";

t('Api::calistir() Auth::require çağırıyor', function () {
    $kaynak = file_get_contents(dirname(__DIR__) . '/app/src/Api.php');
    esit(true, str_contains($kaynak, 'Auth::require()'));
});
t('koruma $acik bayrağına bağlı', function () {
    $kaynak = file_get_contents(dirname(__DIR__) . '/app/src/Api.php');
    esit(true, str_contains($kaynak, "!\$r['acik']"));
});
t('rota dizisi acik alanı taşıyor', function () {
    $api = new Api('/api');
    $api->get('/test-korumali', static fn() => ['ok' => true]);
    $api->get('/test-acik', static fn() => ['ok' => true], true);
    $rotalar = rotalariAl($api);

    $korumali = null;
    $acikR = null;
    foreach ($rotalar as $r) {
        if ($r['desen'] === '#^/api/test-korumali$#u') $korumali = $r;
        if ($r['desen'] === '#^/api/test-acik$#u') $acikR = $r;
    }
    if ($korumali === null || $acikR === null) throw new RuntimeException('rotalar kaydedilmedi');
    esit(false, $korumali['acik']);
    esit(true, $acikR['acik']);
});
t('varsayılan açık=false', function () {
    $api = new Api('/api');
    $api->post('/varsayilan', static fn() => ['ok' => true]);
    $rotalar = rotalariAl($api);
    esit(false, $rotalar[0]['acik']);
});

echo "\n[Rota Güvenliği] Desen eşleşmesi\n";

t('{id} deseni rakamları yakalar', function () {
    $api = new Api('/api');
    $api->get('/musteriler/{id}', static fn($p) => $p);
    $rotalar = rotalariAl($api);
    esit(1, preg_match($rotalar[0]['desen'], '/api/musteriler/abc-123'));
});
t('desen fazla bölümü YAKALAMAZ', function () {
    $api = new Api('/api');
    $api->get('/musteriler/{id}', static fn($p) => $p);
    $rotalar = rotalariAl($api);
    esit(0, preg_match($rotalar[0]['desen'], '/api/musteriler/abc/extra'));
});
t('iki parametreli desen', function () {
    $api = new Api('/api');
    $api->delete('/bolgeler/{id}/suruculer/{surucu}', static fn($p) => $p);
    $rotalar = rotalariAl($api);
    esit(1, preg_match($rotalar[0]['desen'], '/api/bolgeler/b1/suruculer/s1'));
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
