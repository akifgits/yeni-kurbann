<?php
declare(strict_types=1);

/**
 * Hisse satışı yarışı + iptal muhasebesi testleri (veritabanı gerektirmez).
 * Kaynak deseni doğrular: kilit sırası ve muhasebe aynası silme sırası.
 * Çalıştırma: php tests/hisse-dogruluk.php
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
/** $bas..$bit arasındaki kaynak bölümü */
function bolum(string $kaynak, string $bas, string $bit): string {
    $b = strpos($kaynak, $bas);
    if ($b === false) throw new RuntimeException("başlangıç bulunamadı: {$bas}");
    $e = strpos($kaynak, $bit, $b);
    if ($e === false) throw new RuntimeException("bitiş bulunamadı: {$bit}");
    return substr($kaynak, $b, $e - $b);
}
/** İlk parça ikinci parçadan önce mi? */
function once(string $onceki, string $sonraki, string $parca): bool {
    $a = strpos($parca, $onceki);
    $b = strpos($parca, $sonraki);
    return $a !== false && $b !== false && $a < $b;
}
/** $onceki işaretinden sonra $sonraki geliyor mu? (aynı metnin tx içi tekrarını bulur) */
function sonraOnce(string $onceki, string $sonraki, string $parca): bool {
    $a = strpos($parca, $onceki);
    if ($a === false) return false;
    return strpos($parca, $sonraki, $a + strlen($onceki)) !== false;
}

$kaynak = file_get_contents($kok . '/Animals.php');
if ($kaynak === false) throw new RuntimeException('Animals.php okunamadı');

echo "\n[Hisse Satış] Çift satış kilidi\n";

t('hisseSat FOR UPDATE içeriyor', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseSat', 'function hisseIptal');
    esit(true, str_contains($p, 'FOR UPDATE'));
});
t('kilit transaction içinde ve UPDATEten önce', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseSat', 'function hisseIptal');
    esit(true, once('Db::tx', 'FOR UPDATE', $p));
    esit(true, once('FOR UPDATE', 'UPDATE shares SET customer_id', $p));
});
t('dolu hisse kontrolü kilitten sonra, 409 mesajı aynı', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseSat', 'function hisseIptal');
    esit(true, once('FOR UPDATE', 'zaten satılmış', $p));
    esit(true, str_contains($p, "throw new AppError('Bu hisse zaten satılmış.', 409)"));
});

echo "\n[Hisse İptal] Muhasebe aynası\n";

t('ödeme idleri payments silinmeden önce alınıyor', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseIptal', 'function odemeDurumu');
    esit(true, once('Db::tx', 'SELECT id, amount FROM payments', $p));
    esit(true, once('SELECT id, amount FROM payments', "DELETE FROM accounting WHERE source = 'hisse_tahsilat'", $p));
    esit(true, once("DELETE FROM accounting WHERE source = 'hisse_tahsilat'", 'DELETE FROM payments', $p));
});
t('iptal share kilidi payments seçiminden önce (aynı tx)', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseIptal', 'function odemeDurumu');
    esit(true, once('Db::tx', 'SELECT * FROM shares WHERE animal_id = ? AND share_no = ? FOR UPDATE', $p));
    esit(true, once('SELECT * FROM shares WHERE animal_id = ? AND share_no = ? FOR UPDATE', 'SELECT id, amount FROM payments WHERE share_id = ? AND period_id = ? FOR UPDATE', $p));
    esit(true, once('SELECT id, amount FROM payments WHERE share_id = ? AND period_id = ? FOR UPDATE', "DELETE FROM accounting WHERE source = 'hisse_tahsilat'", $p));
});
t('iptal kontrolleri kilit altında yeniden doğrulanıyor', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseIptal', 'function odemeDurumu');
    esit(true, substr_count($p, "'Bu hisse zaten boş.', 409") >= 2);
    esit(true, substr_count($p, "'Teslimat başlamış hisse iptal edilemez.', 409") >= 2);
});
t('iptal auditinde silinen ödemeler before detayında', function () use ($kaynak) {
    $p = bolum($kaynak, 'function hisseIptal', 'function odemeDurumu');
    esit(true, str_contains($p, "'silinen_odeme_idleri'"));
    esit(true, str_contains($p, "'silinen_odeme_toplami'"));
});

echo "\n[Hayvan Sil] Alış gideri aynası\n";

t('hayvan_alim aynası hayvan silinmeden önce siliniyor', function () use ($kaynak) {
    $p = bolum($kaynak, 'function sil(', 'function hisseSat');
    esit(true, once('Db::tx', "DELETE FROM accounting WHERE source = 'hayvan_alim'", $p));
    esit(true, once("DELETE FROM accounting WHERE source = 'hayvan_alim'", 'DELETE FROM animals', $p));
});
t('sil() hayvanı kilitleyip sayacı tx içinde yeniden sayıyor', function () use ($kaynak) {
    $p = bolum($kaynak, 'function sil(', 'function hisseSat');
    esit(true, once('Db::tx', 'SELECT id FROM animals WHERE id = ? FOR UPDATE', $p));
    esit(true, sonraOnce('SELECT id FROM animals WHERE id = ? FOR UPDATE', 'SELECT id FROM shares WHERE animal_id = ? FOR UPDATE', $p));
    esit(true, sonraOnce('SELECT id FROM animals WHERE id = ? FOR UPDATE', 'SELECT COUNT(*) FROM shares WHERE animal_id = ? AND customer_id IS NOT NULL', $p));
    esit(true, sonraOnce('SELECT id FROM animals WHERE id = ? FOR UPDATE', "DELETE FROM accounting WHERE source = 'hayvan_alim'", $p));
    esit(true, substr_count($p, 'satılmış hissesi var') >= 2);
});
t('hayvan_sil auditinde alış tutarı ve satılan hisse bilgisi', function () use ($kaynak) {
    $p = bolum($kaynak, 'function sil(', 'function hisseSat');
    esit(true, str_contains($p, "'alis_muhasebe_tutari'"));
    esit(true, str_contains($p, "'satilan_hisse' => \$kilitliSatilan"));
});

echo "\n[Yetim Kontrol SQL] Salt SELECT\n";

$sqlYolu = dirname(__DIR__) . '/deploy/muhasebe-yetim-kontrol.sql';
t('dosya iki kaynağı da tarıyor', function () use ($sqlYolu) {
    $sql = file_get_contents($sqlYolu);
    if ($sql === false) throw new RuntimeException('SQL dosyası okunamadı');
    esit(true, str_contains($sql, "'hisse_tahsilat'") && str_contains($sql, 'LEFT JOIN payments'));
    esit(true, str_contains($sql, "'hayvan_alim'") && str_contains($sql, 'LEFT JOIN animals'));
    esit(true, str_contains($sql, 'LIMIT 20'));
});
t('dosyada yazma komutu yok', function () use ($sqlYolu) {
    $sql = file_get_contents($sqlYolu);
    if ($sql === false) throw new RuntimeException('SQL dosyası okunamadı');
    esit(0, preg_match('/\b(DELETE|UPDATE|INSERT|DROP|ALTER|TRUNCATE)\b/i', $sql));
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
