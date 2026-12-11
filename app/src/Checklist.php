<?php
declare(strict_types=1);

/**
 * Panel yapılacaklar listesi — "Sırada sende".
 *
 * Dönemden bağımsızdır (kalıcı). Herkes kendi listesini tutmaz; tek bir
 * yönetici listesi vardır. Yazma yetkisi yalnız admin'dedir.
 *
 * Neden ayrı tablo: YAPILACAKLAR.md geliştirici notudur ve sunucuya yüklenmez.
 * Buradaki liste ise panelden işaretlenen, veritabanında tutulan operasyonel
 * kontrol listesidir.
 */
final class Checklist
{
    /** Panele "Git" düğmesi olarak bağlanabilecek sayfalar */
    public const LINKLER = [
        'panel', 'bolgeler', 'musteriler', 'hayvanlar', 'hisseler', 'odemeler',
        'kesim', 'dagitim', 'muhasebe', 'raporlar', 'kullanicilar', 'donem',
    ];

    /** Sıralama adımı — araya madde eklemek için boşluk bırakılır */
    private const SIRA_ADIMI = 10;

    /**
     * Gövde doğrulaması (veritabanı gerektirmez → test edilebilir).
     * @return array{item:string,note:?string,link:?string}
     */
    public static function govdeDogrula(array $govde, bool $kismi = false): array
    {
        $v = V::make($govde);

        if (!$kismi || array_key_exists('item', $govde)) {
            $v->zorunlu('item', 'Madde')->metin('item', 'Madde', 2, 200);
        }
        $v->metin('note', 'Not', 0, 500);
        if (!$kismi || array_key_exists('link', $govde)) {
            $v->secim('link', 'Bağlantı', self::LINKLER);
        }
        $veri = $v->dogrula();

        $cikti = [];
        if (array_key_exists('item', $veri)) {
            $cikti['item'] = trim((string)$veri['item']);
        }
        if (array_key_exists('note', $veri)) {
            $not = trim((string)($veri['note'] ?? ''));
            $cikti['note'] = $not === '' ? null : $not;
        }
        if (array_key_exists('link', $veri)) {
            $link = (string)($veri['link'] ?? '');
            $cikti['link'] = $link === '' ? null : $link;
        }
        return $cikti;
    }

    /**
     * Özet hesabı (saf fonksiyon → test edilebilir).
     * @param array<int,array> $satirlar
     * @return array{toplam:int,acik:int,biten:int,yuzde:int}
     */
    public static function ozetle(array $satirlar): array
    {
        $toplam = count($satirlar);
        $biten = 0;
        foreach ($satirlar as $s) {
            if (($s['done_at'] ?? null) !== null && ($s['done_at'] ?? '') !== '') {
                $biten++;
            }
        }
        $acik = $toplam - $biten;

        return [
            'toplam' => $toplam,
            'acik'   => $acik,
            'biten'  => $biten,
            'yuzde'  => $toplam === 0 ? 0 : (int)round($biten * 100 / $toplam),
        ];
    }

    /** Liste + özet. Açık maddeler önce gelir. */
    public static function liste(): array
    {
        Auth::adminZorunlu();

        $satirlar = Db::all(
            'SELECT c.id, c.item, c.note, c.link, c.sort_no, c.done_at,
                    c.created_at, c.updated_at, u.full_name AS yapan
               FROM checklist c
               LEFT JOIN users u ON u.id = c.done_by
              ORDER BY (c.done_at IS NULL) DESC, c.sort_no, c.created_at'
        );

        return [
            'items' => $satirlar,
            'ozet'  => self::ozetle($satirlar),
        ];
    }

    public static function ekle(array $govde): array
    {
        Auth::adminZorunlu();
        $veri = self::govdeDogrula($govde);

        $id = Db::uuid();
        $sira = (int)Db::val('SELECT COALESCE(MAX(sort_no), 0) FROM checklist') + self::SIRA_ADIMI;

        Db::exec(
            'INSERT INTO checklist (id, item, note, link, sort_no, created_by)
             VALUES (?,?,?,?,?,?)',
            [$id, $veri['item'], $veri['note'] ?? null, $veri['link'] ?? null, $sira,
             Auth::user()['id'] ?? null]
        );
        Audit::yaz('yapilacak_ekle', 'checklist', $id, ['item' => $veri['item']]);

        return self::bul($id);
    }

    public static function guncelle(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $eski = self::bul($id);
        $veri = self::govdeDogrula($govde, true);

        $alanlar = [];
        $params = [];
        foreach (['item', 'note', 'link'] as $alan) {
            if (array_key_exists($alan, $veri)) {
                $alanlar[] = "{$alan} = ?";
                $params[] = $veri[$alan];
            }
        }

        // done: true → işaretle, false → geri al
        if (array_key_exists('done', $govde)) {
            $yapildi = $govde['done'] === true || $govde['done'] === 1 || $govde['done'] === '1';
            $alanlar[] = 'done_at = ?';
            $params[] = $yapildi ? Fmt::now() : null;
            $alanlar[] = 'done_by = ?';
            $params[] = $yapildi ? (Auth::user()['id'] ?? null) : null;
        }

        if ($alanlar === []) {
            throw new AppError('Güncellenecek alan yok.', 422);
        }
        $alanlar[] = 'updated_at = ?';
        $params[] = Fmt::now();
        $params[] = $id;

        Db::exec('UPDATE checklist SET ' . implode(', ', $alanlar) . ' WHERE id = ?', $params);
        Audit::yaz('yapilacak_guncelle', 'checklist', $id, $veri, ['item' => $eski['item']]);

        return self::bul($id);
    }

    /** İşaretle / geri al */
    public static function tamamla(string $id): array
    {
        Auth::adminZorunlu();
        $mevcut = self::bul($id);
        $yeniDurum = $mevcut['done_at'] === null;

        Db::exec(
            'UPDATE checklist SET done_at = ?, done_by = ?, updated_at = ? WHERE id = ?',
            [$yeniDurum ? Fmt::now() : null, $yeniDurum ? (Auth::user()['id'] ?? null) : null,
             Fmt::now(), $id]
        );
        Audit::yaz(
            $yeniDurum ? 'yapilacak_tamam' : 'yapilacak_geri_al',
            'checklist',
            $id,
            ['item' => $mevcut['item']]
        );

        return self::bul($id);
    }

    public static function sil(string $id): array
    {
        Auth::adminZorunlu();
        $mevcut = self::bul($id);
        Db::exec('DELETE FROM checklist WHERE id = ?', [$id]);
        Audit::yaz('yapilacak_sil', 'checklist', $id, [], ['item' => $mevcut['item']]);
        return ['ok' => true];
    }

    /** Tek kayıt; yoksa 404 */
    private static function bul(string $id): array
    {
        if (!Db::uuidValid($id)) {
            throw new AppError('Madde bulunamadı.', 404);
        }
        $r = Db::one(
            'SELECT id, item, note, link, sort_no, done_at, created_at, updated_at
               FROM checklist WHERE id = ?',
            [$id]
        );
        if ($r === null) {
            throw new AppError('Madde bulunamadı.', 404);
        }
        return $r;
    }
}
