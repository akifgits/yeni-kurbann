<?php
declare(strict_types=1);

/**
 * Panel yapılacaklar listesi testleri (veritabanı gerektirmez).
 * Yalnız saf fonksiyonlar: gövde doğrulama, özet hesabı, bağlantı listesi.
 * Çalıştırma: php -c tests/php-test.ini tests/checklist.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/V.php';
require_once $kok . '/Checklist.php';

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
function hataKodu(callable $fn): int {
    try { $fn(); } catch (AppError $e) { return $e->httpKod; }
    return 0;
}

echo "\n[Yapılacaklar] Gövde doğrulama\n";

t('madde zorunlu', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula(['note' => 'x'])));
});
t('boş madde reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula(['item' => '   '])));
});
t('1 karakterlik madde reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula(['item' => 'a'])));
});
t('200 karakteri aşan madde reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula(['item' => str_repeat('a', 201)])));
});
t('500 karakteri aşan not reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula([
        'item' => 'Test', 'note' => str_repeat('a', 501),
    ])));
});
t('geçerli madde kırpılır', function () {
    $v = Checklist::govdeDogrula(['item' => '  Şifreyi değiştir  ']);
    esit('Şifreyi değiştir', $v['item']);
});
t('boş not null olur', function () {
    $v = Checklist::govdeDogrula(['item' => 'Test', 'note' => '   ']);
    esit(null, $v['note']);
});
t('tanınmayan bağlantı reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula([
        'item' => 'Test', 'link' => 'gizli-sayfa',
    ])));
});
t('tanınan bağlantı kabul', function () {
    $v = Checklist::govdeDogrula(['item' => 'Test', 'link' => 'bolgeler']);
    esit('bolgeler', $v['link']);
});
t('boş bağlantı null olur', function () {
    $v = Checklist::govdeDogrula(['item' => 'Test', 'link' => '']);
    esit(null, $v['link']);
});
t('kısmi güncellemede madde zorunlu değil', function () {
    $v = Checklist::govdeDogrula(['note' => 'yeni not'], true);
    esit(['note' => 'yeni not'], $v);
});
t('kısmi güncellemede boş madde yine reddedilir', function () {
    esit(422, hataKodu(fn() => Checklist::govdeDogrula(['item' => ''], true)));
});
t('bağlantı listesi uygulamadaki sayfalarla uyumlu', function () {
    foreach (['panel', 'bolgeler', 'musteriler', 'hayvanlar', 'hisseler',
              'odemeler', 'kesim', 'dagitim', 'muhasebe', 'raporlar',
              'kullanicilar', 'donem'] as $k) {
        if (!in_array($k, Checklist::LINKLER, true)) {
            throw new RuntimeException("eksik bağlantı: {$k}");
        }
    }
    esit(12, count(Checklist::LINKLER));
});

echo "\n[Yapılacaklar] Özet hesabı\n";

t('boş liste → yüzde 0', function () {
    esit(['toplam' => 0, 'acik' => 0, 'biten' => 0, 'yuzde' => 0], Checklist::ozetle([]));
});
t('hepsi açık', function () {
    $o = Checklist::ozetle([['done_at' => null], ['done_at' => null]]);
    esit(2, $o['toplam']); esit(0, $o['biten']); esit(2, $o['acik']); esit(0, $o['yuzde']);
});
t('yarısı bitmiş → yüzde 50', function () {
    $o = Checklist::ozetle([['done_at' => '2026-12-02 10:00:00'], ['done_at' => null]]);
    esit(1, $o['biten']); esit(1, $o['acik']); esit(50, $o['yuzde']);
});
t('hepsi bitmiş → yüzde 100', function () {
    $o = Checklist::ozetle([['done_at' => '2026-12-02 10:00:00']]);
    esit(100, $o['yuzde']); esit(0, $o['acik']);
});
t('dört maddede üç bitmiş → yüzde 75', function () {
    $o = Checklist::ozetle([
        ['done_at' => '2026-12-02 10:00:00'],
        ['done_at' => '2026-12-02 10:00:00'],
        ['done_at' => '2026-12-02 10:00:00'],
        ['done_at' => null],
    ]);
    esit(75, $o['yuzde']);
    esit(1, $o['acik']);
});
t('done_at boş metin bitmiş sayılmaz', function () {
    $o = Checklist::ozetle([['done_at' => ''], ['done_at' => null]]);
    esit(0, $o['biten']); esit(2, $o['acik']);
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
