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
    private static ?bool $siraVar = null;

    /** kesim_sirasi sütunu var mı (migration çalıştırılmadan liste bozulmaz) */
    private static function siraKolonuVar(): bool
    {
        if (self::$siraVar === null) {
            self::$siraVar = Db::val("SHOW COLUMNS FROM animals LIKE 'kesim_sirasi'") !== null;
        }
        return self::$siraVar;
    }

    /**
     * İkili resimden güvenli görsel türünü sihirli baytlarla algılar.
     * Yalnız raster türler kabul edilir; SVG (script taşıyabilir) yoktur.
     */
    public static function resimTuru(string $ikili): ?string
    {
        if (str_starts_with($ikili, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($ikili, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($ikili, 'GIF87a') || str_starts_with($ikili, 'GIF89a')) {
            return 'image/gif';
        }
        if (strlen($ikili) >= 12 && substr($ikili, 0, 4) === 'RIFF' && substr($ikili, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        return null;
    }

    private static function resimIkili(array $govde): ?string
    {
        if (!isset($govde['hayvan_resim']) || $govde['hayvan_resim'] === null || $govde['hayvan_resim'] === '') {
            return null;
        }
        $s = (string)$govde['hayvan_resim'];
        if (preg_match('/^data:image\/[^;]+;base64,/', $s) === 1) {
            $s = preg_replace('/^data:image\/[^;]+;base64,/', '', $s);
        }
        $ikili = base64_decode($s, true);
        if ($ikili === false || $ikili === '') {
            throw new AppError('Hayvan resmi okunamadı; lütfen geçerli bir JPEG, PNG, WEBP veya GIF dosyası seçin.', 422);
        }
        if (self::resimTuru($ikili) === null) {
            throw new AppError('Hayvan resmi yalnızca JPEG, PNG, WEBP veya GIF biçiminde olabilir.', 422);
        }
        return $ikili;
    }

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

        $siraSql = self::siraKolonuVar()
            ? "ORDER BY CASE WHEN a.status IN ('Hasta','Öldü') THEN 1 ELSE 0 END, a.kesim_sirasi IS NULL, a.kesim_sirasi, a.tag_no"
            : 'ORDER BY a.tag_no';

        $sayim = "SELECT COUNT(*) FROM animals a{$kosul}";
        $liste = "SELECT a.*,
                    (SELECT COUNT(*) FROM shares s WHERE s.animal_id = a.id AND s.customer_id IS NOT NULL) AS satilan_hisse,
                    (SELECT COUNT(*) FROM shares s WHERE s.animal_id = a.id AND s.customer_id IS NULL) AS bos_hisse
                  FROM animals a{$kosul}
                  {$siraSql}";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);

        // Liste yanıtında ham LONGBLOB olmasın: ikili veri json_encode'u bozar
        // ve çok sayıda fotoğraf listeyi şişirir. Yalnızca var/yok bilgisi verilir;
        // resim yetkili /hayvanlar/{id}/resim ucundan ayrı çekilir.
        foreach ($sonuc['items'] as &$satir) {
            $satir['resim_var'] = !empty($satir['hayvan_resim']);
            unset($satir['hayvan_resim']);
        }
        unset($satir);

        return $sonuc;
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

        // Ham resmi JSON'a basma: ikili veri json_encode'u bozar. Resim ayrı uçtan.
        $a['resim_var'] = !empty($a['hayvan_resim']);
        unset($a['hayvan_resim']);
        return $a;
    }

    /**
     * Hayvan resmini ikili olarak döndürür; rota katmanı başlıkları yazıp çıktıyı basar.
     * Yetki: merkezî yönlendirici zaten giriş zorunlu tutar; burada ek çağrı da vardır.
     *
     * @return array{ikili:string, tur:string}
     */
    public static function resimVer(string $id): array
    {
        Auth::require();
        $a = Repo::bulVeya404('animals', $id);
        $ikili = $a['hayvan_resim'] ?? null;
        if (!is_string($ikili) || $ikili === '') {
            throw new AppError('Bu hayvana ait resim bulunamadı.', 404);
        }
        $tur = self::resimTuru($ikili);
        if ($tur === null) {
            // Türü algılanamayan kayıt görsel olarak sunulmaz (SVG/HTML kaynaklı XSS riski).
            throw new AppError('Resim dosyası desteklenmeyen biçimde.', 415);
        }
        return ['ikili' => $ikili, 'tur' => $tur];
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
            ->ozel('hayvan_resim', 'Hayvan resmi', function ($v) {
                if ($v === null || $v === '') {
                    return true;
                }
                $s = (string)$v;
                if (preg_match('/^data:image\/[^;]+;base64,/', $s) === 1) {
                    $s = preg_replace('/^data:image\/[^;]+;base64,/', '', $s);
                }
                return base64_decode($s, true) !== false;
            })
            ->ozel('tur_detay', 'Tür Detayı', function ($v) {
                if ($v === null || $v === '') {
                    return true;
                }
                return mb_strlen(trim((string)$v), 'UTF-8') <= 60;
            })
            ->dogrula();

        $tur = (string)$v['type'];
        $küpe = trim((string)$v['tag_no']);
        $turDetay = isset($govde['tur_detay']) ? trim((string)$govde['tur_detay']) : null;
        if ($turDetay === '') {
            $turDetay = null;
        }
        $resim = self::resimIkili($govde);
        $hisseSayisi = isset($v['share_count']) ? (int)$v['share_count'] : ($tur === 'KBAS' ? 1 : 7);

        // Büyükbaş 7, küçükbaş 1 hisse (sabit)
        if ($tur === 'BBAS' && $hisseSayisi !== 7) {
            throw new AppError('Büyükbaş hayvanlarda hisse sayısı 7 olmalıdır.', 422);
        }
        if ($tur === 'KBAS' && $hisseSayisi !== 1) {
            throw new AppError('Küçükbaş hayvanda hisse sayısı 1 olmalıdır.', 422);
        }

        if ((int)Db::val(
            'SELECT COUNT(*) FROM animals WHERE period_id = ? AND tag_no = ?',
            [$d['id'], $küpe]
        ) > 0) {
            throw new AppError("«{$küpe}» küpe numarası bu dönemde zaten kayıtlı.", 422);
        }

        if (isset($govde['kesim_sirasi']) && is_numeric($govde['kesim_sirasi']) && !self::siraKolonuVar()) {
            throw new AppError('Kesim sırası kaydedilemedi: veritabanında kesim_sirasi sütunu yok. Önce migration SQL çalıştırın: ALTER TABLE animals ADD COLUMN kesim_sirasi DECIMAL(10,2) NULL;', 422);
        }

        $id = Db::uuid();

        Db::tx(static function () use ($id, $govde, $v, $d, $tur, $küpe, $turDetay, $hisseSayisi, $resim): void {
            $kolonlar = 'id, period_id, type, tag_no, breed, age, live_weight,
                         buy_price, sale_price, share_count, slaughterhouse, hayvan_resim, tur_detay';
            $degerler = '?,?,?,?,?,?,?,?,?,?,?,?,?';
            $params = [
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
                $resim,
                $turDetay,
            ];
            if (self::siraKolonuVar()) {
                $max = (float)(Db::val('SELECT COALESCE(MAX(kesim_sirasi),0) FROM animals WHERE period_id = ?', [$d['id']]) ?? 0);
                $verilen = $govde['kesim_sirasi'] ?? null;
                $kolonlar .= ', kesim_sirasi';
                $degerler .= ',?';
                $params[] = is_numeric($verilen) ? (float)$verilen : $max + 10;
            }
            Db::exec("INSERT INTO animals ({$kolonlar}) VALUES ({$degerler})", $params);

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

    /** Kesim sırasında bir adım yukarı/aşağı al (aynı grup içinde; hasta/ölü sonda kalır) */
    public static function siraDegistir(string $id, string $yon): array
    {
        Auth::adminZorunlu();
        if (!in_array($yon, ['yukari', 'asagi'], true)) {
            throw new AppError('Geçersiz yön.', 422);
        }
        if (!self::siraKolonuVar()) {
            throw new AppError('Kesim sırası sütunu yok. Önce migration SQL çalıştırın.', 422);
        }

        $a = Repo::bulVeya404('animals', $id);
        Periods::yazmaZorunlu($a['period_id']);
        $pid = $a['period_id'];

        $satirlar = Db::all(
            "SELECT id, status FROM animals WHERE period_id = ?
              ORDER BY CASE WHEN status IN ('Hasta','Öldü') THEN 1 ELSE 0 END,
                       kesim_sirasi IS NULL, kesim_sirasi, tag_no",
            [$pid]
        );

        $idx = null;
        foreach ($satirlar as $i => $s) {
            if ($s['id'] === $id) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new AppError('Hayvan bulunamadı.', 404);
        }

        $hedefIdx = $yon === 'yukari' ? $idx - 1 : $idx + 1;
        if ($hedefIdx < 0 || $hedefIdx >= count($satirlar)) {
            throw new AppError('Sıra sınırına ulaşıldı.', 422);
        }

        $grup = static fn(?string $st): int => in_array($st, ['Hasta', 'Öldü'], true) ? 1 : 0;
        if ($grup($satirlar[$idx]['status']) !== $grup($satirlar[$hedefIdx]['status'])) {
            throw new AppError('Hasta/ölü hayvanlar sağlıklı grubun dışına taşınamaz.', 422);
        }

        Db::tx(static function () use ($satirlar, $idx, $hedefIdx): void {
            [$satirlar[$idx], $satirlar[$hedefIdx]] = [$satirlar[$hedefIdx], $satirlar[$idx]];
            foreach ($satirlar as $i => $s) {
                Db::exec('UPDATE animals SET kesim_sirasi = ? WHERE id = ?', [($i + 1) * 10, $s['id']]);
            }
        });

        Audit::yaz('kesim_sirasi_degistir', 'animals', $id, ['yon' => $yon]);
        return self::detay($id);
    }

    public static function guncelle(string $id, array $govde): array
    {
        Auth::adminZorunlu();
        $a = Repo::bulVeya404('animals', $id);
        Periods::yazmaZorunlu($a['period_id']);

        if (array_key_exists('share_count', $govde)) {
            if ($a['type'] === 'BBAS' && (int)$govde['share_count'] !== 7) {
                throw new AppError('Büyükbaş hayvanlarda hisse sayısı 7 olmalıdır.', 422);
            }
            if ($a['type'] === 'KBAS' && (int)$govde['share_count'] !== 1) {
                throw new AppError('Küçükbaş hayvanda hisse sayısı 1 olmalıdır.', 422);
            }
        }

        $v = V::make($govde)
            ->zorunlu('tag_no', 'Küpe / Hayvan No')
            ->metin('tag_no', 'Küpe / Hayvan No', 1, 40)
            ->sayi('buy_price', 'Alış fiyatı', 0)
            ->sayi('sale_price', 'Satış fiyatı', 0)
            ->ozel('hayvan_resim', 'Hayvan resmi', function ($v) {
                if ($v === null || $v === '') {
                    return true;
                }
                $s = (string)$v;
                if (preg_match('/^data:image\/[^;]+;base64,/', $s) === 1) {
                    $s = preg_replace('/^data:image\/[^;]+;base64,/', '', $s);
                }
                return base64_decode($s, true) !== false;
            })
            ->ozel('tur_detay', 'Tür Detayı', function ($v) {
                if ($v === null || $v === '') {
                    return true;
                }
                return mb_strlen(trim((string)$v), 'UTF-8') <= 60;
            })
            ->dogrula();

        $küpe = trim((string)$v['tag_no']);
        $resim = self::resimIkili($govde);
        $cakisan = Db::val(
            'SELECT id FROM animals WHERE period_id = ? AND tag_no = ? AND id <> ?',
            [$a['period_id'], $küpe, $id]
        );
        if ($cakisan !== null) {
            throw new AppError("«{$küpe}» küpe numarası bu dönemde başka bir hayvanda kayıtlı.", 422);
        }

        // Sıra verilmiş ama sütun yoksa sessizce yutma: kullanıcıya açık söyle
        if (array_key_exists('kesim_sirasi', $govde) && is_numeric($govde['kesim_sirasi']) && !self::siraKolonuVar()) {
            throw new AppError('Kesim sırası kaydedilemedi: veritabanında kesim_sirasi sütunu yok. Önce migration SQL çalıştırın: ALTER TABLE animals ADD COLUMN kesim_sirasi DECIMAL(10,2) NULL;', 422);
        }

        $siraSql = '';
        $siraParams = [];
        if (self::siraKolonuVar() && array_key_exists('kesim_sirasi', $govde) && is_numeric($govde['kesim_sirasi'])) {
            $siraSql = ', kesim_sirasi = ?';
            $siraParams[] = (float)$govde['kesim_sirasi'];
        }

        $resimSql = '';
        $resimParams = [];
        if ($resim !== null) {
            $resimSql = ', hayvan_resim = ?';
            $resimParams[] = $resim;
        }

        $turDetaySql = '';
        $turDetayParams = [];
        if (array_key_exists('tur_detay', $govde)) {
            $turDetaySql = ', tur_detay = ?';
            $td = trim((string)$govde['tur_detay']);
            $turDetayParams[] = $td === '' ? null : $td;
        }

        Db::exec(
            'UPDATE animals SET tag_no=?, breed=?, age=?, live_weight=?,
                    buy_price=?, sale_price=?, slaughterhouse=?, status=?' . $siraSql . $resimSql . $turDetaySql . '
             WHERE id = ?',
            array_merge([
                $küpe,
                $v['breed'] ?? $a['breed'],
                $v['age'] ?? $a['age'],
                $v['live_weight'] ?? $a['live_weight'],
                (float)($v['buy_price'] ?? $a['buy_price']),
                (float)($v['sale_price'] ?? $a['sale_price']),
                $v['slaughterhouse'] ?? $a['slaughterhouse'],
                $v['status'] ?? $a['status'],
            ], $siraParams, $resimParams, $turDetayParams, [$id])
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

        if (in_array($a['status'], ['Hasta', 'Öldü'], true)) {
            throw new AppError('Hasta veya ölü hayvana hisse satılamaz.', 409);
        }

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

            // paid_amount burada 0 başlar; ilk ödeme odemeKaydet içinde tek kez eklenir.
            Db::exec(
                'UPDATE shares SET customer_id=?, price=?, paid_amount=0, payment_status=?, sale_date=? WHERE id=?',
                [$musteri['id'], $fiyat, $durum, Fmt::today(), $hisse['id']]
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

        // Çevrimdışı kuyruk tekrarında aynı ödemenin ikinci kez yazılmasını önleyen istek kimliği.
        $clientRequestId = self::istekKimligi($govde);

        $v = V::make($govde)
            ->zorunlu('amount', 'Ödeme tutarı')
            ->sayi('amount', 'Ödeme tutarı', 0.01)
            ->secim('method', 'Ödeme yöntemi', self::ODEME_YONTEMLERI)
            ->metin('description', 'Açıklama', 0, 255)
            ->dogrula();

        $kullaniciId = Auth::user()['id'] ?? null;
        $istenenTutar = round((float)($v['amount'] ?? 0), 2);
        $istenenYontem = isset($v['method']) && $v['method'] !== '' ? (string)$v['method'] : 'Nakit';

        try {
            return Db::tx(static function () use ($shareId, $v, $clientRequestId, $kullaniciId, $istenenTutar, $istenenYontem): array {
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

                $yontem = $istenenYontem;

                // Tekrar koruması (idempotency: aynı isteği ikinci kez işlememe):
                // tutar doğrulamasından ÖNCE bakılır; aynı ödeme zaten yazıldıysa
                // bakiye/muhasebe ikinci kez artmadan mevcut kayıtla dönülür.
                if ($clientRequestId !== null && $kullaniciId !== null) {
                    $mevcut = Db::one(
                        'SELECT id, share_id, amount, method FROM payments WHERE collected_by = ? AND client_request_id = ?',
                        [$kullaniciId, $clientRequestId]
                    );
                    if ($mevcut !== null) {
                        if (self::tekrarUyusmuyor($mevcut, $shareId, $istenenTutar, $yontem)) {
                            throw new AppError('Bu istek kimliği farklı bir ödeme için kullanılmış.', 409);
                        }
                        return self::odemeYaniti($h, (string)$mevcut['id'], (float)$h['paid_amount'], true);
                    }
                }

                $fiyat = (float)$h['price'];
                $odenen = (float)$h['paid_amount'];
                $tutar = self::odemeTutariDogrula($fiyat, $odenen, (float)$v['amount']);

                $aciklama = isset($v['description']) && trim((string)$v['description']) !== ''
                    ? trim((string)$v['description'])
                    : null;

                $odemeId = self::odemeKaydet(
                    (string)$h['id'],
                    (string)$h['customer_id'],
                    (string)$h['period_id'],
                    $tutar,
                    $yontem,
                    $aciklama,
                    null,
                    $clientRequestId
                );

                $yeniOdenen = round($odenen + $tutar, 2);

                return self::odemeYaniti($h, $odemeId, $yeniOdenen, false);
            });
        } catch (PDOException $e) {
            // Yarış yedeği: iki aynı istek aynı anda girerse benzersiz anahtar
            // (SQLSTATE 23000) ikinciyi durdurur; işlem geri alındıktan sonra
            // kazanan kaydı yeniden okuyup tekrar yanıtı verilir.
            $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
            if ($clientRequestId === null || $kullaniciId === null || $sqlState !== '23000') {
                throw $e;
            }
            $mevcut = Db::one(
                'SELECT id, share_id, amount, method FROM payments WHERE collected_by = ? AND client_request_id = ?',
                [$kullaniciId, $clientRequestId]
            );
            if ($mevcut === null) {
                throw $e;
            }
            if (self::tekrarUyusmuyor($mevcut, $shareId, $istenenTutar, $istenenYontem)) {
                throw new AppError('Bu istek kimliği farklı bir ödeme için kullanılmış.', 409);
            }
            $h = Db::one(
                'SELECT s.*, a.tag_no
                   FROM shares s
                   JOIN animals a ON a.id = s.animal_id
                  WHERE s.id = ?',
                [$shareId]
            );
            if ($h === null) {
                throw new AppError('Bu istek kimliği farklı bir ödeme için kullanılmış.', 409);
            }
            return self::odemeYaniti($h, (string)$mevcut['id'], (float)$h['paid_amount'], true);
        }
    }

    /** Gövdedeki istek kimliğini (clientRequestId / client_request_id) doğrular; yoksa null */
    private static function istekKimligi(array $govde): ?string
    {
        $ham = $govde['clientRequestId'] ?? null;
        if ($ham === null || $ham === '') {
            $ham = $govde['client_request_id'] ?? null;
        }
        if ($ham === null || $ham === '') {
            return null;
        }
        if (!is_string($ham) || preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_]{7,63}$/', $ham) !== 1) {
            throw new AppError('Geçersiz istek kimliği.', 422);
        }
        return $ham;
    }

    /** Mevcut ödeme kaydı bu tekrar isteğiyle uyuşmuyor mu? */
    private static function tekrarUyusmuyor(array $mevcut, string $shareId, float $tutar, string $yontem): bool
    {
        return (string)($mevcut['share_id'] ?? '') !== $shareId
            || round((float)($mevcut['amount'] ?? 0), 2) !== round($tutar, 2)
            || (string)($mevcut['method'] ?? '') !== $yontem;
    }

    /** Ödeme yanıtı: normal yolda yeni kayıt, tekrar yolunda mevcut kayıt + 'tekrar' alanı */
    private static function odemeYaniti(array $h, string $odemeId, float $odenen, bool $tekrar = false): array
    {
        $fiyat = (float)$h['price'];
        $odenen = round($odenen, 2);

        return [
            'ok'         => true,
            'payment_id' => $odemeId,
            'share'      => [
                'id'             => $h['id'],
                'tag_no'         => $h['tag_no'] ?? null,
                'price'          => $fiyat,
                'paid_amount'    => $odenen,
                'kalan'          => round(max(0.0, $fiyat - $odenen), 2),
                'payment_status' => self::odemeDurumu($fiyat, $odenen),
            ],
        ] + ($tekrar ? ['tekrar' => true] : []);
    }

    /** Tek ödeme makbuzu: ödeme + hisse özeti + ödeme geçmişi */
    public static function odemeMakbuz(string $paymentId): array
    {
        Auth::require();

        $p = Db::one(
            'SELECT pm.id, pm.paid_at, pm.amount, pm.method, pm.description, pm.receipt_no, pm.share_id,
                    c.name AS musteri, c.region_id,
                    c.phone AS telefon, c.phone2, c.address AS adres, c.vekalet, c.ref_name AS referans,
                    a.tag_no, a.type, a.tur_detay, a.kesim_sirasi, a.breed, a.slaughterhouse,
                    s.share_no, s.price, s.paid_amount,
                    u.full_name AS tahsildar
               FROM payments pm
               LEFT JOIN customers c ON c.id = pm.customer_id
               LEFT JOIN shares s ON s.id = pm.share_id
               LEFT JOIN animals a ON a.id = s.animal_id
               LEFT JOIN users u ON u.id = pm.collected_by
              WHERE pm.id = ?',
            [$paymentId]
        );
        if ($p === null) {
            throw new AppError('Ödeme bulunamadı.', 404);
        }
        if (Auth::rol() === 'saha') {
            $bolge = Auth::bolge();
            if ($bolge === null || $p['region_id'] !== $bolge) {
                throw new AppError('Yalnız kendi bölgenizin ödemelerini görebilirsiniz.', 403);
            }
        }

        $gecmis = Db::all(
            'SELECT id, paid_at, amount, method, description FROM payments WHERE share_id = ? ORDER BY paid_at ASC, id ASC',
            [$p['share_id']]
        );

        // Ödemelerin paid_at/created_at saniye hassasiyetinde olması ve id'nin
        // rastgele UUID olması nedeniyle "bu ödemeye kadar" toplamı sıralamadan
        // hesaplamak güvenilmezdi (aynı saniyedeki iki ödeme yer değiştirebiliyordu).
        // Hissenin güncel ödenen tutarı kesin kayıt olduğundan makbuz onu kullanır.
        $kumulatif = round((float)($p['paid_amount'] ?? 0), 2);

        return [
            'odeme' => [
                'id'          => $p['id'],
                'paid_at'     => $p['paid_at'],
                'amount'      => (float)$p['amount'],
                'method'      => $p['method'],
                'description' => $p['description'],
                'receipt_no'  => $p['receipt_no'],
                'tahsildar'   => $p['tahsildar'],
            ],
            'musteri'            => $p['musteri'],
            'hisse'              => [
                'tag_no'   => $p['tag_no'],
                'share_no' => (int)$p['share_no'],
                'price'    => (float)$p['price'],
            ],
            'iletisim' => [
                'telefon' => $p['telefon'] ?? null,
                'phone2'  => $p['phone2'] ?? null,
                'adres'   => $p['adres'] ?? null,
                'referans'=> $p['referans'] ?? null,
                'vekalet' => (bool)($p['vekalet'] ?? false),
            ],
            'hayvan' => [
                'tur'            => (($p['type'] ?? '') === 'BBAS') ? 'Büyük Baş' : 'Küçük Baş',
                'bbas_turu'      => (($p['type'] ?? '') === 'BBAS') ? ($p['tur_detay'] ?? '') : '',
                'kbas_turu'      => (($p['type'] ?? '') === 'KBAS') ? ($p['tur_detay'] ?? '') : '',
                'irk'            => $p['breed'] ?? null,
                'kesim_sirasi'   => $p['kesim_sirasi'] ?? null,
                'kesimhane'      => $p['slaughterhouse'] ?? null,
                'share_no'       => (int)($p['share_no'] ?? 0),
            ],
            'toplam_odenen_after' => $kumulatif,
            'kalan_after'         => round((float)$p['price'] - $kumulatif, 2),
            'gecmis'              => $gecmis,
        ];
    }

    /** Ödeme düzeltme: tutar/yöntem/açıklama; hisse bakiyesi ve muhasebe kaydı da güncellenir */
    public static function odemeDuzelt(string $paymentId, array $govde): array
    {
        Auth::finansZorunlu();

        $v = V::make($govde)
            ->zorunlu('amount', 'Ödeme tutarı')
            ->sayi('amount', 'Ödeme tutarı', 0.01)
            ->secim('method', 'Ödeme yöntemi', self::ODEME_YONTEMLERI)
            ->metin('description', 'Açıklama', 0, 255)
            ->dogrula();

        return Db::tx(static function () use ($paymentId, $v): array {
            $p = Db::one(
                'SELECT pm.*, s.price, s.paid_amount
                   FROM payments pm
                   JOIN shares s ON s.id = pm.share_id
                  WHERE pm.id = ?
                  FOR UPDATE',
                [$paymentId]
            );
            if ($p === null) {
                throw new AppError('Ödeme bulunamadı.', 404);
            }
            Periods::yazmaZorunlu((string)$p['period_id']);

            $yeniTutar = round((float)$v['amount'], 2);
            $delta = round($yeniTutar - (float)$p['amount'], 2);
            $yeniOdenen = round((float)$p['paid_amount'] + $delta, 2);
            if ($yeniOdenen < -0.01 || $yeniOdenen > (float)$p['price'] + 0.01) {
                throw new AppError('Düzeltme sonrası ödenen toplam hisse fiyatını aşamaz.', 422);
            }

            $yontem = isset($v['method']) && $v['method'] !== '' ? (string)$v['method'] : $p['method'];
            $aciklama = isset($v['description']) && trim((string)$v['description']) !== ''
                ? trim((string)$v['description'])
                : null;

            Db::exec(
                'UPDATE payments SET amount = ?, method = ?, description = ? WHERE id = ?',
                [$yeniTutar, $yontem, $aciklama, $paymentId]
            );
            Db::exec(
                'UPDATE shares SET paid_amount = ?, payment_status = ? WHERE id = ?',
                [$yeniOdenen, self::odemeDurumu((float)$p['price'], $yeniOdenen), $p['share_id']]
            );
            Db::exec(
                "UPDATE accounting SET amount = ?, description = ? WHERE source = 'hisse_tahsilat' AND source_id = ?",
                [$yeniTutar, $aciklama ?? 'Hisse ödemesi', $paymentId]
            );

            Audit::yaz('odeme_duzelt', 'payments', $paymentId, [
                'amount' => $yeniTutar,
                'method' => $yontem,
            ], ['amount' => (float)$p['amount']]);

            return ['ok' => true];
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
        ?string $makbuzNo = null,
        ?string $clientRequestId = null
    ): string {
        if ($tutar <= 0) {
            throw new AppError('Ödeme tutarı sıfırdan büyük olmalıdır.', 422);
        }
        $izinli = self::ODEME_YONTEMLERI;
        if (!in_array($yontem, $izinli, true)) {
            throw new AppError('Geçersiz ödeme yöntemi.', 422);
        }

        $makbuzNo = ($makbuzNo !== null && trim($makbuzNo) !== '') ? trim($makbuzNo) : null;
        if ($makbuzNo === null) {
            // Dönem satırını kilitle: aynı anda iki ödeme aynı makbuz numarasını almasın.
            Db::one('SELECT id FROM periods WHERE id = ? FOR UPDATE', [$periodId]);
            $son = (int)Db::val("SELECT COALESCE(MAX(CAST(receipt_no AS UNSIGNED)), 0) FROM payments WHERE receipt_no REGEXP '^[0-9]+$'");
            $makbuzNo = (string)($son + 1);
        }

        $pid = Db::uuid();
        Db::exec(
            'INSERT INTO payments (id, period_id, customer_id, share_id, paid_at, amount, method,
                                   description, collected_by, receipt_no, client_request_id)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$pid, $periodId, $customerId, $shareId, Fmt::now(), $tutar, $yontem,
             $aciklama, Auth::user()['id'] ?? null, $makbuzNo, $clientRequestId]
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
