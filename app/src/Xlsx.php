<?php
declare(strict_types=1);

/**
 * XLSX (OOXML) paketleme yardımcıları.
 *
 * Depolamalı (stored, sıkıştırılmamış) ZIP el ile yazılır: yerel başlık +
 * merkezi dizin + CRC32, pack ile. ZipArchive KULLANILMAZ; böylece paylaşılan
 * barındırma ortamında zip uzantısı olmasa da çalışır.
 *
 * DagitimExcel ve BolgelerExcel aynı yardımcıyı kullanır.
 */
final class Xlsx
{
    /** XML metin kaçışı; bozuk UTF-8 ve XML'de yasak denetim uzaklaştırılır */
    public static function kacir(string $v): string
    {
        $k = htmlspecialchars($v, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $k) ?? $k;
    }

    /**
     * Depolamalı (stored, sıkıştırılmamış) ZIP'i el ile yazar.
     * Yerel başlık + merkezi dizin + CRC32; ZipArchive'a bağımlı değildir.
     *
     * @param array<string, string> $parcalar yol => içerik baytları
     */
    public static function zipDeposu(array $parcalar): string
    {
        $ts = time();
        $dosTarih = (((int)date('Y', $ts) - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');
        $dosZaman = ((int)date('G') << 11) | ((int)date('i') << 5) | (int)(date('s') / 2);

        $govde = '';
        $merkez = '';
        $kume = 0;

        foreach ($parcalar as $ad => $veri) {
            $ad = (string)$ad;
            $veri = (string)$veri;
            $crc = (int)hexdec(hash('crc32b', $veri));
            $boy = strlen($veri);

            $yerel = pack(
                'VvvvvvVVVvv',
                0x04034b50, 20, 0, 0, $dosZaman, $dosTarih,
                $crc, $boy, $boy, strlen($ad), 0
            ) . $ad . $veri;

            $merkez .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0, 0, $dosZaman, $dosTarih,
                $crc, $boy, $boy, strlen($ad), 0, 0, 0, 0, 0, $kume
            ) . $ad;

            $govde .= $yerel;
            $kume += strlen($yerel);
        }

        $merkezOfset = $kume;
        $govde .= $merkez;
        $govde .= pack(
            'VvvvvVVv',
            0x06054b50, 0, 0, count($parcalar), count($parcalar),
            strlen($merkez), $merkezOfset, 0
        );

        return $govde;
    }
}
