<?php
declare(strict_types=1);

/**
 * QR kod üretici — saf PHP, harici bağımlılık YOK.
 *
 * Neden kendi yazdık: üçüncü taraf servis (api.qrserver.com gibi) hisse ID'sini
 * dışarı sızdırıyordu. Bu sürüm hiçbir ağ isteği yapmaz.
 *
 * Destek: byte mode, ECC level M, sürüm 1-10 (216 bayta kadar).
 * Çıktı: SVG (XSS riski yok, dış kaynak yok).
 *
 * DOĞRULAMA (2026-12-09): Üretilen matrisler bağımsız bir referans üreticiyle
 * (qrcode-generator) sürüm 1-10 için modül modül karşılaştırıldı; tümü birebir
 * aynı. jsQR ile 120-600 px arasında çözüldü. Bu sürümde düzeltilenler:
 *   - sürüm 5 / ECC M blok tablosu (2×43 veri + 24 EC; önce 2×41 + 26 idi)
 *   - format bilgisinin 2. kopyası ters yazılıyordu
 *   - maske 4 formülü (x/2 yerine x/3)
 * Etiket basılmadan önce yine de telefonla taranmalı.
 */
final class Qr
{
    private const ECL_M = 0; // iç kullanım

    /** Desteklenen en büyük QR'ın modül sayısı (sürüm 10: 10 × 4 + 17) */
    public const EN_BUYUK_MODUL = 57;

    /** Sürüm başına: [toplam kod kelimesi, EC kelimesi/blok, blok sayısı, veri kelimesi] — ECC M */
    private const TABLO = [
        1  => [26,  10, 1, 16],
        2  => [44,  16, 1, 28],
        3  => [70,  26, 1, 44],
        4  => [100, 18, 2, 64],
        5  => [134, 24, 2, 86],
        6  => [172, 16, 4, 108],
        7  => [196, 18, 4, 124],
        8  => [242, 22, 4, 154],
        9  => [292, 22, 5, 182],
        10 => [346, 26, 5, 216],
    ];

    /** Hizalama desen merkezleri */
    private const HIZALAMA = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** Veriyi matrise çevirir: 0/1 dizisi (satır × sütun) */
    public static function matris(string $veri): array
    {
        $baytlar = array_values(unpack('C*', $veri) ?: []);
        $uzunluk = count($baytlar);

        // Sürüm seç: gerçek bit maliyeti = mod(4) + uzunluk alanı(8/16) + veri
        $surum = null;
        foreach (self::TABLO as $v => $t) {
            $baslikBit = 4 + ($v <= 9 ? 8 : 16);
            if ($baslikBit + $uzunluk * 8 <= $t[3] * 8) {
                $surum = $v;
                break;
            }
        }
        if ($surum === null) {
            throw new AppError('QR için veri çok uzun (en fazla ~214 bayt).', 422);
        }

        [$toplam, $ecKelime, $blokSayisi, $veriKelime] = self::TABLO[$surum];

        // --- bit akışı ---
        $bitler = '';
        $bitler .= '0100'; // byte mode
        $bitler .= str_pad(decbin($uzunluk), $surum <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach ($baytlar as $b) {
            $bitler .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }
        // terminator
        $kalanBit = $veriKelime * 8 - strlen($bitler);
        $bitler .= str_repeat('0', min(4, max(0, $kalanBit)));
        // bayt sınırı
        while (strlen($bitler) % 8 !== 0) {
            $bitler .= '0';
        }
        // dolgu baytları
        $dolgu = ['11101100', '00010001'];
        $i = 0;
        while (strlen($bitler) < $veriKelime * 8) {
            $bitler .= $dolgu[$i % 2];
            $i++;
        }

        // --- veri kelimeleri ---
        $veriKelimeleri = [];
        for ($k = 0; $k < $veriKelime; $k++) {
            $veriKelimeleri[] = bindec(substr($bitler, $k * 8, 8));
        }

        // --- bloklara böl ---
        $kisaBlok = intdiv($veriKelime, $blokSayisi);
        $uzunBlokSayisi = $veriKelime % $blokSayisi;
        $bloklar = [];
        $p = 0;
        for ($b = 0; $b < $blokSayisi; $b++) {
            $boy = $kisaBlok + ($b >= $blokSayisi - $uzunBlokSayisi ? 1 : 0);
            $bloklar[] = array_slice($veriKelimeleri, $p, $boy);
            $p += $boy;
        }

        // --- Reed-Solomon ---
        $ecKelimeleri = [];
        foreach ($bloklar as $blok) {
            $ecKelimeleri[] = self::reedSolomon($blok, $ecKelime);
        }

        // --- serpiştir ---
        $sonuc = [];
        $maksVeri = max(array_map('count', $bloklar));
        for ($i = 0; $i < $maksVeri; $i++) {
            foreach ($bloklar as $blok) {
                if (isset($blok[$i])) {
                    $sonuc[] = $blok[$i];
                }
            }
        }
        for ($i = 0; $i < $ecKelime; $i++) {
            foreach ($ecKelimeleri as $ec) {
                if (isset($ec[$i])) {
                    $sonuc[] = $ec[$i];
                }
            }
        }

        // --- matris ---
        $boyut = $surum * 4 + 17;
        $m = array_fill(0, $boyut, array_fill(0, $boyut, null));
        $rezerve = array_fill(0, $boyut, array_fill(0, $boyut, false));

        self::bulucular($m, $rezerve, $boyut);
        self::zamanlama($m, $rezerve, $boyut);
        self::hizalama($m, $rezerve, $surum, $boyut);
        self::karanlikModul($m, $rezerve, $boyut);
        self::formatBilgisi($m, $rezerve, $boyut, 0); // mask 0, sonra güncellenecek
        if ($surum >= 7) {
            self::surumBilgisi($m, $rezerve, $surum, $boyut);
        }
        self::veriYerlestir($m, $rezerve, $sonuc, $boyut);

        // --- maske seç (en düşük ceza) ---
        $enIyi = null;
        $enIyiCeza = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $deneme = self::maskeUygula($m, $rezerve, $boyut, $mask);
            self::formatBilgisi($deneme, $rezerve, $boyut, $mask);
            $ceza = self::ceza($deneme, $boyut);
            if ($ceza < $enIyiCeza) {
                $enIyiCeza = $ceza;
                $enIyi = $deneme;
            }
        }

        return $enIyi;
    }

