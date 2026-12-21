<?php
declare(strict_types=1);

/**
 * Kesim planlama (dönemlik).
 * Plan tamamlandığında ilgili hayvanların status'ü "Kesildi" olur.
 */
final class Slaughter
{
    private static ?bool $siraVar = null;

    /** kesim_sirasi sütunu var mı (Animals::siraKolonuVar deseni; yoksa liste bozulmaz) */
    private static function siraKolonuVar(): bool
    {
        if (self::$siraVar === null) {
            self::$siraVar = Db::val("SHOW COLUMNS FROM animals LIKE 'kesim_sirasi'") !== null;
        }
        return self::$siraVar;
    }

    public static function liste(array $q): array
    {
        $d = Periods::aktifZorunlu();
        $kosul = ' WHERE p.period_id = ?';
        $params = [$d['id']];

        if (!empty($q['durum'])) {
            $kosul .= ' AND p.status = ?';
            $params[] = (string)$q['durum'];
        }

        $sayim = "SELECT COUNT(*) FROM slaughter_plans p{$kosul}";
        $liste = "SELECT p.*,
                    (SELECT COUNT(*) FROM slaughter_plan_animals pa WHERE pa.plan_id = p.id) AS hayvan_sayisi
                  FROM slaughter_plans p{$kosul}
                  ORDER BY p.planned_date DESC, p.planned_time";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);
        foreach ($sonuc['items'] as &$s) {
            $s['hayvanlar'] = Db::all(
                'SELECT a.id, a.tag_no, a.type, a.share_count, a.status
                   FROM slaughter_plan_animals pa JOIN animals a ON a.id = pa.animal_id
                  WHERE pa.plan_id = ? ORDER BY a.tag_no',
                [$s['id']]
            );
        }
        unset($s);
        return $sonuc;
    }

    public static function ekle(array $govde): array
    {
        Auth::adminZorunlu();
        $d = Periods::aktifZorunlu();

        $v = V::make($govde)
            ->zorunlu('planned_date', 'Tarih')
            ->tarih('planned_date', 'Tarih')
            ->zorunlu('slaughterhouse', 'Mezbaha')
            ->metin('slaughterhouse', 'Mezbaha', 2, 120)
            ->metin('staff', 'Personel', 0, 160)
            ->dogrula();

        $hayvanlar = (array)($govde['animal_ids'] ?? []);
        if ($hayvanlar === []) {
            throw new AppError('En az bir hayvan seçmelisiniz.', 422);
        }
        foreach ($hayvanlar as $hid) {
            if (!Db::uuidValid((string)$hid)) {
                throw new AppError('Geçersiz hayvan seçimi.', 422);
            }
        }

        // Hayvanlar bu döneme mi ait?
        $yer = implode(',', array_fill(0, count($hayvanlar), '?'));
        $bulunan = Db::all(
            "SELECT id FROM animals WHERE period_id = ? AND id IN ({$yer})",
            array_merge([$d['id']], $hayvanlar)
        );
        if (count($bulunan) !== count($hayvanlar)) {
            throw new AppError('Seçilen hayvanlardan bazıları bu döneme ait değil.', 422);
        }

        $id = Db::uuid();
        Db::tx(static function () use ($id, $govde, $v, $d, $hayvanlar): void {
            Db::exec(
                'INSERT INTO slaughter_plans (id, period_id, planned_date, planned_time,
                                              slaughterhouse, staff, status)
                 VALUES (?,?,?,?,?,?,?)',
                [
                    $id, $d['id'],
                    (string)$v['planned_date'],
                    $govde['planned_time'] ?? null,
                    trim((string)$v['slaughterhouse']),
                    $v['staff'] ?? null,
                    'Planlandi',
                ]
            );
            foreach ($hayvanlar as $hid) {
                Db::exec(
                    'INSERT IGNORE INTO slaughter_plan_animals (plan_id, animal_id) VALUES (?,?)',
                    [$id, (string)$hid]
                );
            }
            Audit::yaz('kesim_plani_ekle', 'slaughter_plans', $id, [
                'date' => $v['planned_date'], 'hayvan' => count($hayvanlar),
            ]);
        });

