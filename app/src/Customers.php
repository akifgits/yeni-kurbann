<?php
declare(strict_types=1);

/**
 * Müşteriler. Kalıcı veri.
 *
 * TC: düz metin asla döndürülmez. Varsayılan gösterim tc_son2 maskeli;
 * tam değer yalnız admin + açık istek ("tc=1") + audit kaydı ile.
 *
 * Rıza: ticari ileti izni ayrı tutulur (6563 sayılı kanun).
 */
final class Customers
{
    /** Listede asla TC/telefon dışında hassas alan dönmez */
    private const LISTE_ALAN = 'c.id, c.no, c.name, c.phone, c.phone2, c.address, c.region_id,
                                c.ref_name, c.notes, c.vekalet, c.tc_son2, c.tc_enc,
                                c.ticari_ileti_izni, c.ticari_ileti_izni_at,
                                c.ticari_ileti_geri_at, c.iys_durum,
                                c.is_archived, c.created_at, r.name AS bolge_adi';

    public static function liste(array $q): array
    {
        [$ek, $p] = Auth::scope('c.region_id');

        $kosul = ' WHERE 1=1' . $ek;
        $params = $p;

        // Arama: ad / telefon
        $ara = Repo::arama($q['q'] ?? null);
        if ($ara !== null) {
            // i / İ / ı / I tek harfe indirgenir: "akif" -> "AKIF" ve "akıf" -> "AKIF" bulsun
            $kosul .= " AND (REPLACE(LOWER(c.name), 'ı', 'i') LIKE REPLACE(LOWER(?), 'ı', 'i')"
                    . " OR REPLACE(LOWER(c.phone), 'ı', 'i') LIKE REPLACE(LOWER(?), 'ı', 'i')"
                    . " OR REPLACE(LOWER(c.phone2), 'ı', 'i') LIKE REPLACE(LOWER(?), 'ı', 'i')"
                    . " OR REPLACE(LOWER(c.ref_name), 'ı', 'i') LIKE REPLACE(LOWER(?), 'ı', 'i'))";
            $params[] = $ara;
            $params[] = $ara;
            $params[] = $ara;
            $params[] = $ara;
        }
        // Bölge filtresi (admin için)
        if (!empty($q['bolge']) && Auth::rol() !== 'saha') {
            $kosul .= ' AND c.region_id = ?';
            $params[] = (string)$q['bolge'];
        }
        // Arşiv
        if (($q['arsiv'] ?? '0') !== '1') {
            $kosul .= ' AND c.is_archived = 0';
        }
        // Rıza filtresi (tanıtım listesi için)
        if (($q['izni'] ?? '') === '1') {
            $kosul .= ' AND c.ticari_ileti_izni = 1 AND c.ticari_ileti_geri_at IS NULL AND c.iys_durum <> "ret"';
        }

        $sayim = "SELECT COUNT(*) FROM customers c{$kosul}";
        $liste = "SELECT " . self::LISTE_ALAN . ",
                    (SELECT COALESCE(SUM(s.price),0) FROM shares s WHERE s.customer_id = c.id) AS toplam,
                    (SELECT COALESCE(SUM(s.paid_amount),0) FROM shares s WHERE s.customer_id = c.id) AS odenen
                  FROM customers c LEFT JOIN regions r ON r.id = c.region_id
                  {$kosul}
                  ORDER BY c.name";

        $sonuc = Repo::sayfali($sayim, $liste, $params, $q);

        // TC'yi maskele, müşteriye dönük alanları düzenle
        foreach ($sonuc['items'] as &$s) {
            $s = self::disariya($s);
        }
        unset($s);

        // Türkçe alfabetik sıralama
        $sonuc['items'] = Tr::sort($sonuc['items'], static fn(array $r): string => $r['name']);

        return $sonuc;
    }

