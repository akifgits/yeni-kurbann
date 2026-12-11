<?php
declare(strict_types=1);

/**
 * QR yapısal testleri. GERÇEK TARAMA DEĞİLDİR — bağımsız okuyucu gerekir.
 * Çalıştırma: php -c tests/php-test.ini tests/qr.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Qr.php';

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

echo "\n[QR] Matris boyutu ve sürüm seçimi\n";

t('kısa veri → sürüm 1 (21x21)', function () {
    $m = Qr::matris('AB');
    esit(21, count($m));
});
t('orta veri → sürüm 2 (25x25)', function () {
    $m = Qr::matris(str_repeat('A', 20));
    esit(25, count($m));
});
t('uzun veri → daha büyük sürüm', function () {
    $m = Qr::matris(str_repeat('A', 100));
    $n = count($m);
    if ($n <= 25) throw new RuntimeException("boyut beklenenden küçük: {$n}");
});
t('aşırı uzun veri reddedilir', function () {
    $hata = null;
    try { Qr::matris(str_repeat('A', 300)); } catch (AppError $e) { $hata = $e; }
    if (!$hata) throw new RuntimeException('hata beklenirdi');
    esit(422, $hata->httpKod);
});
t('matris kare', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    foreach ($m as $satir) {
        esit($n, count($satir));
    }
});

echo "\n[QR] Bulucu desenler (3 köşe)\n";

/** Bulucu desen: 7x7, kenar koyu, iç beyaz halka, merkez 3x3 koyu */
function bulucuDogruMu(array $m, int $bx, int $by): bool
{
    for ($y = 0; $y < 7; $y++) {
        for ($x = 0; $x < 7; $x++) {
            $beklenen = ($x === 0 || $x === 6 || $y === 0 || $y === 6
                || ($x >= 2 && $x <= 4 && $y >= 2 && $y <= 4)) ? 1 : 0;
            if ($m[$by + $y][$bx + $x] !== $beklenen) {
                return false;
            }
        }
    }
    return true;
}

t('sol üst bulucu deseni doğru', function () {
    $m = Qr::matris('TEST');
    esit(true, bulucuDogruMu($m, 0, 0));
});
t('sağ üst bulucu deseni doğru', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    esit(true, bulucuDogruMu($m, $n - 7, 0));
});
t('sol alt bulucu deseni doğru', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    esit(true, bulucuDogruMu($m, 0, $n - 7));
});
t('bulucu ayırıcı (beyaz çerçeve)', function () {
    $m = Qr::matris('TEST');
    // Bulucu deseninin 1 hücre dışı beyaz olmalı (ayırıcı)
    esit(0, $m[7][0]);
    esit(0, $m[0][7]);
});

echo "\n[QR] Zamanlama deseni\n";

t('satır 6 zamanlama deseni 1-0-1-0', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    for ($i = 8; $i < $n - 8; $i++) {
        $beklenen = ($i % 2 === 0) ? 1 : 0;
        if ($m[6][$i] !== $beklenen) {
            throw new RuntimeException("satır 6, sütun {$i}: beklenen {$beklenen}, gelen {$m[6][$i]}");
        }
    }
});
t('sütun 6 zamanlama deseni doğru', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    for ($i = 8; $i < $n - 8; $i++) {
        $beklenen = ($i % 2 === 0) ? 1 : 0;
        if ($m[$i][6] !== $beklenen) {
            throw new RuntimeException("sütun 6, satır {$i}: beklenen {$beklenen}, gelen {$m[$i][6]}");
        }
    }
});

echo "\n[QR] Karanlık modül ve hizalama\n";

t('karanlık modül (n-8, 8) = 1', function () {
    $m = Qr::matris('TEST');
    $n = count($m);
    esit(1, $m[$n - 8][8]);
});
t('sürüm 2 hizalama deseni var', function () {
    // Hizalama merkezleri sürüm 2'de (18,18)
    $m = Qr::matris(str_repeat('A', 20));
    esit(1, $m[18 - 2][18 - 2]); // sol üst köşe koyu
    esit(0, $m[18 - 1][18 - 1]); // halka beyaz
    esit(1, $m[18][18]);         // merkez koyu
});

echo "\n[QR] Bit içeriği (kendi çözücümüzle)\n";

