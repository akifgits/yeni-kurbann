<?php
declare(strict_types=1);

/**
 * Hayvanlar (dönemlik) ve hisse satışı.
 *
 * share_price veritabanında GENERATED → elle yazılmaz, ayrışamaz.
 * Hisse satışı: boş hisse müşteriye atanır, fiyat yazılır, ilk ödeme opsiyonel.
 */
final class Animals
{
    public static function liste(array $q): array
    {
        $d = Periods::aktifZorunlu();
        $pid = $d['id'];

        $kosul = ' WHERE a.period_id = ?';
        $params = [$pid];

        if (!empty($q['tur'])) {
            $kosul .= ' AND a.type = ?';
            $params[] = (string)$q['tur'];
        }
        if (!empty($q['durum'])) {
            $kosul .= ' AND a.status = ?';
            $params[] = (string)$q['durum'];
        }
        $ara = Repo::arama($q['q'] ?? null);
        if ($ara !== null) {
            $kosul .= ' AND (a.tag_no LIKE ? OR a.breed LIKE ?)';
            $params[] = $ara;
            $params[] = $ara;
        }
        if (($q['bos'] ?? '') === '1') {
            $kosul .= ' AND EXISTS (SELECT 1 FROM shares s WHERE s.animal_id = a.id AND s.customer_id IS NULL)';
        }

        $sayim = "SELECT COUNT(*) FROM animals a{$kosul}";
        $liste = "SELECT a.*,
                    (SELECT COUNT(*) FROM shares s WHERE s.animal_id = a.id AND s.customer_id IS NOT NULL) AS satilan_hisse,
                    (SELECT COUNT(*) FROM shares s WHERE s.animal_id = a.id AND s.customer_id IS NULL) AS bos_hisse
                  FROM animals a{$kosul}
                  ORDER BY a.tag_no";

        return Repo::sayfali($sayim, $liste, $params, $q);
    }

    public static function detay(string $id): array
    {
        $a = Repo::bulVeya404('animals', $id);
        $d = Periods::aktif();
        if ($d === null || $a['period_id'] !== $d['id']) {
            // Geçmiş dönem: salt okunur görüntüleme
            $a['salt_okunur'] = true;
        } else {
            $a['salt_okunur'] = false;
        }

        $a['hisseler'] = Db::all(
            'SELECT s.*, c.name AS musteri_adi, c.phone AS musteri_telefon,
                    r.name AS bolge
               FROM shares s
               LEFT JOIN customers c ON c.id = s.customer_id
               LEFT JOIN regions r ON r.id = c.region_id
              WHERE s.animal_id = ?
              ORDER BY s.share_no',
            [$id]
        );
        $a['satilan_hisse'] = count(array_filter($a['hisseler'], static fn($h) => $h['customer_id'] !== null));
        $a['bos_hisse'] = count($a['hisseler']) - $a['satilan_hisse'];
        return $a;
    }

