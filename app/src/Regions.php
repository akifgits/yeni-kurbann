<?php
declare(strict_types=1);

/**
 * Bölgeler ve bölge sürücüleri. Kalıcı veri (döneme bağlı değil).
 * Saha rolü: yalnız kendi bölgesini görür, yalnız sürücü ekleyip çıkarabilir.
 */
final class Regions
{
    private static ?bool $siraVar = null;

    /** kesim_sirasi sütunu var mı (Animals/Slaughter deseni; yoksa liste bozulmaz) */
    private static function siraKolonuVar(): bool
    {
        if (self::$siraVar === null) {
            self::$siraVar = Db::val("SHOW COLUMNS FROM animals LIKE 'kesim_sirasi'") !== null;
        }
        return self::$siraVar;
    }

    public static function liste(bool $surucuDahil = true): array
    {
        [$ek, $p] = Auth::scope('r.id');
        $satirlar = Db::all("SELECT r.* FROM regions r WHERE 1=1{$ek} ORDER BY r.name", $p);

        // Türkçe alfabetik sıralama (SQL COLLATE'e güvenmiyoruz)
        $satirlar = Tr::sort($satirlar, static fn(array $r): string => $r['name']);

        if ($surucuDahil) {
            foreach ($satirlar as &$s) {
                $s['suruculer'] = Db::all(
                    'SELECT id, name, phone FROM region_drivers WHERE region_id = ? ORDER BY name',
                    [$s['id']]
                );
                $s['musteri_sayisi'] = (int)Db::val(
                    'SELECT COUNT(*) FROM customers WHERE region_id = ?',
                    [$s['id']]
                );
            }
            unset($s);
        }
        return $satirlar;
    }