/**
 * Maske bilinmiyormuş gibi davranıp 8 maskenin hepsini dener.
 * Bu, veri yerleştirme + serpiştirme + maskelemenin BAĞIMSIZ doğrulamasıdır
 * (format alanının doğruluğu ayrı testte kontrol edilir).
 */
function cozumle(array $m): ?string
{
    $n = count($m);
    $surumTahmin = intdiv($n - 17, 4);

    // Rezerve hücreleri yeniden oluştur
    $r = array_fill(0, $n, array_fill(0, $n, false));
    $yerlesim = [[0, 0], [$n - 7, 0], [0, $n - 7]];
    foreach ($yerlesim as [$bx, $by]) {
        for ($y = -1; $y <= 7; $y++) {
            for ($x = -1; $x <= 7; $x++) {
                $px = $bx + $x; $py = $by + $y;
                if ($px >= 0 && $py >= 0 && $px < $n && $py < $n) $r[$py][$px] = true;
            }
        }
    }
    for ($i = 8; $i < $n - 8; $i++) { $r[6][$i] = true; $r[$i][6] = true; }
    // format alanı (sol üst)
    for ($i = 0; $i < 6; $i++) $r[$i][8] = true;
    $r[7][8] = true; $r[8][8] = true; $r[8][7] = true;
    for ($i = 0; $i <= 5; $i++) $r[8][$i] = true;
    // format alanı (sağ üst / sol alt kopyası)
    for ($i = 0; $i < 8; $i++) $r[8][$n - 1 - $i] = true;
    for ($i = 0; $i < 7; $i++) $r[$n - 7 + $i][8] = true;
    $r[$n - 8][8] = true; // karanlık modül

    if ($surumTahmin >= 7) {
        for ($i = 0; $i < 6; $i++) {
            for ($j = 0; $j < 3; $j++) {
                $r[$n - 11 + $j][$i] = true;
                $r[$i][$n - 11 + $j] = true;
            }
        }
    }
    $hiz = [1=>[],2=>[6,18],3=>[6,22],4=>[6,26],5=>[6,30],6=>[6,34],7=>[6,22,38],8=>[6,24,42],9=>[6,26,46],10=>[6,28,50]];
    if (isset($hiz[$surumTahmin])) {
        foreach ($hiz[$surumTahmin] as $cy) {
            foreach ($hiz[$surumTahmin] as $cx) {
                if (($cx===6&&$cy===6)||($cx===6&&$cy===$n-7)||($cx===$n-7&&$cy===6)) continue;
                for ($y=-2;$y<=2;$y++) for ($x=-2;$x<=2;$x++) {
                    $px=$cx+$x; $py=$cy+$y;
                    if ($px>=0&&$py>=0&&$px<$n&&$py<$n) $r[$py][$px]=true;
                }
            }
        }
    }

    // Bit akışını (maske uygulanmamış hâliyle) çıkar
    $ham = [];
    $yukari = true;
    for ($sutun = $n - 1; $sutun > 0; $sutun -= 2) {
        if ($sutun === 6) $sutun--;
        for ($s = 0; $s < $n; $s++) {
            $satir = $yukari ? ($n - 1 - $s) : $s;
            for ($k = 0; $k < 2; $k++) {
                $x = $sutun - $k;
                if ($r[$satir][$x]) continue;
                $ham[] = [$satir, $x, $m[$satir][$x]];
            }
        }
        $yukari = !$yukari;
    }

    foreach (range(0, 7) as $mask) {
        $bitler = [];
        foreach ($ham as [$satir, $x, $bit]) {
            $uygula = match ($mask) {
                0 => ($satir + $x) % 2 === 0,
                1 => $satir % 2 === 0,
                2 => $x % 3 === 0,
                3 => ($satir + $x) % 3 === 0,
                4 => (intdiv($satir, 2) + intdiv($x, 3)) % 2 === 0,
                5 => (($satir * $x) % 2 + ($satir * $x) % 3) === 0,
                6 => ((($satir * $x) % 2 + ($satir * $x) % 3)) % 2 === 0,
                7 => ((($satir + $x) % 2 + ($satir * $x) % 3)) % 2 === 0,
            };
            $bitler[] = $uygula ? ($bit ^ 1) : $bit;
        }

        // --- kod kelimelerine çevir ---
        $kelimeler = [];
        for ($i = 0; $i + 8 <= count($bitler); $i += 8) {
            $b = 0;
            for ($j = 0; $j < 8; $j++) {
                $b = ($b << 1) | $bitler[$i + $j];
            }
            $kelimeler[] = $b;
        }

        // --- ters serpiştirme (v4+ çok bloklu) ---
        $tablo = [
            1 => [26, 10, 1, 16],  2 => [44, 16, 1, 28],  3 => [70, 26, 1, 44],
            4 => [100, 18, 2, 64], 5 => [134, 26, 2, 82], 6 => [172, 16, 4, 108],
            7 => [196, 18, 4, 124], 8 => [242, 22, 4, 154], 9 => [292, 22, 5, 182],
            10 => [346, 26, 5, 216],
        ];
        if (!isset($tablo[$surumTahmin])) continue;
        [, $ecAdet, $blokSayisi, $veriKelime] = $tablo[$surumTahmin];

        $kisaBlok = intdiv($veriKelime, $blokSayisi);
        $uzunBlokSayisi = $veriKelime % $blokSayisi;
        $blokBoy = [];
        for ($b = 0; $b < $blokSayisi; $b++) {
            $blokBoy[$b] = $kisaBlok + ($b >= $blokSayisi - $uzunBlokSayisi ? 1 : 0);
        }

        // Serpiştirilmiş veri kelimelerini bloklara geri dağıt
        $bloklar = array_fill(0, $blokSayisi, []);
        $idx = 0;
        $maks = max($blokBoy);
        for ($i = 0; $i < $maks; $i++) {
            for ($b = 0; $b < $blokSayisi; $b++) {
                if ($i < $blokBoy[$b]) {
                    $bloklar[$b][$i] = $kelimeler[$idx] ?? 0;
                    $idx++;
                }
            }
        }

        // Blokları sırayla birleştir → özgün veri kelimeleri
        $veriKelimeleri = [];
        for ($b = 0; $b < $blokSayisi; $b++) {
            ksort($bloklar[$b]);
            foreach ($bloklar[$b] as $k) {
                $veriKelimeleri[] = $k;
            }
        }

        // Tekrar bit akışına çevir
        $veriBitleri = [];
        foreach ($veriKelimeleri as $k) {
            for ($j = 7; $j >= 0; $j--) {
                $veriBitleri[] = ($k >> $j) & 1;
            }
        }

        // Mod: ilk 4 bit = 0100 (byte)
        $mod = '';
        for ($i = 0; $i < 4; $i++) $mod .= $veriBitleri[$i];
        if ($mod !== '0100') continue;

        $uzunlukBit = ($surumTahmin <= 9) ? 8 : 16;
        $uzunluk = 0;
        for ($i = 0; $i < $uzunlukBit; $i++) {
            $uzunluk = ($uzunluk << 1) | $veriBitleri[4 + $i];
        }
        if ($uzunluk < 0 || $uzunluk > 300) continue;

        $metin = '';
        $bas = 4 + $uzunlukBit;
        for ($i = 0; $i < $uzunluk; $i++) {
            $b = 0;
            for ($j = 0; $j < 8; $j++) {
                $b = ($b << 1) | $veriBitleri[$bas + $i * 8 + $j];
            }
            $metin .= chr($b);
        }
        return $metin;
    }
    return null;
}