    public static function detay(string $id, bool $tcIste = false): array
    {
        $c = Repo::bulVeya404('customers', $id, 'region_id');

        $c['bolge_adi'] = Db::val('SELECT name FROM regions WHERE id = ?', [$c['region_id']]);
        $c['suruculer'] = Db::all(
            'SELECT name, phone FROM region_drivers WHERE region_id = ? ORDER BY name',
            [$c['region_id']]
        );

        // Geçmiş (tüm dönemler)
        $c['hisseler'] = Db::all(
            'SELECT s.id, s.share_no, s.price, s.paid_amount, s.payment_status, s.stage, s.sale_date,
                    a.tag_no, a.type, p.year
               FROM shares s
               JOIN animals a ON a.id = s.animal_id
               JOIN periods p ON p.id = a.period_id
              WHERE s.customer_id = ?
              ORDER BY p.year DESC, a.tag_no, s.share_no',
            [$id]
        );
        $c['odemeler'] = Db::all(
            'SELECT id, paid_at, amount, method, description, receipt_no
               FROM payments WHERE customer_id = ? ORDER BY paid_at DESC',
            [$id]
        );

        $c['toplam'] = (float)Db::val('SELECT COALESCE(SUM(price),0) FROM shares WHERE customer_id = ?', [$id]);
        $c['odenen'] = (float)Db::val('SELECT COALESCE(SUM(paid_amount),0) FROM shares WHERE customer_id = ?', [$id]);
        $c['kalan'] = round($c['toplam'] - $c['odenen'], 2);

        // disariya() tc_enc'i silecek — önce sakla
        $tcEnc = $c['tc_enc'] ?? null;

        $c = self::disariya($c);

        // TC tam değeri: yalnız admin + açık istek + denetim kaydı
        if ($tcIste && Auth::tcGorebilirMi()) {
            $tam = Tc::decode($tcEnc);
            Audit::yaz('tc_goruntule', 'customers', $id, ['tc_son2' => $c['tc_son2']]);
            $c['tc'] = $tam;          // null olabilir (anahtar yok)
            $c['tc_gorunur'] = $tam !== null;
        }

        return $c;
    }

    public static function ekle(array $govde): array
    {
        $v = V::make($govde)
            ->zorunlu('name', 'Müşteri adı')
            ->metin('name', 'Müşteri adı', 2, 120)
            ->telefon('phone', 'Telefon')
            ->telefon('phone2', 'İkinci telefon')
            ->zorunlu('region_id', 'Bölge')
            ->uuid('region_id', 'Bölge')
            ->metin('ref_name', 'Referans', 0, 120)
            ->metin('address', 'Adres', 0, 2000)
            ->metin('notes', 'Not', 0, 2000)
            ->dogrula();

        // Saha yalnız kendi bölgesine müşteri ekler
        $bolgeId = (string)$v['region_id'];
        if (Auth::rol() === 'saha' && Auth::bolge() !== $bolgeId) {
            throw new AppError('Yalnız kendi bölgenize müşteri ekleyebilirsiniz.', 403);
        }
        if (Db::val('SELECT id FROM regions WHERE id = ?', [$bolgeId]) === null) {
            throw new AppError('Seçilen bölge bulunamadı.', 422);
        }

        $tcAlanlari = ['tc_enc' => null, 'tc_hash' => null, 'tc_son2' => null];
        $tc = trim((string)($v['tc'] ?? ''));
        if ($tc !== '') {
            if (!Auth::tcGorebilirMi()) {
                throw new AppError('TC kimlik numarasını yalnız yönetici girebilir.', 403);
            }
            $tcAlanlari = Tc::encode($tc);
            if (Tc::exists($tc)) {
                throw new AppError('Bu TC kimlik numarası zaten kayıtlı.', 422);
            }
        }

        $id = Db::uuid();
        Db::exec(
            'INSERT INTO customers (id, name, phone, phone2, address, region_id, ref_name, notes, vekalet,
                                    tc_enc, tc_hash, tc_son2,
                                    ticari_ileti_izni, ticari_ileti_izni_at, iletisim_kanallari,
                                    kvkk_aydinlatma_at, last_interaction_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $id,
                trim((string)$v['name']),
                $v['phone'] ?? null,
                $v['phone2'] ?? null,
                $v['address'] ?? null,
                $bolgeId,
                $v['ref_name'] ?? null,
                $v['notes'] ?? null,
                !empty($govde['vekalet']) ? 1 : 0,
                $tcAlanlari['tc_enc'],
                $tcAlanlari['tc_hash'],
                $tcAlanlari['tc_son2'],
                // Rıza: yalnız açık "evet" ile 1
                !empty($govde['ticari_ileti_izni']) ? 1 : 0,
                !empty($govde['ticari_ileti_izni']) ? Fmt::now() : null,
                !empty($govde['iletisim_kanallari'])
                    ? json_encode(array_values(array_intersect(
                        (array)$govde['iletisim_kanallari'],
                        ['sms', 'whatsapp', 'eposta']
                    )), JSON_UNESCAPED_UNICODE)
                    : null,
                Fmt::now(),
                Fmt::now(),
            ]
        );

        Audit::yaz('musteri_ekle', 'customers', $id, [
            'name' => $v['name'],
            'region_id' => $bolgeId,
            'tc_var' => $tcAlanlari['tc_hash'] !== null,
            'izni' => !empty($govde['ticari_ileti_izni']) ? 1 : 0,
        ]);

