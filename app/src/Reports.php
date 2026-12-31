<?php
declare(strict_types=1);

/**
 * Raporlar. Tüm sorgular Auth::scope() ile bölge filtresinden geçer.
 * Ağır iş yok; sayfalama zorunlu.
 */
final class Reports
{
    /** Genel Bakış: KPI kartları + bölge grafiği + son işlemler */
    public static function ozet(): array
    {
        $d = Periods::aktifZorunlu();
        $pid = $d['id'];
        [$ek, $p] = Auth::scope('c.region_id');

        $satilanSql = "SELECT COUNT(*) FROM shares s
                         JOIN animals a ON a.id = s.animal_id
                         LEFT JOIN customers c ON c.id = s.customer_id
                        WHERE a.period_id = ? AND s.customer_id IS NOT NULL{$ek}";

        $bosSql = "SELECT COUNT(*) FROM shares s
                     JOIN animals a ON a.id = s.animal_id
                    WHERE a.period_id = ? AND s.customer_id IS NULL";

        $tahsilatSql = "SELECT COALESCE(SUM(pm.amount),0) FROM payments pm
                          LEFT JOIN customers c ON c.id = pm.customer_id
                         WHERE pm.period_id = ?{$ek}";

        $bekleyenSql = "SELECT COALESCE(SUM(s.price - s.paid_amount),0) FROM shares s
                          JOIN animals a ON a.id = s.animal_id
                          LEFT JOIN customers c ON c.id = s.customer_id
                         WHERE a.period_id = ? AND s.customer_id IS NOT NULL
                           AND s.paid_amount < s.price{$ek}";

        $teslimSql = "SELECT COUNT(*) FROM shares s
                        JOIN animals a ON a.id = s.animal_id
                        LEFT JOIN customers c ON c.id = s.customer_id
                       WHERE a.period_id = ? AND s.stage = 'TeslimEdildi'{$ek}";

        $kpi = [
            'buyukbas'      => (int)Db::val("SELECT COUNT(*) FROM animals WHERE period_id = ? AND type='BBAS'", [$pid]),
            'kucukbas'      => (int)Db::val("SELECT COUNT(*) FROM animals WHERE period_id = ? AND type='KBAS'", [$pid]),
            'satilan_hisse' => (int)Db::val($satilanSql, array_merge([$pid], $p)),
            'bos_hisse'     => (int)Db::val($bosSql, [$pid]),
            'tahsilat'      => (float)Db::val($tahsilatSql, array_merge([$pid], $p)),
            'bekleyen'      => (float)Db::val($bekleyenSql, array_merge([$pid], $p)),
            'teslim_edilen' => (int)Db::val($teslimSql, array_merge([$pid], $p)),
            'musteri'       => (int)Db::val("SELECT COUNT(*) FROM customers c WHERE c.is_archived = 0{$ek}", $p),
        ];

        // Bölgeye göre satış
        $bolgeSql = "SELECT r.id, r.name,
                            COUNT(s.id) AS hisse,
                            COALESCE(SUM(s.price),0) AS toplam,
                            COALESCE(SUM(s.paid_amount),0) AS odenen
                       FROM regions r
                       LEFT JOIN customers c ON c.region_id = r.id
                       LEFT JOIN shares s ON s.customer_id = c.id
                       LEFT JOIN animals a ON a.id = s.animal_id
                      WHERE (s.id IS NULL OR a.period_id = ?){$ek}
                      GROUP BY r.id, r.name
                      HAVING hisse > 0";
        $bolgeler = Db::all($bolgeSql, array_merge([$pid], $p));
        $bolgeler = Tr::sort($bolgeler, static fn(array $r): string => $r['name']);

        // Son işlemler
        $sonSql = "SELECT s.id, s.sale_date, s.price, s.share_no, s.stage,
                          c.name AS musteri, a.tag_no, r.name AS bolge
                     FROM shares s
                     JOIN animals a ON a.id = s.animal_id
                     JOIN customers c ON c.id = s.customer_id
                     LEFT JOIN regions r ON r.id = c.region_id
                    WHERE a.period_id = ?{$ek}
                    ORDER BY s.sale_date DESC, s.created_at DESC
                    LIMIT 10";

        return [
            'period'       => $d,
            'kpi'          => $kpi,
            'bolgeler'     => $bolgeler,
            'son_islemler' => Db::all($sonSql, array_merge([$pid], $p)),
        ];
    }