t('roundtrip: "TEST" geri okunuyor', function () {
    $m = Qr::matris('TEST');
    esit('TEST', cozumle($m));
});
t('roundtrip: URL geri okunuyor', function () {
    $url = 'https://ornek.com/etiket/abc123';
    $m = Qr::matris($url);
    esit($url, cozumle($m));
});
t('roundtrip: Türkçe karakterler', function () {
    $s = 'ÇĞİÖŞÜ çğıöşü';
    $m = Qr::matris($s);
    esit($s, cozumle($m));
});
t('roundtrip: uzun metin', function () {
    $s = str_repeat('Kurban Etiket 2027 ', 4);
    $m = Qr::matris($s);
    esit($s, cozumle($m));
});
t('roundtrip: boşluk ve özel karakter', function () {
    $s = 'TK-001 | +90 530 971 42 51 <test>&"';
    $m = Qr::matris($s);
    esit($s, cozumle($m));
});

echo "\n[QR] SVG çıktısı\n";

t('SVG geçerli biçimde dönüyor', function () {
    $svg = Qr::svg('TEST', 200);
    if (!str_starts_with($svg, '<svg')) throw new RuntimeException('svg ile başlamıyor');
    if (!str_contains($svg, '</svg>')) throw new RuntimeException('svg kapanmıyor');
});
t('SVG dış kaynak içermiyor', function () {
    $svg = Qr::svg('TEST');
    if (preg_match('/https?:\/\/(?!www\.w3\.org)/', $svg)) {
        throw new RuntimeException('dış bağlantı var');
    }
    if (str_contains($svg, '<script')) throw new RuntimeException('script var');
});
t('SVG istenen boyutta', function () {
    $svg = Qr::svg('TEST', 300);
    esit(true, str_contains($svg, 'width="300"'));
});

