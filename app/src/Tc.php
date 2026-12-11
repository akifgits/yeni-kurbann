<?php
declare(strict_types=1);

/**
 * TC kimlik şifreleme ve hash.
 *
 * Kural: TC düz metin veritabanına yazılmaz.
 *  - tc_enc  : AES-256-GCM, anahtar TC_ENCRYPTION_KEY (base64, 32 bayt)
 *  - tc_hash : sha256(TC + TC_HASH_PEPPER) — tekrar kontrolü için
 *  - tc_son2 : son iki hane, listede gösterim için
 *
 * Anahtar yoksa TC yazılamaz; sistem çalışmaya devam eder (tc alanları boş).
 */
final class Tc
{
    /** TC kimlik algoritması kontrolü (yalnız şekil, doğruluk iddiası değil) */
    public static function valid(string $tc): bool
    {
        if (!preg_match('/^[1-9][0-9]{10}$/', $tc)) {
            return false;
        }
        $d = array_map('intval', str_split($tc));

        $tek = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $cift = $d[1] + $d[3] + $d[5] + $d[7];
        $onuncu = (($tek * 7) - $cift) % 10;
        if ($onuncu < 0) {
            $onuncu += 10;
        }
        if ($onuncu !== $d[9]) {
            return false;
        }
        $toplam = array_sum(array_slice($d, 0, 10)) % 10;
        return $toplam === $d[10];
    }

    /** Şifreleme anahtarı hazır mı? */
    public static function ready(): bool
    {
        return Config::has('tc.key') && Config::has('tc.pepper');
    }

    private static function key(): string
    {
        $raw = (string)Config::get('tc.key');
        $k = base64_decode($raw, true);
        if ($k === false || strlen($k) !== 32) {
            throw new RuntimeException('TC_ENCRYPTION_KEY 32 baytlık base64 olmalı');
        }
        return $k;
    }

    /**
     * Kayda hazır üçlüyü üretir.
     * @return array{tc_enc:string|null,tc_hash:string,tc_son2:string}
     */
    public static function encode(string $tc): array
    {
        $tc = preg_replace('/\D+/', '', $tc) ?? '';
        if (!self::valid($tc)) {
            throw new InvalidArgumentException('Geçersiz TC kimlik numarası');
        }
        if (!self::ready()) {
            throw new RuntimeException('TC şifreleme anahtarı tanımlı değil (config.local.php)');
        }

        $key   = self::key();
        $nonce = random_bytes(12);
        $tag   = '';
        $cipher = openssl_encrypt($tc, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('TC şifrelenemedi');
        }

        return [
            // nonce(12) || tag(16) || cipher
            'tc_enc'  => $nonce . $tag . $cipher,
            'tc_hash' => hash_hmac('sha256', $tc, (string)Config::get('tc.pepper')),
            'tc_son2' => substr($tc, -2),
        ];
    }

    /** Şifreyi çözer; anahtar yoksa veya kayıt bozuksa null döner. */
    public static function decode(?string $blob): ?string
    {
        if ($blob === null || strlen($blob) < 29 || !self::ready()) {
            return null;
        }
        $nonce  = substr($blob, 0, 12);
        $tag    = substr($blob, 12, 16);
        $cipher = substr($blob, 28);

        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag);
        return $plain === false ? null : $plain;
    }

    /** Aynı TC daha önce girilmiş mi? (şifre çözmeden) */
    public static function exists(string $tc, ?string $haricCustomerId = null): bool
    {
        $tc = preg_replace('/\D+/', '', $tc) ?? '';
        if ($tc === '') {
            return false;
        }
        $hash = hash_hmac('sha256', $tc, (string)Config::get('tc.pepper'));
        if ($haricCustomerId !== null) {
            $n = Db::val('SELECT COUNT(*) FROM customers WHERE tc_hash = ? AND id <> ?', [$hash, $haricCustomerId]);
        } else {
            $n = Db::val('SELECT COUNT(*) FROM customers WHERE tc_hash = ?', [$hash]);
        }
        return (int)$n > 0;
    }
}
