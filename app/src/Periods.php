<?php
declare(strict_types=1);

/**
 * Dönem yönetimi.
 * Kural: aynı anda tek aktif dönem. Yeni dönem açılınca önceki kapanır.
 */
final class Periods
{
    public static function liste(): array
    {
        $satirlar = Db::all('SELECT * FROM periods ORDER BY year DESC');
        foreach ($satirlar as &$s) {
            $s['kurban_sayisi'] = (int)Db::val(
                'SELECT COUNT(*) FROM animals WHERE period_id = ?',
                [$s['id']]
            );
            $s['hisse_sayisi'] = (int)Db::val(
                'SELECT COUNT(*) FROM shares s JOIN animals a ON a.id = s.animal_id WHERE a.period_id = ?',
                [$s['id']]
            );
        }
        unset($s);
        return $satirlar;
    }

    public static function aktif(): ?array
    {
        return Db::one('SELECT * FROM periods WHERE is_active = 1 LIMIT 1');
    }

    /** Yeni dönem açar, aktif yapar; öncekini pasifleştirir. */
    public static function ac(array $govde): array
    {
        Auth::adminZorunlu();

        $v = V::make($govde)
            ->zorunlu('name', 'Dönem adı')
            ->metin('name', 'Dönem adı', 3, 120)
            ->zorunlu('year', 'Yıl')
            ->sayi('year', 'Yıl', 2000, 2100)
            ->dogrula();

        $yil = (int)$v['year'];
        $ad = trim((string)$v['name']);

        if ((int)Db::val('SELECT COUNT(*) FROM periods WHERE year = ?', [$yil]) > 0) {
            throw new AppError("{$yil} yılı için zaten bir dönem var.", 422);
        }

        return Db::tx(static function () use ($ad, $yil): array {
            $onceki = self::aktif();
            Db::exec('UPDATE periods SET is_active = 0, closed_at = ? WHERE is_active = 1', [Fmt::now()]);

            $id = Db::uuid();
            Db::exec(
                'INSERT INTO periods (id, name, year, is_active, started_at) VALUES (?,?,?,1,?)',
                [$id, $ad, $yil, Fmt::now()]
            );

            Audit::yaz(
                'donem_ac',
                'periods',
                $id,
                ['name' => $ad, 'year' => $yil],
                $onceki === null ? [] : ['id' => $onceki['id'], 'year' => (int)$onceki['year']]
            );

            return Db::one('SELECT * FROM periods WHERE id = ?', [$id]) ?? [];
        });
    }

    /** Dönem detayı (geçmiş dönemi salt okunur görmek için) */
    public static function detay(string $id): array
    {
        $d = Repo::bulVeya404('periods', $id);
        $d['kurban_sayisi'] = (int)Db::val('SELECT COUNT(*) FROM animals WHERE period_id = ?', [$id]);
        $d['hisse_sayisi'] = (int)Db::val(
            'SELECT COUNT(*) FROM shares s JOIN animals a ON a.id = s.animal_id WHERE a.period_id = ?',
            [$id]
        );
        return $d;
    }

    /** Yazma işlemleri için: aktif dönem yoksa hata */
    public static function aktifZorunlu(): array
    {
        $d = self::aktif();
        if ($d === null) {
            throw new AppError('Aktif dönem tanımlı değil. Önce Dönem Yönetimi\'nden bir dönem açın.', 409);
        }
        return $d;
    }

    /** Verilen dönem aktif mi? (geçmiş dönem salt okunur) */
    public static function yazilabilirMi(string $periodId): bool
    {
        $d = self::aktif();
        return $d !== null && $d['id'] === $periodId;
    }

    public static function yazmaZorunlu(string $periodId): void
    {
        if (!self::yazilabilirMi($periodId)) {
            throw new AppError(
                'Bu geçmiş bir dönem; düzenleme yapılamaz. Aktif döneme dönün.',
                403
            );
        }
    }
}