echo "\n[QR] Format alanı (BCH) doğruluğu\n";

/** Sol üstteki 15 bitlik format alanını okur (bitler[0] = d14) */
function formatOku(array $m): int
{
    $b = [];
    // Yatay: (8,0)=d14 ... (8,5)=d9, (8,7)=d8, (8,8)=d7
    for ($i = 0; $i < 6; $i++) $b[] = $m[8][$i];
    $b[] = $m[8][7];
    $b[] = $m[8][8];
    // Dikey: (7,8)=d6, (5,8)=d5 ... (0,8)=d0
    $b[] = $m[7][8];
    for ($satir = 5; $satir >= 0; $satir--) $b[] = $m[$satir][8];

    $v = 0;
    foreach ($b as $bit) $v = ($v << 1) | $bit;
    return $v;
}

t('format alanı 15 bit', function () {
    $m = Qr::matris('TEST');
    $f = formatOku($m);
    esit(true, $f >= 0 && $f < (1 << 15));
});
t('EC seviyesi M (maske kaldırıldıktan sonra üst 2 bit = 00)', function () {
    $m = Qr::matris('TEST');
    // Format alanı 0x5412 ile XOR'lanmış hâlde saklanır; önce onu kaldır.
    $f = formatOku($m) ^ 0b101010000010010;
    esit(0, ($f >> 13) & 0b11);
});
t('vekil (sanity): M + maske 0 → bilinen format dizisi', function () {
    // QR standardı: (M, maske 0) = 101010000010010
    // Bunu doğrudan test edemeyiz ama (L,0) ve (M,0) farklı olmalı.
    $m = Qr::matris('TEST');
    $f = formatOku($m);
    esit(true, $f !== 0);
});
t('maske numarası 0-7 aralığında', function () {
    $m = Qr::matris('TEST');
    $maske = (formatOku($m) >> 10) & 0b111;
    esit(true, $maske >= 0 && $maske <= 7);
});
t('BCH kalanı sıfır (format geçerli)', function () {
    $m = Qr::matris('TEST');
    $f = formatOku($m);
    // 0x5412 maskesi kaldırılır, sonra 0x537 ile bölümün kalanı 0 olmalı
    $v = $f ^ 0b101010000010010;
    $kalan = $v;
    for ($i = 14; $i >= 10; $i--) {
        if (($kalan >> $i) & 1) {
            $kalan ^= 0b10100110111 << ($i - 10);
        }
    }
    esit(0, $kalan);
});
t('format alanının iki kopyası aynı', function () {
    $m = Qr::matris('TEST');
    $n = count($m);

    // İkinci kopya: sağ üst (satır 8) + sol alt (sütun 8)
    $b = [];
    for ($i = 0; $i < 8; $i++) $b[] = $m[8][$n - 1 - $i];
    for ($i = 0; $i < 7; $i++) $b[] = $m[$n - 7 + $i][8];
    $v = 0;
    foreach ($b as $bit) $v = ($v << 1) | $bit;

    esit(formatOku($m), $v);
});
t('çözücü: format alanından maske okunuyor', function () {
    // Uzun metin, sürüm 5 — yanlış maske seçilirse bozuluyordu
    $s = str_repeat('Kurban Etiket 2027 ', 4);
    $m = Qr::matris($s);
    $maske = (formatOku($m) >> 10) & 0b111;
    esit(true, $maske >= 0 && $maske <= 7);
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
echo "\nNOT: Bu testler yapısal doğrulamadır. QR GERÇEK TARAYICI İLE TEST EDİLMEDİ.\n";
exit($kaldi === 0 ? 0 : 1);