    /** Bölgeye göre özet */
    public static function bolgeOzeti(): array
    {
        $d = Periods::aktifZorunlu();
        [$ek, $p] = Auth::scope('c.region_id');

        $rows = Db::all(
            "SELECT r.id, r.name,
                    COUNT(DISTINCT c.id) AS musteri,
                    COUNT(s.id) AS hisse,
                    COALESCE(SUM(s.price),0) AS toplam,
                    COALESCE(SUM(s.paid_amount),0) AS odenen
               FROM regions r
               LEFT JOIN customers c ON c.region_id = r.id AND c.is_archived = 0
               LEFT JOIN shares s ON s.customer_id = c.id
               LEFT JOIN animals a ON a.id = s.animal_id
              WHERE (s.id IS NULL OR a.period_id = ?){$ek}
              GROUP BY r.id, r.name",
            array_merge([$d['id']], $p)
        );
        foreach ($rows as &$r) {
            $r['kalan'] = round((float)$r['toplam'] - (float)$r['odenen'], 2);
        }
        unset($r);
        return Tr::sort($rows, static fn(array $r): string => $r['name']);
    }

    /** İşlem listesi (tarih aralığı + bölge) */
    public static function islemler(array $q): array
    {
        $d = Periods::aktifZorunlu();
        [$ek, $p] = Auth::scope('c.region_id');

        $kosul = ' WHERE a.period_id = ?' . $ek;
        $params = array_merge([$d['id']], $p);

        if (!empty($q['baslangic'])) {
            $kosul .= ' AND s.sale_date >= ?';
            $params[] = (string)$q['baslangic'];
        }
        if (!empty($q['bitis'])) {
            $kosul .= ' AND s.sale_date <= ?';
            $params[] = (string)$q['bitis'];
        }
        if (!empty($q['bolge']) && Auth::rol() !== 'saha') {
            $kosul .= ' AND c.region_id = ?';
            $params[] = (string)$q['bolge'];
        }

        $sayim = "SELECT COUNT(*) FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    LEFT JOIN customers c ON c.id = s.customer_id{$kosul}";

        $liste = "SELECT s.id, s.sale_date, s.share_no, s.price, s.paid_amount,
                         s.payment_status, s.stage,
                         a.tag_no, a.type,
                         c.name AS musteri, r.name AS bolge
                    FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    LEFT JOIN customers c ON c.id = s.customer_id
                    LEFT JOIN regions r ON r.id = c.region_id
                   {$kosul}
                   ORDER BY s.sale_date DESC, c.name";

        return Repo::sayfali($sayim, $liste, $params, $q);
    }

    /** Borçlu listesi (kalan > 0) */
    public static function borclular(array $q): array
    {
        $d = Periods::aktifZorunlu();
        [$ek, $p] = Auth::scope('c.region_id');

        $kosul = ' WHERE a.period_id = ? AND s.customer_id IS NOT NULL
                     AND s.paid_amount < s.price' . $ek;
        $params = array_merge([$d['id']], $p);

        if (!empty($q['bolge']) && Auth::rol() !== 'saha') {
            $kosul .= ' AND c.region_id = ?';
            $params[] = (string)$q['bolge'];
        }

        $sayim = "SELECT COUNT(*) FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    JOIN customers c ON c.id = s.customer_id{$kosul}";

        $liste = "SELECT s.id, s.share_no, s.price, s.paid_amount,
                         (s.price - s.paid_amount) AS kalan,
                         a.tag_no, a.type,
                         c.id AS customer_id, c.name AS musteri, c.phone AS telefon,
                         r.name AS bolge
                    FROM shares s
                    JOIN animals a ON a.id = s.animal_id
                    JOIN customers c ON c.id = s.customer_id
                    LEFT JOIN regions r ON r.id = c.region_id
                   {$kosul}
                   ORDER BY kalan DESC";

        return Repo::sayfali($sayim, $liste, $params, $q);
    }

