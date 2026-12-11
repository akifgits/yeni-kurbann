<?php
declare(strict_types=1);

/**
 * Ortak sorgu yardımcıları: sayfalama, kapsam uygulama, bul-veya-404.
 * Auth::scope() buradan geçer; modül sorguları elle bölge filtresi yazmaz.
 */
final class Repo
{
    public const SAYFA_BOY = 50;

    /** Sayfa parametreleri: ?sayfa=1&boy=50 */
    public static function sayfa(array $q): array
    {
        $s = max(1, (int)($q['sayfa'] ?? 1));
        $boy = (int)($q['boy'] ?? self::SAYFA_BOY);
        $boy = max(1, min(200, $boy));
        return [$s, $boy, ($s - 1) * $boy];
    }

    /** SQL'e kapsam parçası ekler (admin/muhasebe → boş, saha → bölge) */
    public static function kapsam(string $kolon): array
    {
        return Auth::scope($kolon);
    }

    /** Kaydı bulur; yoksa 404. Kapsam dışıysa da 404 (bilgi sızdırmaz). */
    public static function bulVeya404(string $tablo, string $id, string $kapsamKolon = ''): array
    {
        if (!Db::uuidValid($id)) {
            throw new AppError('Kayıt bulunamadı.', 404);
        }
        $sql = "SELECT * FROM {$tablo} WHERE id = ?";
        $p = [$id];
        if ($kapsamKolon !== '') {
            [$ek, $params] = self::kapsam($kapsamKolon);
            $sql .= $ek;
            $p = array_merge($p, $params);
        }
        $r = Db::one($sql, $p);
        if ($r === null) {
            throw new AppError('Kayıt bulunamadı.', 404);
        }
        return $r;
    }

    /** Sayfalı liste yanıtı */
    public static function sayfali(string $sqlSayim, string $sqlListe, array $params, array $q): array
    {
        [$s, $boy, $ofs] = self::sayfa($q);
        $toplam = (int)Db::val($sqlSayim, $params);
        $satirlar = Db::all($sqlListe . ' LIMIT ' . $boy . ' OFFSET ' . $ofs, $params);
        return [
            'items' => $satirlar,
            'meta' => [
                'sayfa'  => $s,
                'boy'    => $boy,
                'toplam' => $toplam,
                'sayfaSayisi' => (int)ceil($toplam / $boy),
            ],
        ];
    }

    /** Basit arama metni (LIKE için güvenli) */
    public static function arama(?string $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        }
        // LIKE joker karakterlerini kaçır
        $v = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
        return '%' . $v . '%';
    }
}