        return self::detay($id);
    }

    public static function detay(string $id): array
    {
        $p = Repo::bulVeya404('slaughter_plans', $id);
        $p['hayvanlar'] = Db::all(
            'SELECT a.* FROM slaughter_plan_animals pa JOIN animals a ON a.id = pa.animal_id
              WHERE pa.plan_id = ? ORDER BY a.tag_no',
            [$id]
        );
        return $p;
    }

    /** Planlanmış kaydı düzelt: tarih, saat, mezbaha, personel, hayvanlar */
    public static function duzelt(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $p = Repo::bulVeya404('slaughter_plans', $id);
        if ($p['status'] !== 'Planlandi') {
            throw new AppError('Yalnız planlanmış kayıtlar düzeltilebilir.', 409);
        }
        Periods::yazmaZorunlu($p['period_id']);

        $v = V::make($govde)
            ->zorunlu('planned_date', 'Tarih')
            ->tarih('planned_date', 'Tarih')
            ->zorunlu('slaughterhouse', 'Mezbaha')
            ->metin('slaughterhouse', 'Mezbaha', 2, 120)
            ->metin('staff', 'Personel', 0, 160)
            ->dogrula();

        $hayvanlar = (array)($govde['animal_ids'] ?? []);
        if ($hayvanlar === []) {
            throw new AppError('En az bir hayvan seçmelisiniz.', 422);
        }
        foreach ($hayvanlar as $hid) {
            if (!Db::uuidValid((string)$hid)) {
                throw new AppError('Geçersiz hayvan seçimi.', 422);
            }
        }

        $yer = implode(',', array_fill(0, count($hayvanlar), '?'));
        $bulunan = Db::all(
            "SELECT id FROM animals WHERE period_id = ? AND id IN ({$yer})",
            array_merge([$p['period_id']], $hayvanlar)
        );
        if (count($bulunan) !== count($hayvanlar)) {
            throw new AppError('Seçilen hayvanlardan bazıları bu döneme ait değil.', 422);
        }

        Db::tx(static function () use ($id, $govde, $v, $hayvanlar): void {
            Db::exec(
                'UPDATE slaughter_plans
                    SET planned_date = ?, planned_time = ?, slaughterhouse = ?, staff = ?
                  WHERE id = ?',
                [
                    (string)$v['planned_date'],
                    $govde['planned_time'] ?? null,
                    trim((string)$v['slaughterhouse']),
                    $v['staff'] ?? null,
                    $id,
                ]
            );
            Db::exec('DELETE FROM slaughter_plan_animals WHERE plan_id = ?', [$id]);
            foreach ($hayvanlar as $hid) {
                Db::exec(
                    'INSERT IGNORE INTO slaughter_plan_animals (plan_id, animal_id) VALUES (?,?)',
                    [$id, (string)$hid]
                );
            }
            Audit::yaz('kesim_plani_duzelt', 'slaughter_plans', $id, [
                'date' => $v['planned_date'], 'hayvan' => count($hayvanlar),
            ]);
        });

        return self::detay($id);
    }

    /** Planı tamamla: hayvanlar "Kesildi", hisseler "Parcalama"ya geçer */
    public static function tamamla(string $id): array
    {
        Auth::adminZorunlu();
        $p = Repo::bulVeya404('slaughter_plans', $id);

        if ($p['status'] === 'Tamamlandi') {
            throw new AppError('Bu plan zaten tamamlandı.', 409);
        }
        if ($p['status'] === 'Iptal') {
            throw new AppError('İptal edilmiş plan tamamlanamaz.', 409);
        }
        Periods::yazmaZorunlu($p['period_id']);

        Db::tx(static function () use ($p, $id): void {
            $hayvanlar = Db::all(
                'SELECT animal_id FROM slaughter_plan_animals WHERE plan_id = ?',
                [$id]
            );

            foreach ($hayvanlar as $h) {
                Db::exec('UPDATE animals SET status = ? WHERE id = ?', ['Kesildi', $h['animal_id']]);
                // Satılmış hisseler kesimhane aşamasından parçalamaya geçer
                Db::exec(
                    "UPDATE shares SET stage = 'Parcalama'
                      WHERE animal_id = ? AND customer_id IS NOT NULL AND stage = 'Kesimhane'",
                    [$h['animal_id']]
                );
            }

            Db::exec(
                'UPDATE slaughter_plans SET status = ?, completed_at = ? WHERE id = ?',
                ['Tamamlandi', Fmt::now(), $id]
            );

            Audit::yaz('kesim_tamamlandi', 'slaughter_plans', $id, [
                'hayvan' => count($hayvanlar),
            ]);
        });

        return self::detay($id);
    }

    public static function iptal(string $id): array
    {
        Auth::adminZorunlu();
        $p = Repo::bulVeya404('slaughter_plans', $id);
        if ($p['status'] === 'Tamamlandi') {
            throw new AppError('Tamamlanmış plan iptal edilemez.', 409);
        }
        Periods::yazmaZorunlu($p['period_id']);

        Db::exec('UPDATE slaughter_plans SET status = ? WHERE id = ?', ['Iptal', $id]);
        Audit::yaz('kesim_iptal', 'slaughter_plans', $id);
        return self::detay($id);
    }

    // ---------------- Et dağıtımı ----------------

    public const ASAMALAR = [
        'Kesimhane',
        'Parcalama',
        'Paketleme',
        'KesimhanedenTeslim',
        'DagitimBolgesineVerildi',
        'SurucuAldi',
        'TeslimEdildi',
    ];

    public const ASAMA_ETIKET = [
        'Kesimhane'                => 'Kesimhane',
        'Parcalama'                => 'Parçalama',
        'Paketleme'                => 'Paketleme',
        'KesimhanedenTeslim'       => 'Kesimhaneden Teslim Edildi',
        'DagitimBolgesineVerildi'  => 'Dağıtım Bölgesine Verildi',
        'SurucuAldi'               => 'Sürücü Aldı',
        'TeslimEdildi'             => 'Teslim Edildi',
    ];

    /** Dağıtım listesi: satılmış hisseler + aşama + alıcı */
    public static function dagitimListesi(array $q): array
    {
        $d = Periods::aktifZorunlu();
        [$ek, $p] = Auth::scope('c.region_id');

        $kosulTaban = ' WHERE a.period_id = ? AND s.customer_id IS NOT NULL' . $ek;
        $paramsTaban = array_merge([$d['id']], $p);

        if (!empty($q['bolge']) && Auth::rol() !== 'saha') {
            $kosulTaban .= ' AND c.region_id = ?';
            $paramsTaban[] = (string)$q['bolge'];
        }
        $ara = Repo::arama($q['q'] ?? null);
        if ($ara !== null) {
            $kosulTaban .= ' AND (c.name LIKE ? OR a.tag_no LIKE ?)';
            $paramsTaban[] = $ara;
            $paramsTaban[] = $ara;
        }

        $kosul = $kosulTaban;
        $params = $paramsTaban;
        if (!empty($q['asama'])) {
            $kosul .= ' AND s.stage = ?';
            $params[] = (string)$q['asama'];
        }

        $sayim = "SELECT COUNT(*) FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    LEFT JOIN customers c ON c.id = s.customer_id
                  {$kosul}";

        $kesimSirasiKolon = self::siraKolonuVar() ? 'a.kesim_sirasi' : 'NULL';
        $liste = "SELECT s.id, s.share_no, s.stage, s.payment_status,
                         s.price, s.paid_amount,
                         a.tag_no, a.type, a.share_count, a.slaughterhouse,
                         {$kesimSirasiKolon} AS kesim_sirasi,
                         c.name AS musteri, c.phone AS telefon, c.address AS adres,
                         r.name AS bolge, r.id AS bolge_id,
                         d.recipient AS teslim_alan, d.delivered_at, d.method AS teslim_yontemi
                    FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    LEFT JOIN customers c ON c.id = s.customer_id
                    LEFT JOIN regions r ON r.id = c.region_id
                    LEFT JOIN distributions d ON d.share_id = s.id
                  {$kosul}
                  ORDER BY r.name, c.name, a.tag_no";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);
        foreach ($sonuc['items'] as &$s) {
            $s['asama_etiketi'] = self::ASAMA_ETIKET[$s['stage']] ?? $s['stage'];
        }
        unset($s);

        $asamaSayilari = [];
        foreach (self::ASAMALAR as $asama) {
            $asamaSayilari[$asama] = 0;
        }
        $sayimSql = "SELECT s.stage AS asama, COUNT(*) AS adet
                       FROM shares s
                       JOIN animals a ON a.id = s.animal_id
                       LEFT JOIN customers c ON c.id = s.customer_id
                     {$kosulTaban}
                      GROUP BY s.stage";
        foreach (Db::all($sayimSql, $paramsTaban) as $satir) {
            $asamaSayilari[$satir['asama']] = (int)$satir['adet'];
        }
        $sonuc['ozet'] = [
            'asama_sayilari' => $asamaSayilari,
            'bekleyen'       => (int)array_sum($asamaSayilari) - ($asamaSayilari['TeslimEdildi'] ?? 0),
            'teslim_edildi'  => $asamaSayilari['TeslimEdildi'] ?? 0,
        ];

        return $sonuc;
    }

    /** Tek hissenin aşamasını ilerlet */
    public static function asamaIlerlet(string $shareId, string $yeniAsama): array
    {
        Auth::require();

        if (!in_array($yeniAsama, self::ASAMALAR, true)) {
            throw new AppError('Geçersiz aşama.', 422);
        }

        $s = Db::one(
            'SELECT s.*, a.period_id, c.region_id, c.id AS cid
               FROM shares s
               JOIN animals a ON a.id = s.animal_id
               LEFT JOIN customers c ON c.id = s.customer_id
              WHERE s.id = ?',
            [$shareId]
        );

        $s = self::yetkiKontrol($shareId, $s);
        Periods::yazmaZorunlu($s['period_id']);

        // Geri gitmek yasak: yalnız ileri veya aynı
        $mevcutIdx = array_search($s['stage'], self::ASAMALAR, true);
        $yeniIdx = array_search($yeniAsama, self::ASAMALAR, true);
        if ($yeniIdx < $mevcutIdx) {
            throw new AppError(
                'Aşama geriye alınamaz. Mevcut: ' . (self::ASAMA_ETIKET[$s['stage']] ?? $s['stage']),
                422
            );
        }
        if ($yeniAsama === 'TeslimEdildi') {
            throw new AppError('Teslim işlemi "Teslim Et" ile yapılır (alıcı bilgisi zorunlu).', 422);
        }

        Db::exec('UPDATE shares SET stage = ? WHERE id = ?', [$yeniAsama, $shareId]);
        Audit::yaz('asama_degistir', 'shares', $shareId, [
            'from' => $s['stage'], 'to' => $yeniAsama,
        ]);

        return ['ok' => true, 'stage' => $yeniAsama, 'etiket' => self::ASAMA_ETIKET[$yeniAsama]];
    }

    /** Teslim et: distributions kapanış kaydı + stage = TeslimEdildi (tek işlemde) */
    public static function teslimEt(string $shareId, array $govde): array
    {
        Auth::require();

        $v = V::make($govde)
            ->zorunlu('recipient', 'Teslim alan kişinin adı')
            ->metin('recipient', 'Teslim alan kişinin adı', 2, 120)
            ->secim('method', 'Yöntem', ['Elden', 'Kargo', 'Surucu', 'Diger'])
            ->dogrula();

        $s = Db::one(
            'SELECT s.*, a.period_id, c.region_id
               FROM shares s
               JOIN animals a ON a.id = s.animal_id
               LEFT JOIN customers c ON c.id = s.customer_id
              WHERE s.id = ?',
            [$shareId]
        );
        $s = self::yetkiKontrol($shareId, $s);
        Periods::yazmaZorunlu($s['period_id']);

        if ($s['stage'] === 'TeslimEdildi') {
            throw new AppError('Bu hisse zaten teslim edildi.', 409);
        }
        $mevcut = Db::val('SELECT share_id FROM distributions WHERE share_id = ?', [$shareId]);
        if ($mevcut !== null) {
            throw new AppError('Bu hisse için teslim kaydı zaten var.', 409);
        }

        Db::tx(static function () use ($shareId, $govde, $v, $s): void {
            Db::exec(
                'INSERT INTO distributions (share_id, recipient, delivered_at, method, delivered_by, note)
                 VALUES (?,?,?,?,?,?)',
                [
                    $shareId,
                    trim((string)$v['recipient']),
                    Fmt::now(),
                    (string)($v['method'] ?? 'Elden'),
                    Auth::user()['id'] ?? null,
                    $govde['note'] ?? null,
                ]
            );
            Db::exec("UPDATE shares SET stage = 'TeslimEdildi' WHERE id = ?", [$shareId]);
            Audit::yaz('teslim_et', 'distributions', $shareId, [
                'recipient' => $v['recipient'], 'method' => $v['method'] ?? 'Elden',
            ]);
        });

        return [
            'ok' => true,
            'stage' => 'TeslimEdildi',
            'etiket' => self::ASAMA_ETIKET['TeslimEdildi'],
        ];
    }

    /** Saha yalnız kendi bölgesinin hissesine dokunabilir */
    private static function yetkiKontrol(string $shareId, ?array $s): array
    {
        if ($s === null) {
            throw new AppError('Hisse bulunamadı.', 404);
        }
        if (Auth::rol() === 'saha') {
            $bolge = Auth::bolge();
            if ($bolge === null || $s['region_id'] !== $bolge) {
                throw new AppError('Yalnız kendi bölgenizin hisselerini işleyebilirsiniz.', 403);
            }
        }
        return $s;
    }
}
