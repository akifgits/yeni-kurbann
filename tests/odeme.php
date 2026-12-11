<?php
declare(strict_types=1);

/**
 * Ayrı ödeme ucu testleri (veritabanı gerektirmez).
 * Animals::odemeDurumu / odemeTutariDogrula ve uç doğrulaması.
 * Çalıştırma: php -c tests/php-test.ini tests/odeme.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/V.php';
require_once $kok . '/Animals.php';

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

echo "\n[Ödeme] Hisse ödeme durumu\n";

t('ödenen 0 → Bekliyor', function () {
    esit('Bekliyor', Animals::odemeDurumu(30000, 0));
});
t('kısmi ödeme → Kismi', function () {
    esit('Kismi', Animals::odemeDurumu(30000, 10000));
});
t('tam ödeme → Odendi', function () {
    esit('Odendi', Animals::odemeDurumu(30000, 30000));
});
t('1 kuruş eksik → Kismi', function () {
    esit('Kismi', Animals::odemeDurumu(30000, 29999.98));
});
t('1 kuruş tolerans → Odendi', function () {
    esit('Odendi', Animals::odemeDurumu(30000, 30000.01));
});
t('fazla ödeme → Odendi', function () {
    esit('Odendi', Animals::odemeDurumu(30000, 35000));
});

echo "\n[Ödeme] Tutar doğrulama\n";

t('geçerli kısmi ödeme tutarı aynen döner', function () {
    esit(10000.0, Animals::odemeTutariDogrula(30000, 0, 10000));
});
t('sıfır tutar 422', function () {
    esit(422, hataKodu(fn() => Animals::odemeTutariDogrula(30000, 0, 0)));
});
t('negatif tutar 422', function () {
    esit(422, hataKodu(fn() => Animals::odemeTutariDogrula(30000, 0, -5)));
});
t('tam ödenmiş hisse 409', function () {
    esit(409, hataKodu(fn() => Animals::odemeTutariDogrula(30000, 30000, 100)));
});
t('kalan bakiyeden büyük ödeme 422', function () {
    esit(422, hataKodu(fn() => Animals::odemeTutariDogrula(30000, 20000, 10001)));
});
t('kalan bakiyeye eşit ödeme kabul', function () {
    esit(10000.0, Animals::odemeTutariDogrula(30000, 20000, 10000));
});
t('1 kuruş fazla ödeme bakiyeye kırpılır', function () {
    esit(10000.0, Animals::odemeTutariDogrula(30000, 20000, 10000.01));
});
t('kuruş hassasiyeti korunur', function () {
    esit(1250.55, Animals::odemeTutariDogrula(3000, 500, 1250.55));
});
t('kayan nokta artığı bakiyeyi aşmaz', function () {
    esit(100.1, Animals::odemeTutariDogrula(100.1, 0, 100.1));
});

echo "\n[Ödeme] Ödeme yöntemleri\n";

t('şema ENUM ile aynı 5 yöntem', function () {
    esit(['Nakit', 'Havale', 'EFT', 'KrediKarti', 'Diger'], Animals::ODEME_YONTEMLERI);
});
t('tanınmayan yöntem reddedilir', function () {
    $v = V::make(['method' => 'Kripto']);
    $v->secim('method', 'Ödeme yöntemi', Animals::ODEME_YONTEMLERI);
    esit(false, $v->gecerliMi());
});
t('tanınan yöntem kabul', function () {
    $v = V::make(['method' => 'Havale']);
    $v->secim('method', 'Ödeme yöntemi', Animals::ODEME_YONTEMLERI);
    esit(true, $v->gecerliMi());
});

echo "\n[Ödeme] Uç gövde doğrulaması\n";

/** Rota gövdesi doğrulaması: Animals::odemeEkle içindeki V zinciri */
function govdeDogrula(array $govde): array
{
    return V::make($govde)
        ->zorunlu('amount', 'Ödeme tutarı')
        ->sayi('amount', 'Ödeme tutarı', 0.01)
        ->secim('method', 'Ödeme yöntemi', Animals::ODEME_YONTEMLERI)
        ->metin('description', 'Açıklama', 0, 255)
        ->dogrula();
}

t('tutar zorunlu', function () {
    esit(422, hataKodu(fn() => govdeDogrula(['method' => 'Nakit'])));
});
t('tutar sayı olmalı', function () {
    esit(422, hataKodu(fn() => govdeDogrula(['amount' => 'abc'])));
});
t('tutar 0,01 altı reddedilir', function () {
    esit(422, hataKodu(fn() => govdeDogrula(['amount' => 0.001])));
});
t('açıklama 255 karakteri aşamaz', function () {
    esit(422, hataKodu(fn() => govdeDogrula(['amount' => 100, 'description' => str_repeat('a', 256)])));
});
t('geçerli gövde kabul', function () {
    $v = govdeDogrula(['amount' => 5000, 'method' => 'EFT', 'description' => 'Tahsilat']);
    esit(5000, $v['amount']);
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