    public static function ekle(array $govde): array
    {
        Auth::adminZorunlu();
        $d = Periods::aktifZorunlu();

        $v = V::make($govde)
            ->zorunlu('type', 'Tür')
            ->secim('type', 'Tür', ['BBAS', 'KBAS'])
            ->zorunlu('tag_no', 'Küpe / Hayvan No')
            ->metin('tag_no', 'Küpe / Hayvan No', 1, 40)
            ->sayi('buy_price', 'Alış fiyatı', 0)
            ->sayi('sale_price', 'Satış fiyatı', 0)
            ->sayi('share_count', 'Hisse sayısı', 1, 28)
            ->sayi('live_weight', 'Canlı kilo', 0)
            ->dogrula();

        $tur = (string)$v['type'];
        $küpe = trim((string)$v['tag_no']);
        $hisseSayisi = isset($v['share_count']) ? (int)$v['share_count'] : ($tur === 'KBAS' ? 1 : 7);

        // Küçükbaşta hisse bölünmesi yok
        if ($tur === 'KBAS' && $hisseSayisi !== 1) {
            throw new AppError('Küçükbaş hayvanda hisse sayısı 1 olmalıdır.', 422);
        }

        if ((int)Db::val(
            'SELECT COUNT(*) FROM animals WHERE period_id = ? AND tag_no = ?',
            [$d['id'], $küpe]
        ) > 0) {
            throw new AppError("«{$küpe}» küpe numarası bu dönemde zaten kayıtlı.", 422);
        }

        $id = Db::uuid();

        Db::tx(static function () use ($id, $govde, $v, $d, $tur, $küpe, $hisseSayisi): void {
            Db::exec(
                'INSERT INTO animals (id, period_id, type, tag_no, breed, age, live_weight,
                                      buy_price, sale_price, share_count, slaughterhouse)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $id,
                    $d['id'],
                    $tur,
                    $küpe,
                    $v['breed'] ?? null,
                    $v['age'] ?? null,
                    $v['live_weight'] ?? null,
                    (float)($v['buy_price'] ?? 0),
                    (float)($v['sale_price'] ?? 0),
                    $hisseSayisi,
                    $v['slaughterhouse'] ?? null,
                ]
            );

            // Boş hisseleri aç
            for ($i = 1; $i <= $hisseSayisi; $i++) {
                Db::exec(
                    'INSERT INTO shares (id, animal_id, share_no) VALUES (?,?,?)',
                    [Db::uuid(), $id, $i]
                );
            }

            // Alış muhasebeye gider olarak
            $alis = (float)($v['buy_price'] ?? 0);
            if ($alis > 0) {
                Db::exec(
                    'INSERT INTO accounting (id, period_id, type, category, amount, entry_date,
                                             description, source, source_id, created_by)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [Db::uuid(), $d['id'], 'gider', 'Hayvan Alımı', $alis, Fmt::today(),
                     "{$küpe} küpe no alım", 'hayvan_alim', $id, Auth::user()['id'] ?? null]
                );
            }