    /**
     * Bölgeler Excel'i için düz müşteri-hisse listesi.
     *
     * TEK birleşik sorgu: bölge + müşteri + (varsa) hisse/hayvan. Hissesi
     * olmayan müşteri LEFT JOIN sayesinde yine bir satır olarak gelir.
     * Yetki: Auth::scope('c.region_id') → saha yalnız kendi bölgesini görür.
     *
     * Arşivlenmiş müşteri listeye girmez (uygulamanın müşteri listesiyle aynı
     * varsayılan). Sıralama PHP'de Türkçe alfabeye göre: bölge, sonra müşteri;
     * aynı müşterinin hisseleri sorgunun küpe/hisse sırasını korur (usort
     * PHP 8'de kararlıdır). Kesim sırası hisse → hayvan üzerinden gelir;
     * hissesi olmayan müşteride boştur.
     *
     * $bolgeId verilirse yalnız o bölgenin satırları döner. Yetki kapsamı
     * yine Auth::scope'tan gelir: saha başka bir bölgeyi istese bile yalnız
     * kendi bölgesini görür.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function musteriSatirlari(?string $bolgeId = null): array
    {
        [$ek, $p] = Auth::scope('c.region_id');

        if ($bolgeId !== null && $bolgeId !== '') {
            $ek .= ' AND c.region_id = ?';
            $p[] = $bolgeId;
        }

        // Eski kurulumlarda sütun yoksa sorgu bozulmasın.
        $kesimSirasi = self::siraKolonuVar() ? 'a.kesim_sirasi' : 'NULL';

        $satirlar = Db::all(
            'SELECT r.name AS bolge,
                    c.name AS musteri,
                    c.phone,
                    c.address,
                    ' . $kesimSirasi . ' AS kesim_sirasi,
                    s.id AS share_id,
                    s.share_no
               FROM customers c
               JOIN regions r ON r.id = c.region_id
               LEFT JOIN shares s ON s.customer_id = c.id
               LEFT JOIN animals a ON a.id = s.animal_id
              WHERE c.is_archived = 0' . $ek . '
              ORDER BY r.name, c.name, a.tag_no, s.share_no',
            $p
        );

        usort($satirlar, static function (array $x, array $y): int {
            $k = strcmp(Tr::sortKey((string)$x['bolge']), Tr::sortKey((string)$y['bolge']));
            if ($k !== 0) {
                return $k;
            }
            return strcmp(Tr::sortKey((string)$x['musteri']), Tr::sortKey((string)$y['musteri']));
        });

        return $satirlar;
    }

    public static function detay(string $id): array
    {
        $r = Repo::bulVeya404('regions', $id, 'id');
        $r['suruculer'] = Db::all(
            'SELECT id, name, phone FROM region_drivers WHERE region_id = ? ORDER BY name',
            [$id]
        );
        $r['musteri_sayisi'] = (int)Db::val('SELECT COUNT(*) FROM customers WHERE region_id = ?', [$id]);
        return $r;
    }

    public static function ekle(array $govde): array
    {
        Auth::adminZorunlu();

        $v = V::make($govde)
            ->zorunlu('name', 'Bölge adı')
            ->metin('name', 'Bölge adı', 2, 60)
            ->dogrula();

        // Türkçe "Baş Harf Büyük" dönüşümü
        $ad = Tr::title((string)$v['name']);
        $norm = Tr::key($ad);

        if ((int)Db::val('SELECT COUNT(*) FROM regions WHERE LOWER(TRIM(name)) = ?', [$norm]) > 0) {
            throw new AppError("«{$ad}» adlı bölge zaten var.", 422);
        }

        $id = Db::uuid();
        Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$id, $ad]);
        Audit::yaz('bolge_ekle', 'regions', $id, ['name' => $ad]);

        return Db::one('SELECT * FROM regions WHERE id = ?', [$id]) ?? [];
    }

    public static function guncelle(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $eski = Repo::bulVeya404('regions', $id);

        $v = V::make($govde)
            ->zorunlu('name', 'Bölge adı')
            ->metin('name', 'Bölge adı', 2, 60)
            ->dogrula();

        $ad = Tr::title((string)$v['name']);
        $norm = Tr::key($ad);

        $cakisan = Db::val(
            'SELECT id FROM regions WHERE LOWER(TRIM(name)) = ? AND id <> ?',
            [$norm, $id]
        );
        if ($cakisan !== null) {
            throw new AppError("«{$ad}» adlı bölge zaten var.", 422);
        }

        Db::exec('UPDATE regions SET name = ? WHERE id = ?', [$ad, $id]);
        Audit::yaz('bolge_guncelle', 'regions', $id, ['name' => $ad], ['name' => $eski['name']]);

        return Db::one('SELECT * FROM regions WHERE id = ?', [$id]) ?? [];
    }

    public static function sil(string $id): array
    {
        Auth::adminZorunlu();
        $bolge = Repo::bulVeya404('regions', $id);

        $musteri = (int)Db::val('SELECT COUNT(*) FROM customers WHERE region_id = ?', [$id]);
        if ($musteri > 0) {
            throw new AppError(
                "Bu bölgede {$musteri} müşteri var. Önce müşterileri başka bölgeye taşıyın.",
                409
            );
        }
        $kullanici = (int)Db::val('SELECT COUNT(*) FROM users WHERE region_id = ?', [$id]);
        if ($kullanici > 0) {
            throw new AppError('Bu bölgeye bağlı kullanıcı var. Önce kullanıcıyı başka bölgeye alın.', 409);
        }
        // Sürücüler şemada bölgeye CASCADE ile bağlı: koruma olmazsa sessizce silinirler.
        $surucu = (int)Db::val('SELECT COUNT(*) FROM region_drivers WHERE region_id = ?', [$id]);
        if ($surucu > 0) {
            throw new AppError(
                "Bu bölgede {$surucu} sürücü var. Önce sürücüleri silin.",
                409
            );
        }

        Db::exec('DELETE FROM regions WHERE id = ?', [$id]);
        Audit::yaz('bolge_sil', 'regions', $id, [], ['name' => $bolge['name']]);
        return ['ok' => true];
    }

    // ---------------- sürücüler ----------------

    public static function surucuEkle(string $bolgeId, array $govde): array
    {
        $bolge = Repo::bulVeya404('regions', $bolgeId, 'id');

        // Saha yalnız kendi bölgesine ekleyebilir
        if (!Auth::adminMi()) {
            if (Auth::rol() !== 'saha' || Auth::bolge() !== $bolgeId) {
                throw new AppError('Yalnız kendi bölgenize sürücü ekleyebilirsiniz.', 403);
            }
        }

        $v = V::make($govde)
            ->zorunlu('name', 'Sürücü adı')
            ->metin('name', 'Sürücü adı', 2, 80)
            ->telefon('phone', 'Telefon')
            ->dogrula();

        $id = Db::uuid();
        Db::exec(
            'INSERT INTO region_drivers (id, region_id, name, phone) VALUES (?,?,?,?)',
            [$id, $bolgeId, trim((string)$v['name']), $v['phone'] ?? null]
        );
        Audit::yaz('surucu_ekle', 'region_drivers', $id, ['region' => $bolge['name'], 'name' => $v['name']]);

        return Db::one('SELECT id, name, phone FROM region_drivers WHERE id = ?', [$id]) ?? [];
    }

    public static function surucuSil(string $bolgeId, string $surucuId): array
    {
        $surucu = Db::one('SELECT * FROM region_drivers WHERE id = ? AND region_id = ?', [$surucuId, $bolgeId]);
        if ($surucu === null) {
            throw new AppError('Sürücü bulunamadı.', 404);
        }

        if (!Auth::adminMi()) {
            if (Auth::rol() !== 'saha' || Auth::bolge() !== $bolgeId) {
                throw new AppError('Yalnız kendi bölgenizin sürücülerini yönetebilirsiniz.', 403);
            }
        }

        Db::exec('DELETE FROM region_drivers WHERE id = ?', [$surucuId]);
        Audit::yaz('surucu_sil', 'region_drivers', $surucuId, [], ['name' => $surucu['name']]);
        return ['ok' => true];
    }
}
