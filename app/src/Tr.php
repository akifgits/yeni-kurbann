<?php
declare(strict_types=1);

/**
 * Türkçe duyarlı yardımcılar, para/tarih biçimleri.
 * Bağımlılık yok; saf PHP 8.1+
 */
final class Tr
{
    /** Küçük harfe indirger, ama I→ı, İ→i kuralını korur. */
    public static function lower(string $s): string
    {
        // Önce Türkçe özel eşleme: İ→i, I→ı. Sonra kalan büyük harfler küçülür.
        $s = str_replace(['İ', 'I'], ['i', 'ı'], $s);
        return mb_strtolower($s, 'UTF-8');
    }

    /** Büyük harfe çevirir: i→İ, ı→I */
    public static function upper(string $s): string
    {
        $s = str_replace(['i', 'ı'], ['İ', 'I'], $s);
        return mb_strtoupper($s, 'UTF-8');
    }

    /** Karşılaştırma anahtarı: küçük harf + kırp + iç boşluk sadeleştir */
    public static function key(string $s): string
    {
        $s = trim($s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return self::lower($s);
    }

    /** Her kelimenin ilk harfi büyük: "batı kent" → "Batı Kent" */
    public static function title(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        if ($s === '') {
            return '';
        }
        $parcalar = explode(' ', $s);
        foreach ($parcalar as $i => $p) {
            if ($p === '') {
                continue;
            }
            $ilk = mb_substr($p, 0, 1, 'UTF-8');
            $kalan = mb_substr($p, 1, null, 'UTF-8');
            // 'i' → 'İ' özel durumu
            $ilk = ($ilk === 'i') ? 'İ' : self::upper($ilk);
            $parcalar[$i] = $ilk . self::lower($kalan);
        }
        return implode(' ', $parcalar);
    }

    /**
     * Türkçe alfabetik sıralama.
     * strcoll'a güvenmiyoruz: Windows'ta tr_TR locale çoğu zaman kurulu değil,
     * C locale'e düşüp "Çarşı"yı "Zeytin"den sonra sıralıyor.
     * Bu yüzden harfleri Türk alfabesindeki sıraya göre sayıya çeviriyoruz.
     */
    public static function sort(array $liste, ?callable $anahtar = null): array
    {
        usort($liste, static function ($a, $b) use ($anahtar) {
            $x = $anahtar ? (string)$anahtar($a) : (string)$a;
            $y = $anahtar ? (string)$anahtar($b) : (string)$b;
            return strcmp(self::sortKey($x), self::sortKey($y));
        });
        return $liste;
    }

    /** Türk alfabesi sırası (29 harf) */
    private const TR_ALFABE = [
        'a', 'b', 'c', 'ç', 'd', 'e', 'f', 'g', 'ğ', 'h', 'ı', 'i',
        'j', 'k', 'l', 'm', 'n', 'o', 'ö', 'p', 'r', 's', 'ş', 't',
        'u', 'ü', 'v', 'y', 'z',
    ];

    /** Karşılaştırılabilir anahtar üretir; Türkçe harfler doğru sıraya düşer. */
    public static function sortKey(string $s): string
    {
        $s = self::lower($s);
        $harita = array_flip(self::TR_ALFABE);
        $out = '';
        $uzunluk = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $uzunluk; $i++) {
            $h = mb_substr($s, $i, 1, 'UTF-8');
            if (isset($harita[$h])) {
                // 2 haneli sabit genişlik: sıralama bozulmasın
                $out .= sprintf('%02d', $harita[$h]);
            } elseif ($h === ' ') {
                $out .= '00';
            } else {
                // Rakam/noktalama: harflerden önce gelsin
                $out .= '0' . $h;
            }
        }
        return $out;
    }
}

final class Fmt
{
    /** 210000 → "₺210.000" */
    public static function money(float|int|string|null $n): string
    {
        $v = (float)($n ?? 0);
        return '₺' . number_format($v, 0, ',', '.');
    }

    /** Kuruşlu: 1250.5 → "₺1.250,50" */
    public static function money2(float|int|string|null $n): string
    {
        $v = (float)($n ?? 0);
        return '₺' . number_format($v, 2, ',', '.');
    }

    /** ISO (2027-08-19) → 19.08.2027 */
    public static function date(?string $iso): string
    {
        if ($iso === null || trim($iso) === '') {
            return '—';
        }
        $d = substr($iso, 0, 10);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) {
            return '—';
        }
        return "{$m[3]}.{$m[2]}.{$m[1]}";
    }

    /** ISO datetime (2026-08-24 14:26:00) → 24.08.2026 14:26 */
    public static function dateTime(?string $dt): string
    {
        if ($dt === null || trim($dt) === '') {
            return '—';
        }
        $p = substr($dt, 0, 16);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})$/', $p, $m)) {
            return self::date($dt);
        }
        return "{$m[3]}.{$m[2]}.{$m[1]} {$m[4]}:{$m[5]}";
    }

    /** Bugün ISO: 2026-12-01 */
    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
    }

    /** Şimdi ISO datetime */
    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:i:s');
    }

    /** Telefonu wa.me biçimine çevir: 0555 111 22 33 → 905551112233 */
    public static function waPhone(?string $tel): ?string
    {
        if ($tel === null) {
            return null;
        }
        $d = preg_replace('/\D+/', '', $tel) ?? '';
        if ($d === '') {
            return null;
        }
        $d = ltrim($d, '0');
        if (strlen($d) === 10) {
            return '90' . $d;
        }
        if (str_starts_with($d, '90') && strlen($d) === 12) {
            return $d;
        }
        return null;
    }

    /** TC maskeleme: son 2 hane görünür */
    public static function maskTc(?string $son2): string
    {
        if ($son2 === null || $son2 === '') {
            return '—';
        }
        return '••••••••' . $son2;
    }
}