    /** SVG üretir */
    public static function svg(string $veri, int $boyutPx = 200, int $kenar = 4): string
    {
        $m = self::matris($veri);
        $n = count($m);
        $toplam = $n + $kenar * 2;
        $parca = '';

        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x] === 1) {
                    $parca .= 'M' . ($x + $kenar) . ' ' . ($y + $kenar) . 'h1v1h-1z';
                }
            }
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 %2$d %2$d" shape-rendering="crispEdges">'
            . '<rect width="%2$d" height="%2$d" fill="#fff"/>'
            . '<path d="%3$s" fill="#000"/></svg>',
            $boyutPx,
            $toplam,
            $parca
        );
    }

    /**
     * PNG üretir (1 bit gri, GD gerekmez).
     *
     * Neden: tarayıcı SVG'yi ölçeklerken modüller kesirli piksele düşüp
     * bozulabiliyor. Burada her modül tam $modulPx piksel; görüntü 1:1 ya da
     * tam sayı oranla küçültüldüğünde de kenarlar net kalır.
     *
     * $tuvalPx verilirse QR, o kenar uzunluğundaki beyaz tuvale ortalanır.
     * Böylece içerik uzunluğu (QR sürümü) değişse de görüntü boyutu sabit kalır;
     * küçük sürümlerde sessiz alan 4 modülden fazla olur.
     *
     * @param int      $modulPx Modül başına piksel (>=1)
     * @param int      $kenar   Sessiz alan (modül cinsinden, en az 4 önerilir)
     * @param int|null $tuvalPx Sabit tuval kenarı (px); null ise QR boyutu neyse o
     */
    public static function png(string $veri, int $modulPx = 16, int $kenar = 4, ?int $tuvalPx = null): string
    {
        $m = self::matris($veri);
        $n = count($m);
        $toplam = $n + $kenar * 2;
        $px = max(1, $modulPx);
        $qrPx = $toplam * $px;
        $gen = $tuvalPx !== null ? max($qrPx, $tuvalPx) : $qrPx;
        $ofs = intdiv($gen - $qrPx, 2); // tuvalde QR'ın sol/üst boşluğu
        $satirBayt = (int) ceil($gen / 8);

        $ham = '';
        for ($y = 0; $y < $gen; $y++) {
            $satir = str_repeat("\xFF", $satirBayt); // 1 = beyaz
            $qy = $y - $ofs;
            $my = $qy >= 0 ? intdiv($qy, $px) - $kenar : -1;
            if ($my >= 0 && $my < $n) {
                for ($x = 0; $x < $gen; $x++) {
                    $qx = $x - $ofs;
                    if ($qx < 0) {
                        continue;
                    }
                    $mx = intdiv($qx, $px) - $kenar;
                    if ($mx < 0 || $mx >= $n || $m[$my][$mx] !== 1) {
                        continue;
                    }
                    $bayt = intdiv($x, 8);
                    $satir[$bayt] = chr(ord($satir[$bayt]) & ~(0x80 >> ($x % 8)));
                }
            }
            $ham .= "\x00" . $satir; // filtre türü 0 (None)
        }

        $ihdr = pack('N2', $gen, $gen) . "\x01\x00\x00\x00\x00";

        return "\x89PNG\r\n\x1a\n"
            . self::pngParca('IHDR', $ihdr)
            . self::pngParca('IDAT', gzcompress($ham, 9))
            . self::pngParca('IEND', '');
    }

    private static function pngParca(string $tur, string $veri): string
    {
        return pack('N', strlen($veri))
            . $tur
            . $veri
            . pack('N', crc32($tur . $veri) & 0xFFFFFFFF);
    }


    // ================= iç yardımcılar =================

    private static function bulucular(array &$m, array &$r, int $n): void
    {
        $yerlesim = [[0, 0], [$n - 7, 0], [0, $n - 7]];
        foreach ($yerlesim as [$bx, $by]) {
            for ($y = -1; $y <= 7; $y++) {
                for ($x = -1; $x <= 7; $x++) {
                    $px = $bx + $x;
                    $py = $by + $y;
                    if ($px < 0 || $py < 0 || $px >= $n || $py >= $n) {
                        continue;
                    }
                    $ic = ($x >= 0 && $x <= 6 && $y >= 0 && $y <= 6);
                    $koyu = false;
                    if ($ic) {
                        $koyu = ($x === 0 || $x === 6 || $y === 0 || $y === 6
                            || ($x >= 2 && $x <= 4 && $y >= 2 && $y <= 4));
                    }
                    $m[$py][$px] = $koyu ? 1 : 0;
                    $r[$py][$px] = true;
                }
            }
        }
    }

    private static function zamanlama(array &$m, array &$r, int $n): void
    {
        for ($i = 8; $i < $n - 8; $i++) {
            $v = ($i % 2 === 0) ? 1 : 0;
            if (!$r[6][$i]) { $m[6][$i] = $v; $r[6][$i] = true; }
            if (!$r[$i][6]) { $m[$i][6] = $v; $r[$i][6] = true; }
        }
    }

    private static function hizalama(array &$m, array &$r, int $surum, int $n): void
    {
        $merkezler = self::HIZALAMA[$surum];
        foreach ($merkezler as $cy) {
            foreach ($merkezler as $cx) {
                // Bulucu desenlerle çakışma
                if (($cx === 6 && $cy === 6)
                    || ($cx === 6 && $cy === $n - 7)
                    || ($cx === $n - 7 && $cy === 6)) {
                    continue;
                }
                for ($y = -2; $y <= 2; $y++) {
                    for ($x = -2; $x <= 2; $x++) {
                        $px = $cx + $x;
                        $py = $cy + $y;
                        if ($px < 0 || $py < 0 || $px >= $n || $py >= $n) {
                            continue;
                        }
                        $koyu = (max(abs($x), abs($y)) !== 1) ? 1 : 0;
                        $m[$py][$px] = $koyu;
                        $r[$py][$px] = true;
                    }
                }
            }
        }
    }

    private static function karanlikModul(array &$m, array &$r, int $n): void
    {
        $m[$n - 8][8] = 1;
        $r[$n - 8][8] = true;
    }

    private static function formatBilgisi(array &$m, array &$r, int $n, int $mask): void
    {
        // EC level M = 00, sonra 3 bit maske → 5 bit veri, 15 bit toplam
        $veri = (0b00 << 3) | $mask;
        $bch = self::bch15($veri);

        // bitler[0] = d14 (MSB), bitler[14] = d0
        $bitler = [];
        for ($i = 14; $i >= 0; $i--) {
            $bitler[] = ($bch >> $i) & 1;
        }

        // --- 1. kopya (sol üst) ---
        // Yatay: (8,0)=d14 ... (8,5)=d9, (8,7)=d8, (8,8)=d7
        for ($i = 0; $i < 6; $i++) {
            $m[8][$i] = $bitler[$i];
            $r[8][$i] = true;
        }
        $m[8][7] = $bitler[6];
        $r[8][7] = true;
        $m[8][8] = $bitler[7];
        $r[8][8] = true;

        // Dikey: (7,8)=d6, (5,8)=d5 ... (0,8)=d0
        $m[7][8] = $bitler[8];
        $r[7][8] = true;
        for ($i = 9; $i < 15; $i++) {
            $satir = 14 - $i;               // i=9→5, i=14→0
            $m[$satir][8] = $bitler[$i];
            $r[$satir][8] = true;
        }

        // --- 2. kopya ---
        // Sağ üst: (8,n-1)=d0 ... (8,n-8)=d7
        for ($i = 0; $i < 8; $i++) {
            $m[8][$n - 1 - $i] = $bitler[14 - $i];
            $r[8][$n - 1 - $i] = true;
        }
        // Sol alt: (n-7,8)=d8 ... (n-1,8)=d14
        for ($i = 8; $i < 15; $i++) {
            $m[$n - 15 + $i][8] = $bitler[14 - $i];
            $r[$n - 15 + $i][8] = true;
        }
    }

    private static function bch15(int $veri): int
    {
        $d = $veri << 10;
        for ($i = 14; $i >= 10; $i--) {
            if (($d >> $i) & 1) {
                $d ^= 0b10100110111 << ($i - 10);
            }
        }
        return (($veri << 10) | $d) ^ 0b101010000010010;
    }

    private static function surumBilgisi(array &$m, array &$r, int $surum, int $n): void
    {
        $d = $surum;
        $bch = $d << 12;
        for ($i = 17; $i >= 12; $i--) {
            if (($bch >> $i) & 1) {
                $bch ^= 0b1111100100101 << ($i - 12);
            }
        }
        $bilgi = ($d << 12) | ($bch & 0xFFF);

        for ($i = 0; $i < 18; $i++) {
            $bit = ($bilgi >> $i) & 1;
            $satir = intdiv($i, 3);
            $sutun = $i % 3;
            $m[$n - 11 + $sutun][$satir] = $bit;
            $r[$n - 11 + $sutun][$satir] = true;
            $m[$satir][$n - 11 + $sutun] = $bit;
            $r[$satir][$n - 11 + $sutun] = true;
        }
    }

    private static function veriYerlestir(array &$m, array &$r, array $kelimeler, int $n): void
    {
        $bitler = [];
        foreach ($kelimeler as $k) {
            for ($i = 7; $i >= 0; $i--) {
                $bitler[] = ($k >> $i) & 1;
            }
        }

        $idx = 0;
        $yukari = true;
        for ($sutun = $n - 1; $sutun > 0; $sutun -= 2) {
            if ($sutun === 6) {
                $sutun--;
            }
            for ($s = 0; $s < $n; $s++) {
                $satir = $yukari ? ($n - 1 - $s) : $s;
                for ($k = 0; $k < 2; $k++) {
                    $x = $sutun - $k;
                    if ($r[$satir][$x]) {
                        continue;
                    }
                    $m[$satir][$x] = $bitler[$idx] ?? 0;
                    $idx++;
                }
            }
            $yukari = !$yukari;
        }
    }

    private static function maskeUygula(array $m, array $r, int $n, int $mask): array
    {
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                // Yalnız VERİ hücreleri maskelenir; desen hücreleri (bulucu,
                // zamanlama, hizalama, format, sürüm) dokunulmaz.
                if ($r[$y][$x]) {
                    continue;
                }
                $uygula = match ($mask) {
                    0 => ($y + $x) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($y + $x) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => (($y * $x) % 2 + ($y * $x) % 3) === 0,
                    6 => ((($y * $x) % 2 + ($y * $x) % 3)) % 2 === 0,
                    7 => ((($y + $x) % 2 + ($y * $x) % 3)) % 2 === 0,
                };
                if ($uygula) {
                    $m[$y][$x] ^= 1;
                }
            }
        }
        return $m;
    }

    private static function ceza(array $m, int $n): int
    {
        $ceza = 0;
        // Kural 1: 5+ aynı renk
        for ($y = 0; $y < $n; $y++) {
            $seri = 1;
            for ($x = 1; $x < $n; $x++) {
                if ($m[$y][$x] === $m[$y][$x - 1]) {
                    $seri++;
                } else {
                    if ($seri >= 5) { $ceza += 3 + ($seri - 5); }
                    $seri = 1;
                }
            }
            if ($seri >= 5) { $ceza += 3 + ($seri - 5); }
        }
        for ($x = 0; $x < $n; $x++) {
            $seri = 1;
            for ($y = 1; $y < $n; $y++) {
                if ($m[$y][$x] === $m[$y - 1][$x]) {
                    $seri++;
                } else {
                    if ($seri >= 5) { $ceza += 3 + ($seri - 5); }
                    $seri = 1;
                }
            }
            if ($seri >= 5) { $ceza += 3 + ($seri - 5); }
        }
        // Kural 2: 2x2 bloklar
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $v = $m[$y][$x];
                if ($v === $m[$y][$x + 1] && $v === $m[$y + 1][$x] && $v === $m[$y + 1][$x + 1]) {
                    $ceza += 3;
                }
            }
        }
        // Kural 3: bulucu benzeri desen (1:1:3:1:1), öncesi/sonrası 4 açık modül
        $desen = [1, 0, 1, 1, 1, 0, 1];
        $eslesiyor = static function (array $dizi, int $baslangic) use ($desen): bool {
            for ($i = 0; $i < 7; $i++) {
                if ($dizi[$baslangic + $i] !== $desen[$i]) { return false; }
            }
            return true;
        };
        $isik4 = static function (array $dizi, int $baslangic): bool {
            for ($i = 0; $i < 4; $i++) {
                if ($dizi[$baslangic + $i] !== 0) { return false; }
            }
            return true;
        };
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x + 7 <= $n; $x++) {
                if (!$eslesiyor($m[$y], $x)) { continue; }
                $onceki = $x >= 4 && $isik4($m[$y], $x - 4);
                $sonraki = $x + 11 <= $n && $isik4($m[$y], $x + 7);
                if ($onceki || $sonraki) { $ceza += 40; }
            }
        }
        for ($x = 0; $x < $n; $x++) {
            $sutun = [];
            for ($y = 0; $y < $n; $y++) { $sutun[] = $m[$y][$x]; }
            for ($y = 0; $y + 7 <= $n; $y++) {
                if (!$eslesiyor($sutun, $y)) { continue; }
                $onceki = $y >= 4 && $isik4($sutun, $y - 4);
                $sonraki = $y + 11 <= $n && $isik4($sutun, $y + 7);
                if ($onceki || $sonraki) { $ceza += 40; }
            }
        }
        // Kural 4: koyu oranı
        $koyu = 0;
        for ($y = 0; $y < $n; $y++) {
            $koyu += array_sum($m[$y]);
        }
        $oran = ($koyu * 100) / ($n * $n);
        $ceza += (int)(abs($oran - 50) / 5) * 10;

        return $ceza;
    }

    /** GF(256) Reed-Solomon */
    private static function reedSolomon(array $veri, int $ecAdet): array
    {
        // Jeneratör polinomunun baştaki 1 katsayısı hariç tutulur (standart uygulama)
        $jenerator = array_slice(self::jenerator($ecAdet), 1);
        $sonuc = array_fill(0, $ecAdet, 0);

        foreach ($veri as $bayt) {
            $faktor = $bayt ^ $sonuc[0];
            array_shift($sonuc);
            $sonuc[] = 0;
            for ($i = 0; $i < $ecAdet; $i++) {
                $sonuc[$i] ^= self::gfCarp($jenerator[$i], $faktor);
            }
        }
        return $sonuc;
    }

    private static function jenerator(int $derece): array
    {
        $g = [1];
        for ($i = 0; $i < $derece; $i++) {
            $yeni = array_fill(0, count($g) + 1, 0);
            foreach ($g as $j => $katsayi) {
                $yeni[$j] ^= $katsayi;
                $yeni[$j + 1] ^= self::gfCarp($katsayi, self::gfUs(2, $i));
            }
            $g = $yeni;
        }
        return $g;
    }

    private static function gfUs(int $taban, int $us): int
    {
        $r = 1;
        for ($i = 0; $i < $us; $i++) {
            $r = self::gfCarp($r, $taban);
        }
        return $r;
    }

    private static function gfCarp(int $a, int $b): int
    {
        $r = 0;
        for ($i = 0; $i < 8; $i++) {
            if ($b & 1) {
                $r ^= $a;
            }
            $yuksek = $a & 0x80;
            $a = ($a << 1) & 0xFF;
            if ($yuksek) {
                $a ^= 0x1D;
            }
            $b >>= 1;
        }
        return $r;
    }
}