            Audit::yaz('hayvan_ekle', 'animals', $id, [
                'tag_no' => $küpe, 'type' => $tur, 'share_count' => $hisseSayisi,
            ]);
        });

        return self::detay($id);
    }

    public static function guncelle(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $a = Repo::bulVeya404('animals', $id);
        Periods::yazmaZorunlu($a['period_id']);

        $v = V::make($govde)
            ->zorunlu('tag_no', 'Küpe / Hayvan No')
            ->metin('tag_no', 'Küpe / Hayvan No', 1, 40)
            ->sayi('buy_price', 'Alış fiyatı', 0)
            ->sayi('sale_price', 'Satış fiyatı', 0)
            ->dogrula();

        $küpe = trim((string)$v['tag_no']);
        $cakisan = Db::val(
            'SELECT id FROM animals WHERE period_id = ? AND tag_no = ? AND id <> ?',
            [$a['period_id'], $küpe, $id]
        );
        if ($cakisan !== null) {
            throw new AppError("«{$küpe}» küpe numarası bu dönemde başka bir hayvanda kayıtlı.", 422);
        }

        Db::exec(
            'UPDATE animals SET tag_no=?, breed=?, age=?, live_weight=?,
                    buy_price=?, sale_price=?, slaughterhouse=?, status=?
             WHERE id = ?',
            [
                $küpe,
                $v['breed'] ?? $a['breed'],
                $v['age'] ?? $a['age'],
                $v['live_weight'] ?? $a['live_weight'],
                (float)($v['buy_price'] ?? $a['buy_price']),
                (float)($v['sale_price'] ?? $a['sale_price']),
                $v['slaughterhouse'] ?? $a['slaughterhouse'],
                $v['status'] ?? $a['status'],
                $id,
            ]
        );

        Audit::yaz('hayvan_guncelle', 'animals', $id, ['tag_no' => $küpe], ['tag_no' => $a['tag_no']]);
        return self::detay($id);
    }

    public static function sil(string $id): array
    {
        Auth::adminZorunlu();
        $a = Repo::bulVeya404('animals', $id);
        Periods::yazmaZorunlu($a['period_id']);

        $satilan = (int)Db::val(
            'SELECT COUNT(*) FROM shares WHERE animal_id = ? AND customer_id IS NOT NULL',
            [$id]
        );
        if ($satilan > 0) {
            throw new AppError(
                "Bu hayvanın {$satilan} satılmış hissesi var. Önce hisseleri iptal edin.",
                409
            );
        }

        Db::tx(static function () use ($id, $a): void {
            // Hayvanı kilitleyip satılmış hisse sayacını kilit altında yeniden say
            $hayvan = Db::one('SELECT id FROM animals WHERE id = ? FOR UPDATE', [$id]);
            if ($hayvan === null) {
                throw new AppError('Kayıt bulunamadı.', 404);
            }
            // Hisseleri de kilitle: uçuşta bir satış varsa commit'ini bekle, sayaç onu da görsün
            Db::all('SELECT id FROM shares WHERE animal_id = ? FOR UPDATE', [$id]);
            $kilitliSatilan = (int)Db::val(
                'SELECT COUNT(*) FROM shares WHERE animal_id = ? AND customer_id IS NOT NULL',
                [$id]
            );
            if ($kilitliSatilan > 0) {
                throw new AppError(
                    "Bu hayvanın {$kilitliSatilan} satılmış hissesi var. Önce hisseleri iptal edin.",
                    409
                );
            }

            $alisTutari = (float)Db::val(
                "SELECT COALESCE(SUM(amount), 0) FROM accounting WHERE source = 'hayvan_alim' AND source_id = ?",
                [$id]
            );

            // Alış gideri (kaynak: hayvan) ayna kaydı yetim kalmasın; hisse iptaliyle aynı silme deseni
            Db::exec(
                "DELETE FROM accounting WHERE source = 'hayvan_alim' AND source_id = ?",
                [$id]
            );
            Db::exec('DELETE FROM animals WHERE id = ?', [$id]);
            Audit::yaz('hayvan_sil', 'animals', $id, [], [
                'tag_no' => $a['tag_no'],
                'alis_muhasebe_tutari' => $alisTutari,
                'satilan_hisse' => $kilitliSatilan,
            ]);
        });
        return ['ok' => true];
    }

    /** Hisse satışı: boş hisse müşteriye atanır */
    public static function hisseSat(string $hayvanId, array $govde): array
    {
        $a = Repo::bulVeya404('animals', $hayvanId);
        Periods::yazmaZorunlu($a['period_id']);

        $v = V::make($govde)
            ->zorunlu('share_no', 'Hisse no')
            ->sayi('share_no', 'Hisse no', 1, 28)
            ->zorunlu('customer_id', 'Müşteri')
            ->uuid('customer_id', 'Müşteri')
            ->sayi('price', 'Fiyat', 0)
            ->sayi('paid_amount', 'Ödenen tutar', 0)
            ->dogrula();

        // Saha yalnız kendi bölgesindeki müşteriye satabilir
        $musteri = Repo::bulVeya404('customers', (string)$v['customer_id'], 'region_id');

        // Fiyat verilmezse hayvanın hisse fiyatını kullan
        $fiyat = isset($v['price']) && $v['price'] !== ''
            ? (float)$v['price']
            : (float)$a['share_price'];
        $odenen = (float)($v['paid_amount'] ?? 0);
        if ($odenen > $fiyat + 0.01) {
            throw new AppError('Ödenen tutar fiyattan büyük olamaz.', 422);
        }

        $durum = self::odemeDurumu($fiyat, $odenen);

        Db::tx(static function () use ($hayvanId, $v, $musteri, $fiyat, $odenen, $durum, $a): void {
            // Çift satışı önle: hisse kilit altında okunup boşluk kilit altında denetlenir (odemeEkle deseni)
            $hisse = Db::one(
                'SELECT * FROM shares WHERE animal_id = ? AND share_no = ? FOR UPDATE',
                [$hayvanId, (int)$v['share_no']]
            );
            if ($hisse === null) {
                throw new AppError('Belirtilen hisse numarası bulunamadı.', 404);
            }
            if ($hisse['customer_id'] !== null) {
                throw new AppError('Bu hisse zaten satılmış.', 409);
            }

            Db::exec(
                'UPDATE shares SET customer_id=?, price=?, paid_amount=?, payment_status=?, sale_date=? WHERE id=?',
                [$musteri['id'], $fiyat, $odenen, $durum, Fmt::today(), $hisse['id']]
            );

            if ($odenen > 0) {
                self::odemeKaydet($hisse['id'], $musteri['id'], $a['period_id'], $odenen, 'Nakit',
                    'Satışla birlikte ilk ödeme');
            }

            Db::exec('UPDATE customers SET last_interaction_at = ? WHERE id = ?', [Fmt::now(), $musteri['id']]);

            Audit::yaz('hisse_satis', 'shares', $hisse['id'], [
                'customer' => $musteri['id'],
                'price' => $fiyat,
                'paid' => $odenen,
                'tag_no' => $a['tag_no'],
                'share_no' => (int)$hisse['share_no'],
            ]);
        });

        return self::detay($hayvanId);
    }

    /** Satışı iptal et: hisse boşaltılır, ödemeler geri alınır */
    public static function hisseIptal(string $hayvanId, int $hisseNo): array
    {
        Auth::adminZorunlu();
        $a = Repo::bulVeya404('animals', $hayvanId);
        Periods::yazmaZorunlu($a['period_id']);

        $hisse = Db::one(
            'SELECT * FROM shares WHERE animal_id = ? AND share_no = ?',
            [$hayvanId, $hisseNo]
        );
        if ($hisse === null) {
            throw new AppError('Hisse bulunamadı.', 404);
        }
        if ($hisse['customer_id'] === null) {
            throw new AppError('Bu hisse zaten boş.', 409);
        }
        if (in_array($hisse['stage'], ['SurucuAldi', 'TeslimEdildi'], true)) {
            throw new AppError('Teslimat başlamış hisse iptal edilemez.', 409);
        }

        Db::tx(static function () use ($a, $hayvanId, $hisseNo): void {
            // Önce hisseyi kilitle (odemeEkle ile aynı kilit sırası: shares -> payments/accounting);
            // kontroller kilit altında yeniden doğrulanır
            $kilitli = Db::one(
                'SELECT * FROM shares WHERE animal_id = ? AND share_no = ? FOR UPDATE',
                [$hayvanId, $hisseNo]
            );
            if ($kilitli === null) {
                throw new AppError('Hisse bulunamadı.', 404);
            }
            if ($kilitli['customer_id'] === null) {
                throw new AppError('Bu hisse zaten boş.', 409);
            }
            if (in_array($kilitli['stage'], ['SurucuAldi', 'TeslimEdildi'], true)) {
                throw new AppError('Teslimat başlamış hisse iptal edilemez.', 409);
            }

            // Muhasebe aynası silinir (ters kayıt değil): Reports toplamları accounting SUM'ından
            // gelir; amount > 0 CHECK'i negatif ters kaydı engeller ve otomatik kayıtlar zaten
            // muhasebeSil'de "kaynağı düzeltin" kuralına tabidir. İz, hisse_iptal audit'inde kalır.
            $odemeIdleri = Db::all(
                'SELECT id, amount FROM payments WHERE share_id = ? AND period_id = ? FOR UPDATE',
                [$kilitli['id'], $a['period_id']]
            );
            $odemeToplami = 0.0;
            foreach ($odemeIdleri as $odeme) {
                $odemeToplami += (float)$odeme['amount'];
                Db::exec(
                    "DELETE FROM accounting WHERE source = 'hisse_tahsilat' AND source_id = ?",
                    [$odeme['id']]
                );
            }

            Db::exec(
                'DELETE FROM payments WHERE share_id = ? AND period_id = ?',
                [$kilitli['id'], $a['period_id']]
            );
            Db::exec(
                'UPDATE shares SET customer_id=NULL, price=0, paid_amount=0,
                        payment_status="Bekliyor", sale_date=NULL, stage="Kesimhane"
                 WHERE id = ?',
                [$kilitli['id']]
            );
            Audit::yaz('hisse_iptal', 'shares', $kilitli['id'], [
                'tag_no' => $a['tag_no'], 'share_no' => $hisseNo, 'onceki_musteri' => $kilitli['customer_id'],
            ], [
                'silinen_odeme_idleri' => array_column($odemeIdleri, 'id'),
                'silinen_odeme_toplami' => round($odemeToplami, 2),
            ]);
        });

        return self::detay($hayvanId);
    }

    /** Geçerli ödeme yöntemleri (şema ENUM'u ile aynı) */
    public const ODEME_YONTEMLERI = ['Nakit', 'Havale', 'EFT', 'KrediKarti', 'Diger'];

    /** Ödenen tutara göre hisse ödeme durumu */
    public static function odemeDurumu(float $fiyat, float $odenen): string
    {
        if ($odenen <= 0) {
            return 'Bekliyor';
        }
        return $odenen + 0.01 >= $fiyat ? 'Odendi' : 'Kismi';
    }

    /**
     * Yeni ödemeyi kalan bakiyeye göre doğrular.
     * Kuruş toleransını kapatır: bakiye 100,00 iken 100,005 → 100,00 kaydedilir.
     * @return float kaydedilecek tutar
     */
    public static function odemeTutariDogrula(float $fiyat, float $odenen, float $tutar): float
    {
        if ($tutar <= 0) {
            throw new AppError('Ödeme tutarı sıfırdan büyük olmalıdır.', 422);
        }
        $kalan = round($fiyat - $odenen, 2);
        if ($kalan <= 0) {
            throw new AppError('Bu hissenin ödemesi zaten tamamlanmış.', 409);
        }
        if ($tutar > $kalan + 0.01) {
            throw new AppError(
                'Ödeme kalan bakiyeden (' . Fmt::money2($kalan) . ') büyük olamaz.',
                422
            );
        }
        return min(round($tutar, 2), $kalan);
    }

    /**
     * Sonradan tahsilat: dağıtımdaki bir hisseye ödeme ekler.
     * Rota: POST /dagitim/{shareId}/odeme ({shareId} = hisse kimliği).
     */
    public static function odemeEkle(string $shareId, array $govde): array
    {
        Auth::require();

        $v = V::make($govde)
            ->zorunlu('amount', 'Ödeme tutarı')
            ->sayi('amount', 'Ödeme tutarı', 0.01)
            ->secim('method', 'Ödeme yöntemi', self::ODEME_YONTEMLERI)
            ->metin('description', 'Açıklama', 0, 255)
            ->dogrula();

        return Db::tx(static function () use ($shareId, $v): array {
            // Aynı hisseye eşzamanlı iki ödeme girilirse fazla tahsilatı önle
            $h = Db::one(
                'SELECT s.*, a.period_id, a.tag_no, c.region_id
                   FROM shares s
                   JOIN animals a ON a.id = s.animal_id
                   LEFT JOIN customers c ON c.id = s.customer_id
                  WHERE s.id = ?
                  FOR UPDATE',
                [$shareId]
            );
            if ($h === null) {
                throw new AppError('Hisse bulunamadı.', 404);
            }
            if ($h['customer_id'] === null) {
                throw new AppError('Boş hisseye ödeme girilemez. Önce satışı yapın.', 409);
            }
            if (Auth::rol() === 'saha') {
                $bolge = Auth::bolge();
                if ($bolge === null || $h['region_id'] !== $bolge) {
                    throw new AppError('Yalnız kendi bölgenizin hisselerine ödeme girebilirsiniz.', 403);
                }
            }
            Periods::yazmaZorunlu((string)$h['period_id']);

            $fiyat = (float)$h['price'];
            $odenen = (float)$h['paid_amount'];
            $tutar = self::odemeTutariDogrula($fiyat, $odenen, (float)$v['amount']);

            $yontem = isset($v['method']) && $v['method'] !== '' ? (string)$v['method'] : 'Nakit';
            $aciklama = isset($v['description']) && trim((string)$v['description']) !== ''
                ? trim((string)$v['description'])
                : null;

            $odemeId = self::odemeKaydet(
                (string)$h['id'],
                (string)$h['customer_id'],
                (string)$h['period_id'],
                $tutar,
                $yontem,
                $aciklama
            );

            $yeniOdenen = round($odenen + $tutar, 2);

            return [
                'ok'         => true,
                'payment_id' => $odemeId,
                'share'      => [
                    'id'             => $h['id'],
                    'tag_no'         => $h['tag_no'],
                    'price'          => $fiyat,
                    'paid_amount'    => $yeniOdenen,
                    'kalan'          => round(max(0.0, $fiyat - $yeniOdenen), 2),
                    'payment_status' => self::odemeDurumu($fiyat, $yeniOdenen),
                ],
            ];
        });
    }

    /** Ödeme kaydı + hisse bakiyesi güncelle (tek yerden) */
    public static function odemeKaydet(
        string $shareId,
        string $customerId,
        string $periodId,
        float $tutar,
        string $yontem,
        ?string $aciklama = null,
        ?string $makbuzNo = null
    ): string {
        if ($tutar <= 0) {
            throw new AppError('Ödeme tutarı sıfırdan büyük olmalıdır.', 422);
        }
        $izinli = self::ODEME_YONTEMLERI;
        if (!in_array($yontem, $izinli, true)) {
            throw new AppError('Geçersiz ödeme yöntemi.', 422);
        }

        $pid = Db::uuid();
        Db::exec(
            'INSERT INTO payments (id, period_id, customer_id, share_id, paid_at, amount, method,
                                   description, collected_by, receipt_no)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$pid, $periodId, $customerId, $shareId, Fmt::now(), $tutar, $yontem,
             $aciklama, Auth::user()['id'] ?? null, $makbuzNo]
        );

        // Hisse bakiyesi
        $h = Db::one('SELECT price, paid_amount FROM shares WHERE id = ?', [$shareId]);
        if ($h !== null) {
            $yeniOdenen = (float)$h['paid_amount'] + $tutar;
            $fiyat = (float)$h['price'];
            if ($yeniOdenen > $fiyat + 0.01) {
                $yeniOdenen = $fiyat;
            }
            $durum = self::odemeDurumu($fiyat, $yeniOdenen);
            Db::exec(
                'UPDATE shares SET paid_amount = ?, payment_status = ? WHERE id = ?',
                [$yeniOdenen, $durum, $shareId]
            );
        }

        // Muhasebe geliri
        Db::exec(
            'INSERT INTO accounting (id, period_id, type, category, amount, entry_date,
                                     description, source, source_id, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [Db::uuid(), $periodId, 'gelir', 'Hisse Tahsilatı', $tutar, Fmt::today(),
             $aciklama ?? 'Hisse ödemesi', 'hisse_tahsilat', $pid, Auth::user()['id'] ?? null]
        );

        Audit::yaz('odeme_ekle', 'payments', $pid, [
            'share_id' => $shareId, 'amount' => $tutar, 'method' => $yontem,
        ]);

        return $pid;
    }
}