    /** Bilgisi eksik müşteriler: ücret, vekalet, telefon, adres */
    public static function bilgiEksikler(array $q): array
    {
        [$ek, $p] = Auth::scope('c.region_id');

        $kosullar = [
            'ucret'   => 'NOT EXISTS (SELECT 1 FROM payments pm WHERE pm.customer_id = c.id)',
            'vekalet' => 'c.vekalet = 0',
            'telefon' => "(c.phone IS NULL OR TRIM(c.phone) = '')",
            'adres'   => "(c.address IS NULL OR TRIM(c.address) = '')",
        ];

        $kosul = ' WHERE c.is_archived = 0 AND (' . implode(' OR ', $kosullar) . ')' . $ek;

        $eksik = isset($q['eksik']) ? trim((string)$q['eksik']) : '';
        if ($eksik !== '' && isset($kosullar[$eksik])) {
            $kosul .= ' AND ' . $kosullar[$eksik];
        }

        $sayim = "SELECT COUNT(*) FROM customers c{$kosul}";

        $liste = "SELECT c.id, c.name, c.phone, c.address, c.vekalet, r.name AS bolge,
                         CASE WHEN {$kosullar['ucret']} THEN 1 ELSE 0 END AS ucret_yok,
                         CASE WHEN {$kosullar['vekalet']} THEN 1 ELSE 0 END AS vekalet_yok,
                         CASE WHEN {$kosullar['telefon']} THEN 1 ELSE 0 END AS telefon_yok,
                         CASE WHEN {$kosullar['adres']} THEN 1 ELSE 0 END AS adres_yok
                    FROM customers c
                    LEFT JOIN regions r ON r.id = c.region_id
                   {$kosul}
                   ORDER BY c.name";

        $sonuc = Repo::sayfali($sayim, $liste, $p, $q);

        $etiketler = [
            'ucret_yok'   => 'Ücret',
            'vekalet_yok' => 'Vekalet',
            'telefon_yok' => 'Telefon',
            'adres_yok'   => 'Adres',
        ];
        foreach ($sonuc['items'] as &$i) {
            $eksikler = [];
            foreach ($etiketler as $anahtar => $etiket) {
                if ((int)($i[$anahtar] ?? 0) === 1) {
                    $eksikler[] = $etiket;
                }
            }
            $i['eksikler'] = implode(', ', $eksikler);
        }
        unset($i);

        return $sonuc;
    }

    /** Müşteri ödeme hareketleri (saat damgalı) */
    public static function odemeHareketleri(array $q): array
    {
        $d = Periods::aktifZorunlu();
        [$ek, $p] = Auth::scope('c.region_id');

        $kosul = ' WHERE pm.period_id = ?' . $ek;
        $params = array_merge([$d['id']], $p);

        if (!empty($q['baslangic'])) {
            $kosul .= ' AND DATE(pm.paid_at) >= ?';
            $params[] = (string)$q['baslangic'];
        }
        if (!empty($q['bitis'])) {
            $kosul .= ' AND DATE(pm.paid_at) <= ?';
            $params[] = (string)$q['bitis'];
        }

        $sayim = "SELECT COUNT(*) FROM payments pm
                    LEFT JOIN customers c ON c.id = pm.customer_id{$kosul}";

        $liste = "SELECT pm.id, pm.paid_at, pm.amount, pm.method, pm.description, pm.receipt_no,
                         c.name AS musteri, r.name AS bolge,
                         a.tag_no, s.share_no, u.full_name AS tahsildar
                    FROM payments pm
                    LEFT JOIN customers c ON c.id = pm.customer_id
                    LEFT JOIN regions r ON r.id = c.region_id
                    LEFT JOIN shares s ON s.id = pm.share_id
                    LEFT JOIN animals a ON a.id = s.animal_id
                    LEFT JOIN users u ON u.id = pm.collected_by
                   {$kosul}
                   ORDER BY pm.paid_at DESC";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);
        $sonuc['meta']['toplam_tahsilat'] = (float)Db::val(
            "SELECT COALESCE(SUM(pm.amount),0) FROM payments pm LEFT JOIN customers c ON c.id = pm.customer_id{$kosul}",
            $params
        );
        foreach ($sonuc['items'] as &$i) {
            $i['paid_at_tr'] = Fmt::dateTime($i['paid_at']);
            $i['amount_tr'] = Fmt::money2($i['amount']);
        }
        unset($i);
        return $sonuc;
    }

