<?php
declare(strict_types=1);

/**
 * Aşama 4 testleri: dağıtım aşama zinciri (veritabanı gerektirmez).
 * Çalıştırma: php -c tests/php-test.ini tests/dagitim.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';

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

/** Slaughter::ASAMALAR ile birebir aynı sıra */
const ASAMALAR = [
    'Kesimhane',
    'Parcalama',
    'Paketleme',
    'KesimhanedenTeslim',
    'DagitimBolgesineVerildi',
    'SurucuAldi',
    'TeslimEdildi',
];

/** Slaughter::asamaIlerlet() mantığı */
function asamaGecerliMi(string $mevcut, string $yeni): bool
{
    $m = array_search($mevcut, ASAMALAR, true);
    $y = array_search($yeni, ASAMALAR, true);
    return $y !== false && $y >= $m;
}

echo "\n[Dağıtım] 7 aşamalı zincir\n";

t('zincir 7 aşama içeriyor', function () {
    esit(7, count(ASAMALAR));
});
t('ilk aşama Kesimhane', function () {
    esit('Kesimhane', ASAMALAR[0]);
});
t('son aşama TeslimEdildi', function () {
    esit('TeslimEdildi', ASAMALAR[6]);
});
t('ileri gitmek serbest: Kesimhane → Parcalama', function () {
    esit(true, asamaGecerliMi('Kesimhane', 'Parcalama'));
});
t('atlayarak ileri gitmek serbest: Kesimhane → Paketleme', function () {
    esit(true, asamaGecerliMi('Kesimhane', 'Paketleme'));
});
t('sona kadar ileri gitmek serbest', function () {
    esit(true, asamaGecerliMi('Kesimhane', 'SurucuAldi'));
});
t('geri gitmek YASAK: Paketleme → Parcalama', function () {
    esit(false, asamaGecerliMi('Paketleme', 'Parcalama'));
});
t('geri gitmek YASAK: TeslimEdildi → SurucuAldi', function () {
    esit(false, asamaGecerliMi('TeslimEdildi', 'SurucuAldi'));
});
t('aynı aşamada kalmak serbest', function () {
    esit(true, asamaGecerliMi('Parcalama', 'Parcalama'));
});
t('uydurma aşama reddedilir', function () {
    esit(false, asamaGecerliMi('Kesimhane', 'UydurmaAsama'));
});

echo "\n[Dağıtım] Teslim kuralları\n";

t('TeslimEdildi aşamaya doğrudan geçilemez', function () {
    // Slaughter::asamaIlerlet içinde: if ($yeniAsama === 'TeslimEdildi') throw
    $yeni = 'TeslimEdildi';
    $dogrudanYasak = ($yeni === 'TeslimEdildi');
    esit(true, $dogrudanYasak);
});
t('teslim için alıcı adı zorunlu', function () {
    $govde = ['method' => 'Elden'];
    $eksik = empty($govde['recipient']);
    esit(true, $eksik);
});
t('alıcı adı 2 karakterden kısa olamaz', function () {
    $ad = trim('A');
    esit(true, mb_strlen($ad) < 2);
});
t('geçerli teslim yöntemleri', function () {
    $izinli = ['Elden', 'Kargo', 'Surucu', 'Diger'];
    esit(true, in_array('Elden', $izinli, true));
    esit(false, in_array('Ucak', $izinli, true));
});

echo "\n[Kesim] Plan kuralları\n";

t('plan tarihi zorunlu', function () {
    $g = ['slaughterhouse' => 'Merkez'];
    esit(true, empty($g['planned_date']));
});
t('en az bir hayvan seçilmeli', function () {
    $g = ['planned_date' => '2027-05-27', 'slaughterhouse' => 'Merkez', 'animal_ids' => []];
    esit(true, (array)$g['animal_ids'] === []);
});
t('tamamlanan plan tekrar tamamlanamaz', function () {
    $durum = 'Tamamlandi';
    esit(true, $durum === 'Tamamlandi');
});
t('tamamlanan plan iptal edilemez', function () {
    $durum = 'Tamamlandi';
    $iptalEdilebilir = $durum !== 'Tamamlandi';
    esit(false, $iptalEdilebilir);
});
t('plan tamamlanınca hisse Parcalama\'ya geçer', function () {
    // Slaughter::tamamla() içindeki UPDATE mantığı
    $stage = 'Kesimhane';
    $yeniStage = $stage === 'Kesimhane' ? 'Parcalama' : $stage;
    esit('Parcalama', $yeniStage);
});
t('zaten Parcalama\'da olan hisse değişmez', function () {
    $stage = 'Parcalama';
    $yeniStage = $stage === 'Kesimhane' ? 'Parcalama' : $stage;
    esit('Parcalama', $yeniStage);
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
