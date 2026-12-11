<?php
declare(strict_types=1);

/**
 * Denetim izi. Hassas işlemler buradan geçer.
 * before/after içinde TC/telefon asla düz yazılmaz (maskelenir).
 */
final class Audit
{
    /** Hassas alanları maskele */
    private const MASKELI = ['tc', 'tc_enc', 'tc_hash', 'password_hash', 'password', 'sifre'];

    public static function yaz(
        string $eylem,
        string $varlik,
        ?string $varlikId = null,
        array $sonra = [],
        array $once = [],
        ?string $not = null
    ): void {
        $u = Auth::user();

        Db::exec(
            'INSERT INTO audit_log (at, actor_id, actor_email, action, entity, entity_id,
                                    before_json, after_json, ip, note)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [
                Fmt::now(),
                $u['id'] ?? null,
                $u['email'] ?? null,
                $eylem,
                $varlik,
                $varlikId,
                $once === [] ? null : json_encode(self::maskele($once), JSON_UNESCAPED_UNICODE),
                $sonra === [] ? null : json_encode(self::maskele($sonra), JSON_UNESCAPED_UNICODE),
                @inet_pton($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') ?: null,
                $not,
            ]
        );
    }

    private static function maskele(array $veri): array
    {
        foreach ($veri as $k => $v) {
            $anahtar = Tr::lower((string)$k);
            foreach (self::MASKELI as $m) {
                if ($anahtar === $m || str_contains($anahtar, $m)) {
                    $veri[$k] = '***';
                    continue 2;
                }
            }
            if (is_array($v)) {
                $veri[$k] = self::maskele($v);
            }
        }
        return $veri;
    }

    /** İzinli alanları alır (whitelist) */
    public static function sec(array $kaynak, array $alanlar): array
    {
        $out = [];
        foreach ($alanlar as $a) {
            if (array_key_exists($a, $kaynak)) {
                $out[$a] = $kaynak[$a];
            }
        }
        return $out;
    }
}