    /** Muhasebe: otomatik + manuel, kâr/zarar */
    public static function muhasebe(array $q): array
    {
        Auth::finansZorunlu();
        $d = Periods::aktifZorunlu();

        $kosul = ' WHERE period_id = ?';
        $params = [$d['id']];
        if (!empty($q['baslangic'])) {
            $kosul .= ' AND entry_date >= ?';
            $params[] = (string)$q['baslangic'];
        }
        if (!empty($q['bitis'])) {
            $kosul .= ' AND entry_date <= ?';
            $params[] = (string)$q['bitis'];
        }
        if (!empty($q['tur'])) {
            $kosul .= ' AND type = ?';
            $params[] = (string)$q['tur'];
        }

        $gelir = (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM accounting WHERE period_id = ? AND type='gelir'", [$d['id']]);
        $gider = (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM accounting WHERE period_id = ? AND type='gider'", [$d['id']]);

        $sayim = "SELECT COUNT(*) FROM accounting{$kosul}";
        $liste = "SELECT * FROM accounting{$kosul} ORDER BY entry_date DESC, created_at DESC";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);

        // Kategori dökümü
        $kategoriler = Db::all(
            'SELECT type, category, SUM(amount) AS toplam, COUNT(*) AS adet
               FROM accounting WHERE period_id = ?
              GROUP BY type, category ORDER BY toplam DESC',
            [$d['id']]
        );

        return [
            'items'      => $sonuc['items'],
            'meta'       => $sonuc['meta'],
            'ozet'       => [
                'gelir' => $gelir,
                'gider' => $gider,
                'kar'   => round($gelir - $gider, 2),
            ],
            'kategoriler' => $kategoriler,
        ];
    }

    public static function muhasebeEkle(array $govde): array
    {
        Auth::finansZorunlu();
        $d = Periods::aktifZorunlu();

        $v = V::make($govde)
            ->zorunlu('type', 'Tür')
            ->secim('type', 'Tür', ['gelir', 'gider'])
            ->zorunlu('category', 'Kategori')
            ->metin('category', 'Kategori', 2, 80)
            ->zorunlu('amount', 'Tutar')
            ->sayi('amount', 'Tutar', 0.01)
            ->tarih('entry_date', 'Tarih')
            ->metin('description', 'Açıklama', 0, 255)
            ->dogrula();

        $id = Db::uuid();
        Db::exec(
            'INSERT INTO accounting (id, period_id, type, category, amount, entry_date,
                                     description, source, created_by)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [
                $id, $d['id'], (string)$v['type'], trim((string)$v['category']),
                (float)$v['amount'], $v['entry_date'] ?? Fmt::today(),
                $v['description'] ?? null, 'manuel', Auth::user()['id'] ?? null,
            ]
        );
        Audit::yaz('muhasebe_ekle', 'accounting', $id, [
            'type' => $v['type'], 'amount' => (float)$v['amount'],
        ]);

        return Db::one('SELECT * FROM accounting WHERE id = ?', [$id]) ?? [];
    }

    public static function muhasebeSil(string $id): array
    {
        Auth::adminZorunlu();
        $k = Repo::bulVeya404('accounting', $id);
        Periods::yazmaZorunlu($k['period_id']);

        if ($k['source'] !== 'manuel') {
            throw new AppError(
                'Otomatik oluşan kayıt silinemez. Kaynağını (ödeme/hayvan) düzeltin.',
                409
            );
        }
        Db::exec('DELETE FROM accounting WHERE id = ?', [$id]);
        Audit::yaz('muhasebe_sil', 'accounting', $id, [], ['amount' => $k['amount']]);
        return ['ok' => true];
    }