        return self::detay($id, false);
    }

    public static function guncelle(string $id, array $govde): array
    {
        $eski = Repo::bulVeya404('customers', $id, 'region_id');

        $v = V::make($govde)
            ->zorunlu('name', 'Müşteri adı')
            ->metin('name', 'Müşteri adı', 2, 120)
            ->telefon('phone', 'Telefon')
            ->telefon('phone2', 'İkinci telefon')
            ->zorunlu('region_id', 'Bölge')
            ->uuid('region_id', 'Bölge')
            ->metin('ref_name', 'Referans', 0, 120)
            ->metin('address', 'Adres', 0, 2000)
            ->metin('notes', 'Not', 0, 2000)
            ->dogrula();

        $bolgeId = (string)$v['region_id'];
        if (Auth::rol() === 'saha' && (Auth::bolge() !== $bolgeId || $eski['region_id'] !== $bolgeId)) {
            throw new AppError('Yalnız kendi bölgenizdeki müşterileri düzenleyebilirsiniz.', 403);
        }

        // TC değişikliği: yalnız admin, boş bırakılırsa korunur, "sil" ile temizlenir
        $tcSet = '';
        $tcParams = [];
        $tc = $govde['tc'] ?? null;
        if ($tc === '__sil__') {
            if (!Auth::tcGorebilirMi()) {
                throw new AppError('TC kimlik numarasını yalnız yönetici değiştirebilir.', 403);
            }
            $tcSet = ', tc_enc = NULL, tc_hash = NULL, tc_son2 = NULL';
        } elseif ($tc !== null && trim((string)$tc) !== '') {
            if (!Auth::tcGorebilirMi()) {
                throw new AppError('TC kimlik numarasını yalnız yönetici değiştirebilir.', 403);
            }
            $yeni = Tc::encode(trim((string)$tc));
            if (Tc::exists(trim((string)$tc), $id)) {
                throw new AppError('Bu TC kimlik numarası başka bir müşteride kayıtlı.', 422);
            }
            $tcSet = ', tc_enc = ?, tc_hash = ?, tc_son2 = ?';
            $tcParams = [$yeni['tc_enc'], $yeni['tc_hash'], $yeni['tc_son2']];
        }

        // Rıza: geri çekme damgası
        $iziVar = (int)$eski['ticari_ileti_izni'] === 1;
        $yeniIzin = !empty($govde['ticari_ileti_izni']) ? 1 : 0;
        $izinAt = $eski['ticari_ileti_izni_at'];
        $geriAt = $eski['ticari_ileti_geri_at'];
        if ($yeniIzin === 1 && !$iziVar) {
            $izinAt = Fmt::now();
            $geriAt = null;
        } elseif ($yeniIzin === 0 && $iziVar) {
            $geriAt = Fmt::now();
        }

        Db::exec(
            "UPDATE customers SET name=?, phone=?, phone2=?, address=?, region_id=?, ref_name=?, notes=?, vekalet=?,
                    ticari_ileti_izni=?, ticari_ileti_izni_at=?, ticari_ileti_geri_at=?,
                    iletisim_kanallari=?, last_interaction_at=?{$tcSet}
             WHERE id = ?",
            array_merge([
                trim((string)$v['name']),
                $v['phone'] ?? null,
                $v['phone2'] ?? null,
                $v['address'] ?? null,
                $bolgeId,
                $v['ref_name'] ?? null,
                $v['notes'] ?? null,
                !empty($govde['vekalet']) ? 1 : 0,
                $yeniIzin,
                $izinAt,
                $geriAt,
                !empty($govde['iletisim_kanallari'])
                    ? json_encode(array_values(array_intersect(
                        (array)$govde['iletisim_kanallari'],
                        ['sms', 'whatsapp', 'eposta']
                    )), JSON_UNESCAPED_UNICODE)
                    : $eski['iletisim_kanallari'],
                Fmt::now(),
            ], $tcParams, [$id])
        );

        Audit::yaz('musteri_guncelle', 'customers', $id, [
            'name' => $v['name'],
            'izni_degisti' => $iziVar !== ($yeniIzin === 1),
            'tc_degisti' => $tcSet !== '',
        ], ['name' => $eski['name']]);

        return self::detay($id, false);
    }

    public static function sil(string $id): array
    {
        Auth::adminZorunlu();
        $c = Repo::bulVeya404('customers', $id);

        $hisse = (int)Db::val('SELECT COUNT(*) FROM shares WHERE customer_id = ?', [$id]);
        if ($hisse > 0) {
            throw new AppError(
                "Bu müşterinin {$hisse} hissesi var. Silmek yerine arşivleyin.",
                409
            );
        }

        Db::exec('DELETE FROM customers WHERE id = ?', [$id]);
        Audit::yaz('musteri_sil', 'customers', $id, [], ['name' => $c['name']]);
        return ['ok' => true];
    }

    /** Arşivle: kayıt kalır, listede gizlenir */
    public static function arsivle(string $id, bool $arsivle = true): array
    {
        Auth::adminZorunlu();
        $c = Repo::bulVeya404('customers', $id);
        Db::exec('UPDATE customers SET is_archived = ? WHERE id = ?', [$arsivle ? 1 : 0, $id]);
        Audit::yaz($arsivle ? 'musteri_arsivle' : 'musteri_arsivden_cikar', 'customers', $id);
        return ['ok' => true, 'is_archived' => $arsivle];
    }

    /** Anonimleştirme ÖNERİ listesi (otomatik uygulanmaz) */
    public static function anonimAdaylar(int $yil = 5): array
    {
        Auth::adminZorunlu();
        $sinir = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))
            ->modify("-{$yil} years")->format('Y-m-d H:i:s');

        return Db::all(
            'SELECT id, name, region_id, last_interaction_at, created_at,
                    CASE WHEN tc_hash IS NULL THEN 0 ELSE 1 END AS tc_var
               FROM customers
              WHERE anonymized_at IS NULL
                AND (is_archived = 1 OR last_interaction_at < ?)
              ORDER BY last_interaction_at ASC
              LIMIT 200',
            [$sinir]
        );
    }

    /** Anonimleştirme: admin onayı ile çağrılır. Geri alınamaz. */
    public static function anonimlestir(string $id, bool $onay = false): array
    {
        Auth::adminZorunlu();
        if (!$onay) {
            throw new AppError('Anonimleştirme geri alınamaz; açık onay gerekir.', 422);
        }
        $c = Repo::bulVeya404('customers', $id);

        Db::exec(
            'UPDATE customers SET tc_enc=NULL, tc_hash=NULL, tc_son2=NULL,
                    phone=NULL, phone2=NULL, ref_name=NULL, address=NULL, notes=NULL, anonymized_at=?
             WHERE id = ?',
            [Fmt::now(), $id]
        );
        Audit::yaz('musteri_anonimlestir', 'customers', $id, ['anonimlestirildi' => true],
            ['tc_var' => $c['tc_hash'] !== null, 'telefon_var' => $c['phone'] !== null]);

        return ['ok' => true, 'mesaj' => 'Müşteri kişisel verileri silindi. Satış geçmişi korundu.'];
    }

    /** Dışarı verilecek biçim: tc_enc asla çıkmaz */
    private static function disariya(array $c): array
    {
        unset($c['tc_enc'], $c['tc_hash']);
        $c['tc_maske'] = Fmt::maskTc($c['tc_son2'] ?? null);
        $c['ticari_ileti_izni'] = (int)($c['ticari_ileti_izni'] ?? 0) === 1;
        if (isset($c['vekalet'])) {
            $c['vekalet'] = (int)$c['vekalet'] === 1;
        }
        if (isset($c['is_archived'])) {
            $c['is_archived'] = (int)$c['is_archived'] === 1;
        }
        // Tanıtım gönderilebilir mi? (6563 kuralı)
        $c['tanitim_gonderilebilir'] = $c['ticari_ileti_izni']
            && empty($c['ticari_ileti_geri_at'])
            && ($c['iys_durum'] ?? 'yok') !== 'ret';
        return $c;
    }

    /** Tanıtım/duyuru gönderim listesi — filtre AŞILAMAZ */
    public static function tanitimListesi(array $q): array
    {
        Auth::adminZorunlu();
        $kosul = ' WHERE c.ticari_ileti_izni = 1
                     AND c.ticari_ileti_geri_at IS NULL
                     AND c.iys_durum <> "ret"
                     AND c.is_archived = 0
                     AND c.anonymized_at IS NULL
                     AND c.phone IS NOT NULL';
        $params = [];
        if (!empty($q['bolge'])) {
            $kosul .= ' AND c.region_id = ?';
            $params[] = (string)$q['bolge'];
        }
        return Db::all(
            "SELECT c.id, c.name, c.phone, r.name AS bolge
               FROM customers c LEFT JOIN regions r ON r.id = c.region_id
               {$kosul} ORDER BY c.name",
            $params
        );
    }
}
