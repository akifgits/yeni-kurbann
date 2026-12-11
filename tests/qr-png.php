<?php
declare(strict_types=1);

/**
 * QR doğrulama yardımcısı: SVG'yi bağımsız araçlarla test edilecek PNG'ye çevirir.
 *
 * Kullanım:
 *   php -c tests/php-test.ini tests/qr-png.php "metin" cikti.png
 *
 * Amaç: gerçek telefon taraması için görüntü üretmek.
 * Bu dosya üretim kodu değildir.
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Qr.php';

$metin = $argv[1] ?? 'https://ornek.com/etiket/TEST';
$cikti = $argv[2] ?? 'qr.png';

$m = Qr::matris($metin);
$n = count($m);

// Ölçek: her modül 10 px, 4 modül kenar boşluğu
$olcek = 10;
$kenar = 4;
$boyut = ($n + $kenar * 2) * $olcek;

// PPM (P6) üret — PIL/ImageMagick olmadan da açılır
$baslik = "P6\n{$boyut} {$boyut}\n255\n";
$govde = '';

for ($y = 0; $y < $boyut; $y++) {
    for ($x = 0; $x < $boyut; $x++) {
        $mx = intdiv($x, $olcek) - $kenar;
        $my = intdiv($y, $olcek) - $kenar;
        $koyu = ($mx >= 0 && $my >= 0 && $mx < $n && $my < $n && $m[$my][$mx] === 1);
        $v = $koyu ? 0 : 255;
        $govde .= chr($v) . chr($v) . chr($v);
    }
}

$ppm = $cikti . '.ppm';
file_put_contents($ppm, $baslik . $govde);

echo "Metin   : {$metin}\n";
echo "Matris  : {$n}x{$n} (sürüm " . intdiv($n - 17, 4) . ")\n";
echo "Görüntü : {$boyut}x{$boyut} px → {$ppm}\n";
echo "\nBu dosyayı açıp telefonla tarayın:\n";
echo "  start {$ppm}\n";
echo "\nDİKKAT: Gerçek tarama yapılmadan QR üretimi 'doğrulandı' sayılamaz.\n";

// SVG de yaz (tarayıcıda açmak için)
file_put_contents($cikti . '.svg', Qr::svg($metin, 600, 4));
echo "SVG     : {$cikti}.svg (tarayıcıda açılabilir)\n";