    /** Tek ödeme için makbuz kartı (Ödeme Hareketleri → Makbuz düğmesi) */
    public static function odemeMakbuz(string $paymentId): array
    {
        Auth::require();

        $p = Db::one(
            "SELECT pm.id, pm.share_id, pm.paid_at, pm.amount, pm.method, pm.description, pm.receipt_no,
                    s.payment_status, s.stage,
                    c.name AS musteri, c.phone AS telefon, c.phone2 AS phone2, c.vekalet AS vekalet, c.address AS adres, c.region_id,
                    r.name AS bolge,
                    a.tag_no, a.type, a.slaughterhouse, a.kesim_sirasi, a.share_count,
                    s.share_no, s.price, s.paid_amount,
                    u.full_name AS tahsil_eden
               FROM payments pm
               JOIN customers c ON c.id = pm.customer_id
               LEFT JOIN regions r ON r.id = c.region_id
               LEFT JOIN shares s ON s.id = pm.share_id
               LEFT JOIN animals a ON a.id = s.animal_id
               LEFT JOIN users u ON u.id = pm.collected_by
              WHERE pm.id = ?",
            [$paymentId]
        );
        if ($p === null) {
            throw new AppError('Ödeme kaydı bulunamadı.', 404);
        }

        // Bölge yetkisi: saha yalnız kendi bölgesinin ödemesini görebilir
        if (Auth::rol() === 'saha' && $p['region_id'] !== Auth::bolge()) {
            throw new AppError('Bu ödemeyi görme yetkiniz yok.', 403);
        }

        $price  = (float)($p['price'] ?? 0);
        $paid   = (float)($p['paid_amount'] ?? 0);
        $kalan  = round(max(0.0, $price - $paid), 2);
        $turRaw   = ($p['type'] ?? '');
        $tur_ana  = ($turRaw === 'BBAS') ? 'Büyük Baş' : 'Küçük Baş';
        $tur_detay = ($turRaw === 'BBAS') ? 'Dana-Düve-İnek' : 'Erkek-Dişi';

        $gecmis = [];
        if ($p['share_id'] !== null) {
            $gecmis = Db::all(
                "SELECT paid_at, description, amount
                   FROM payments
                  WHERE share_id = ?
                  ORDER BY paid_at ASC, id ASC",
                [$p['share_id']]
            );
            foreach ($gecmis as &$g) {
                $g = [
                    'paid_at'    => $g['paid_at'],
                    'description'=> $g['description'] ?? null,
                    'amount'     => (float)$g['amount'],
                ];
            }
            unset($g);
        }

        return [
            'payment' => [
                'id'             => (string)$p['id'],
                'paid_at'        => (string)$p['paid_at'],
                'amount'         => (float)$p['amount'],
                'method'         => (string)$p['method'],
                'description'    => $p['description'] ?? null,
                'receipt_no'     => $p['receipt_no'] ?? null,
                'musteri'        => (string)($p['musteri'] ?? '—'),
                'telefon'        => $p['telefon'] ?? null,
                'phone2'         => $p['phone2'] ?? null,
                'vekalet'        => (bool)($p['vekalet'] ?? 0),
                'adres'          => $p['adres'] ?? null,
                'bolge'          => $p['bolge'] ?? null,
                'tag_no'         => $p['tag_no'] ?? null,
                'tur_ana'        => $tur_ana,
                'tur_detay'      => $tur_detay,
                'slaughterhouse' => $p['slaughterhouse'] ?? null,
                'kesim_sirasi'   => $p['kesim_sirasi'] ?? null,
                'share_no'       => $p['share_no'] !== null ? (int)$p['share_no'] : null,
                'share_count'    => $p['share_count'] !== null ? (int)$p['share_count'] : null,
                'price'          => $price,
                'paid_amount'    => $paid,
                'kalan'          => $kalan,
                'tahsil_eden'    => $p['tahsil_eden'] ?? null,
                'payment_status' => $p['payment_status'] ?? null,
                'stage'          => $p['stage'] ?? null,
            ],
            'gecmis' => $gecmis,
        ];
    }
}
