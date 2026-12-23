<?php
declare(strict_types=1);

/**
 * Misafir hisse bağlantısı imzası ve maskeleme yardımcıları.
 *
 * Bağlantı biçimi:
 *   {taban}/hisse.html?h=<hisse uuid>&b=<son kullanma unix>&i=<imza>
 *   imza = HMAC-SHA256(anahtar, "h|b") hex (64 karakter)
 *
 * Anahtar: Config::get('imza.anahtar'); tanımlı değilse TC anahtarından
 * türetilir: sha256(tc.key . '|qr-imza-v1'). Böylece canlıda yeni ayar
 * gerekmeden çalışır; istenirse IMZA_ANAHTAR ortam değişkeniyle ayrılır.
 *
 * Bağlantı 30 gün geçerlidir (GECERLILIK). İmza yalnız hisse kimliğini ve
 * son kullanma anını kapsar; başka alan eklenirse imza da değişmelidir.
 */
final class Imza
{
    /** Bağlantı geçerliliği: 30 gün (saniye) */
    public const GECERLILIK = 30 * 24 * 60 * 60;

    /** İmza anahtarı: ayar varsa o, yoksa TC anahtarından türetilmiş hâli. */
    private static function anahtar(): string
    {
        $anahtar = Config::get('imza.anahtar');
        if (is_string($anahtar) && trim($anahtar) !== '') {
            return $anahtar;
        }
        return hash('sha256', (string)Config::get('tc.key') . '|qr-imza-v1');
    }

    /** Bir hisse ve son kullanma anı için imza (hex). */
    public static function uret(string $hisseId, int $bitis): string
    {
        return hash_hmac('sha256', $hisseId . '|' . $bitis, self::anahtar());
    }

    /** İmza doğru mu? (zaman kontrolü yapmaz) */
    public static function dogrula(string $hisseId, int $bitis, string $imza): bool
    {
        $imza = strtolower(trim($imza));
        if (preg_match('/^[a-f0-9]{64}$/', $imza) !== 1) {
            return false;
        }
        return hash_equals(self::uret($hisseId, $bitis), $imza);
    }

    /** İmza doğru VE süresi dolmamış mı? */
    public static function gecerli(string $hisseId, int $bitis, string $imza, ?int $simdi = null): bool
    {
        $simdi ??= time();
        if ($bitis < $simdi) {
            return false;
        }
        return self::dogrula($hisseId, $bitis, $imza);
    }

    /** Şimdiden 30 gün geçerli imzalı bağlantı. */
    public static function baglanti(string $hisseId, ?int $simdi = null): string
    {
        return self::baglantiAdresi($hisseId, ($simdi ?? time()) + self::GECERLILIK);
    }

    /** Belirli son kullanma anı için imzalı bağlantı. */
    public static function baglantiAdresi(string $hisseId, int $bitis): string
    {
        $taban = rtrim((string)Config::get('app.base_url', ''), '/');
        if ($taban === '') {
            // base_url tanımlı değilse canlı adres varsayılır (QR mutlak olmalı).
            $taban = 'https://ckurban.liveblog365.com';
        }
        return $taban . '/hisse.html?h=' . rawurlencode($hisseId)
            . '&b=' . $bitis
            . '&i=' . self::uret($hisseId, $bitis);
    }

    /**
     * "Ahmet Yılmaz" → "A. Y." (her kelimenin ilk harfi, Türkçe büyütme).
     * Boş adda null döner.
     */
    public static function maskeliAd(?string $ad): ?string
    {
        $ad = trim((string)$ad);
        if ($ad === '') {
            return null;
        }
        $harfler = [];
        foreach (preg_split('/\s+/u', $ad) ?: [] as $kelime) {
            if ($kelime === '') {
                continue;
            }
            $ilk = mb_substr($kelime, 0, 1, 'UTF-8');
            if ($ilk === 'i') {
                $ilk = 'İ';
            } elseif ($ilk === 'ı') {
                $ilk = 'I';
            } else {
                $ilk = mb_strtoupper($ilk, 'UTF-8');
            }
            $harfler[] = $ilk . '.';
        }
        return $harfler === [] ? null : implode(' ', $harfler);
    }

    /**
     * Telefonu maskeler: yalnız son 2 hane görünür (Fmt::maskTc deseniyle
     * aynı görünüm). Boş telefonda null döner.
     */
    public static function maskeliTelefon(?string $telefon): ?string
    {
        $rakam = preg_replace('/\D+/', '', (string)$telefon) ?? '';
        if ($rakam === '') {
            return null;
        }
        return str_repeat('•', 8) . substr($rakam, -2);
    }
}
