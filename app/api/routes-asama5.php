<?php
declare(strict_types=1);

/**
 * Aşama 5 rotaları: raporlar, muhasebe, etiket (girişli QR).
 */

// ---------------- Raporlar ----------------

$api->get('/rapor/ozet', static function (): array {
    Auth::require();
    return Reports::ozet();
});

$api->get('/rapor/bolgeler', static function (): array {
    Auth::require();
    return ['items' => Reports::bolgeOzeti()];
});

$api->get('/rapor/islemler', static function (): array {
    Auth::require();
    return Reports::islemler($_GET);
});

$api->get('/rapor/borclular', static function (): array {
    Auth::require();
    return Reports::borclular($_GET);
});

$api->get('/rapor/bilgi-eksikler', static function (): array {
    Auth::require();
    return Reports::bilgiEksikler($_GET);
});

$api->get('/rapor/odeme-hareketleri', static function (): array {
    Auth::require();
    return Reports::odemeHareketleri($_GET);
});

$api->get('/rapor/odeme-makbuz/{id}', static function (array $p): array {
    Auth::require();
    return Reports::odemeMakbuz($p['id']);
});

// ---------------- Muhasebe ----------------

$api->get('/muhasebe', static function (): array {
    return Reports::muhasebe($_GET);
});

$api->post('/muhasebe', static function (array $p, array $govde): array {
    return ['entry' => Reports::muhasebeEkle($govde)];
});

$api->delete('/muhasebe/{id}', static function (array $p): array {
    return Reports::muhasebeSil($p['id']);
});

// ---------------- Etiket (GİRİŞLİ QR) ----------------
// Karar (2026-12-01): QR dağıtım ekibi içindir. Anonim erişim YOK.

/** Etiket verisi: küpe, hisse, aşama, bölge, alıcı (TC/tutar YOK) */
$api->get('/etiket/{shareId}', static function (array $p): array {
    Auth::require();   // GİRİŞ ZORUNLU — anonim erişim yok
    $s = Repo::bulVeya404('shares', $p['shareId']);

    $a = Db::one('SELECT * FROM animals WHERE id = ?', [$s['animal_id']]);
    if ($a === null) {
        throw new AppError('Etiket verisi bulunamadı.', 404);
    }

    $c = $s['customer_id'] !== null
        ? Db::one('SELECT id, name, phone, address, region_id FROM customers WHERE id = ?', [$s['customer_id']])
        : null;

    // Saha yalnız kendi bölgesinin etiketini görebilir
    if (Auth::rol() === 'saha') {
        if ($c === null || $c['region_id'] !== Auth::bolge()) {
            throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
        }
    }

    $bolge = $c !== null
        ? Db::val('SELECT name FROM regions WHERE id = ?', [$c['region_id']])
        : null;

    $teslim = Db::one('SELECT recipient, delivered_at, method FROM distributions WHERE share_id = ?', [$s['id']]);

    // Log: etiket görüntüleme (hassas veri erişimi)
    Audit::yaz('etiket_goruntule', 'shares', $s['id'], ['tag_no' => $a['tag_no']]);

    return [
        'etiket' => [
            // Kişisel olmayan
            'tag_no'      => $a['tag_no'],
            'tur'         => $a['type'] === 'BBAS' ? 'Büyükbaş' : 'Küçükbaş',
            'hisse_no'    => (int)$s['share_no'],
            'asama'       => $s['stage'],
            'asama_etiket' => Slaughter::ASAMA_ETIKET[$s['stage']] ?? $s['stage'],
            'kesimhane'   => $a['slaughterhouse'],
            'bolge'       => $bolge,
            // Teslimat için (girişli erişim)
            'alici'       => $c['name'] ?? null,
            'telefon'     => $c['phone'] ?? null,
            'adres'       => $c['address'] ?? null,
            'teslim'      => $teslim,
            // ASLA dönmez: TC, tutar, ödeme
        ],
    ];
});

/** Etiket QR'ı (SVG) — yerel üretim, hiçbir dış servis yok */
$api->get('/etiket/{shareId}/qr', static function (array $p): void {
    Auth::require();   // GİRİŞ ZORUNLU
    $s = Repo::bulVeya404('shares', $p['shareId']);

    if (Auth::rol() === 'saha') {
        $c = $s['customer_id'] !== null
            ? Db::one('SELECT region_id FROM customers WHERE id = ?', [$s['customer_id']])
            : null;
        if ($c === null || $c['region_id'] !== Auth::bolge()) {
            throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
        }
    }

    $base = rtrim((string)Config::get('app.base_url', ''), '/');
    $url = $base . '/?etiket=' . $p['shareId'];

    $svg = Qr::svg($url, 600, 4);

    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Content-Disposition: inline; filename="etiket-' . $p['shareId'] . '.svg"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $svg;
    exit;
});

/** Etiket QR'ı (PNG, modül başına tam 16 px) — tarayıcı ölçeklemesi devrede değil */
$api->get('/etiket/{shareId}/qr.png', static function (array $p): void {
    Auth::require();   // GİRİŞ ZORUNLU
    $s = Repo::bulVeya404('shares', $p['shareId']);

    if (Auth::rol() === 'saha') {
        $c = $s['customer_id'] !== null
            ? Db::one('SELECT region_id FROM customers WHERE id = ?', [$s['customer_id']])
            : null;
        if ($c === null || $c['region_id'] !== Auth::bolge()) {
            throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
        }
    }

    $base = rtrim((string)Config::get('app.base_url', ''), '/');
    $url = $base . '/?etiket=' . $p['shareId'];

    $png = Qr::png($url, 16, 4);

    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="etiket-' . $p['shareId'] . '.png"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $png;
    exit;
});

/** Yazdırılabilir etiket sayfası (HTML, girişli) */
$api->get('/etiket/{shareId}/yazdir', static function (array $p): void {
    Auth::require();   // GİRİŞ ZORUNLU
    $s = Repo::bulVeya404('shares', $p['shareId']);
    $a = Db::one('SELECT * FROM animals WHERE id = ?', [$s['animal_id']]);
    $c = $s['customer_id'] !== null
        ? Db::one('SELECT name, phone, address, region_id FROM customers WHERE id = ?', [$s['customer_id']])
        : null;

    if (Auth::rol() === 'saha' && ($c === null || $c['region_id'] !== Auth::bolge())) {
        throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
    }

    $bolge = $c !== null ? Db::val('SELECT name FROM regions WHERE id = ?', [$c['region_id']]) : '—';
    $base = rtrim((string)Config::get('app.base_url', ''), '/');
    $url = $base . '/?etiket=' . $p['shareId'];
    $svg = Qr::svg($url, 400, 4);
    $etiket = Slaughter::ASAMA_ETIKET[$s['stage']] ?? $s['stage'];

    $e = static fn(?string $v): string => htmlspecialchars((string)($v ?? '—'), ENT_QUOTES, 'UTF-8');

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html lang="tr"><head><meta charset="utf-8">'
        . '<title>Etiket — ' . $e($a['tag_no']) . '</title>'
        . '<style>body{font:16px system-ui,sans-serif;margin:24px;color:#111}'
        . '.kart{max-width:420px;margin:0 auto;border:2px solid #111;border-radius:12px;padding:16px}'
        . 'h1{font-size:20px;margin:0 0 4px}.buyuk{font-size:28px;font-weight:700;letter-spacing:1px}'
        . 'dl{display:grid;grid-template-columns:auto 1fr;gap:6px 12px;margin:12px 0 0}'
        . 'dt{color:#555;font-size:14px}dd{margin:0;font-weight:600}'
        . '.qr{text-align:center;margin:12px 0}.qr svg{width:65mm;height:65mm}@media print{body{margin:0}.kart{border-width:1px}}</style>'
        . '</head><body><div class="kart">'
        . '<h1>ÇATI Kurban — Etiket</h1>'
        . '<div class="buyuk">' . $e($a['tag_no']) . ' / ' . (int)$s['share_no'] . '. hisse</div>'
        . '<dl>'
        . '<dt>Tür</dt><dd>' . ($a['type'] === 'BBAS' ? 'Büyükbaş' : 'Küçükbaş') . '</dd>'
        . '<dt>Aşama</dt><dd>' . $e($etiket) . '</dd>'
        . '<dt>Bölge</dt><dd>' . $e($bolge) . '</dd>'
        . '<dt>Alıcı</dt><dd>' . $e($c['name'] ?? '—') . '</dd>'
        . '<dt>Telefon</dt><dd>' . $e($c['phone'] ?? '—') . '</dd>'
        . '</dl>'
        . '<div class="qr">' . $svg . '</div>'
        . '<p style="font-size:12px;color:#333;word-break:break-all;margin:4px 0 0"><a href="' . $e($url) . '">' . $e($url) . '</a></p>'
        . '<p style="font-size:12px;color:#666;margin:8px 0 0">'
        . 'Bu etiket dağıtım ekibi içindir. TC kimlik ve ödeme bilgisi içermez.</p>'
        . '</div></body></html>';
    exit;
});

// ---------------- Mobil PWA ----------------
// Not: Api::json() zaten Cache-Control: no-store gönderir; aşağıdaki
// header() çağrısı bunu açıkça da garanti eder (bozuk önbellek riski yok).

/**
 * Küpe eşleştirme anahtarı: "2027-001", "2027-01" ve "2027/001" aynıdır.
 * Adımlar: kırp → Türkçe küçük harfe çevir (önce İ→i, I→ı; sonra
 * mb_strtolower) → harf/rakam dışı ayraç dizilerini tek "-" yap →
 * tamamen rakam olan parçalardaki baş sıfırları sil (boş kalırsa "0").
 * Örnek: "TR34-001" → "tr34-1"; "tr34-1" → "tr34-1".
 */
if (!function_exists('mobilKupeNormalize')) {
    function mobilKupeNormalize(string $girdi): string
    {
        $s = trim($girdi);
        $s = str_replace(['İ', 'I'], ['i', 'ı'], $s);
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? $s;
        $s = trim($s, '-');
        if ($s === '') {
            return '';
        }
        $parcalar = [];
        foreach (explode('-', $s) as $parca) {
            if ($parca !== '' && ctype_digit($parca)) {
                $temiz = ltrim($parca, '0');
                $parca = $temiz === '' ? '0' : $temiz;
            }
            $parcalar[] = $parca;
        }
        return implode('-', $parcalar);
    }
}

/**
 * Mobil elle arama: küpe + hisse no ile satılmış hisse(ler)i bulur.
 * Küpe eşleşmesi PHP'de normalize ederek denetlenir ("2027-001" girdisi,
 * depodaki "2027-01" küpesini bulur); SQL yalnız ilk anlamlı parçayla
 * adayları daraltır. TC/telefon/adres/tutar DÖNMEZ.
 */
$api->get('/mobil/ara', static function (): array {
    Auth::require();

    $rol = Auth::rol();
    if (!in_array($rol, ['admin', 'muhasebe', 'saha'], true)) {
        throw new AppError('Bu mobil görünümü görme yetkiniz yok.', 403);
    }

    if (!headers_sent()) {
        header('Cache-Control: no-store');
    }

    $kupe = trim((string)($_GET['kupe'] ?? ''));
    $hisseMetni = trim((string)($_GET['hisse_no'] ?? ''));
    if ($kupe === '' || !preg_match('/^\d+$/', $hisseMetni)) {
        return ['items' => []];
    }
    $hisseNo = (int)$hisseMetni;
    if ($hisseNo < 1) {
        return ['items' => []];
    }

    $hedef = mobilKupeNormalize($kupe);
    if ($hedef === '') {
        return ['items' => []];
    }

    // SQL aday daraltması: girdinin ilk anlamlı parçası.
    // LIKE özel karakterleri "!" ile kaçırılır (ESCAPE '!').
    $ilkParca = explode('-', $hedef)[0] ?? '';
    if ($ilkParca === '') {
        return ['items' => []];
    }
    $ilkKacili = strtr($ilkParca, ['!' => '!!', '%' => '!%', '_' => '!_']);

    // Saha yalnız kendi bölgesinin müşterisine ait hisseleri görür;
    // bölgesiz saha boş liste alır.
    $kosul = '';
    $params = ['%' . $ilkKacili . '%', $hisseNo];
    if ($rol === 'saha') {
        $bolge = Auth::bolge();
        if ($bolge === null) {
            return ['items' => []];
        }
        $kosul = ' AND c.region_id = ?';
        $params[] = $bolge;
    }

    $adaylar = Db::all(
        "SELECT s.id AS share_id, a.tag_no AS tag_no, s.share_no AS share_no,
                r.name AS bolge, r.id AS bolge_id, p.name AS donem, c.name AS musteri
           FROM shares s
           JOIN animals a ON a.id = s.animal_id
           JOIN customers c ON c.id = s.customer_id
           LEFT JOIN regions r ON r.id = c.region_id
           LEFT JOIN periods p ON p.id = a.period_id
          WHERE s.customer_id IS NOT NULL
            AND a.tag_no LIKE ? ESCAPE '!'
            AND s.share_no = ?
          {$kosul}
          ORDER BY p.name, a.tag_no, s.share_no",
        $params
    );

    // Kesin denetim PHP'de: normalize küpe eşitliği + hisse no eşitliği (en çok 10)
    $items = [];
    foreach ($adaylar as $aday) {
        if (count($items) >= 10) {
            break;
        }
        if ((int)$aday['share_no'] !== $hisseNo) {
            continue;
        }
        if (mobilKupeNormalize((string)$aday['tag_no']) !== $hedef) {
            continue;
        }
        $items[] = [
            'share_id' => (string)$aday['share_id'],
            'tag_no'   => (string)$aday['tag_no'],
            'share_no' => (int)$aday['share_no'],
            'bolge'    => $aday['bolge'] !== null ? (string)$aday['bolge'] : null,
            'bolge_id' => $aday['bolge_id'] !== null ? (string)$aday['bolge_id'] : null,
            'donem'    => $aday['donem'] !== null ? (string)$aday['donem'] : '',
            'musteri'  => (string)$aday['musteri'],
        ];
    }

    return ['items' => $items];
});

/** Mobil hisse detayı: etiket + ödeme özeti (TC ve maliyet alanları ASLA yok) */
$api->get('/mobil/hisse/{shareId}', static function (array $p): array {
    Auth::require();

    $rol = Auth::rol();
    if (!in_array($rol, ['admin', 'muhasebe', 'saha'], true)) {
        throw new AppError('Bu mobil görünümü görme yetkiniz yok.', 403);
    }

    $s = Repo::bulVeya404('shares', $p['shareId']);

    // kesim_sirasi sütunu yoksa (migration çalıştırılmamışsa) NULL döner; liste bozulmaz
    $kesimSirasiVar = Db::val("SHOW COLUMNS FROM animals LIKE 'kesim_sirasi'") !== null;
    $hayvanSql = 'SELECT tag_no, type, slaughterhouse, period_id, share_count, '
        . ($kesimSirasiVar ? 'kesim_sirasi' : 'NULL AS kesim_sirasi')
        . ' FROM animals WHERE id = ?';
    $a = Db::one($hayvanSql, [$s['animal_id']]);
    if ($a === null) {
        throw new AppError('Etiket verisi bulunamadı.', 404);
    }

    $c = $s['customer_id'] !== null
        ? Db::one('SELECT id, name, phone, address, region_id FROM customers WHERE id = ?', [$s['customer_id']])
        : null;

    // Boş hisse: saha 403, admin/muhasebe 409 (detay gösterilemez)
    if ($c === null) {
        if ($rol === 'saha') {
            throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
        }
        throw new AppError('Bu hisse henüz boş; mobil detay gösterilemez.', 409);
    }

    // Saha yalnız kendi bölgesinin etiketini görebilir (etiket deseniyle aynı)
    if ($rol === 'saha' && $c['region_id'] !== Auth::bolge()) {
        throw new AppError('Bu etiketi görme yetkiniz yok.', 403);
    }

    $bolge = Db::val('SELECT name FROM regions WHERE id = ?', [$c['region_id']]);
    $teslim = Db::one('SELECT recipient, delivered_at, method FROM distributions WHERE share_id = ?', [$s['id']]);

    $price = (float)($s['price'] ?? 0);
    $paid = (float)($s['paid_amount'] ?? 0);
    $kalan = round(max(0.0, $price - $paid), 2);

    // Dönem bilgisi: mobil geçmiş dönem kontrolünü buradan da okuyabilir
    $aktifDonem = Periods::aktif();
    $donemDahil = $aktifDonem !== null && (string)$a['period_id'] === (string)$aktifDonem['id'];

    if (!headers_sent()) {
        header('Cache-Control: no-store');
    }

    // Audit'e telefon/adres/tutar YOK; yalnız kimlik + bölge
    Audit::yaz('mobil_hisse_goruntule', 'shares', $s['id'], [
        'tag_no'   => $a['tag_no'],
        'share_no' => (int)$s['share_no'],
        'bolge_id' => $c['region_id'],
    ]);

    return [
        'hisse' => [
            'id'             => $s['id'],
            'tag_no'         => $a['tag_no'],
            'tur'            => $a['type'] === 'BBAS' ? 'Büyükbaş' : 'Küçükbaş',
            'kesimhane'      => $a['slaughterhouse'],
            'kesim_sirasi'   => ($a['kesim_sirasi'] ?? null) !== null && ($a['kesim_sirasi'] ?? '') !== '' ? (float)$a['kesim_sirasi'] : null,
            'share_count'    => isset($a['share_count']) ? (int)$a['share_count'] : null,
            'share_no'       => (int)$s['share_no'],
            'asama'          => $s['stage'],
            'asama_etiket'   => Slaughter::ASAMA_ETIKET[$s['stage']] ?? $s['stage'],
            'bolge'          => $bolge,
            'bolge_id'       => $c['region_id'],
            'alici'          => $c['name'],
            'telefon'        => $c['phone'],
            'adres'          => $c['address'],
            'teslim'         => $teslim,
            'price'          => $price,
            'paid_amount'    => $paid,
            'kalan'          => $kalan,
            'payment_status' => Animals::odemeDurumu($price, $paid),
            'donem_dahil'    => $donemDahil,
        ],
    ];
});

/** Mobil dağıtım listesi Excel (XLSX, QR görseliyle): aktif dönem, bölge kapsamlı */
$api->get('/mobil/dagitim-excel', static function (array $p): void {
    Auth::require();

    $rol = Auth::rol();
    if (!in_array($rol, ['admin', 'muhasebe', 'saha'], true)) {
        throw new AppError('Bu mobil görünümü görme yetkiniz yok.', 403);
    }

    $istenenBolge = isset($_GET['bolge']) && trim((string)$_GET['bolge']) !== ''
        ? trim((string)$_GET['bolge'])
        : null;

    if ($rol === 'saha') {
        $etkinBolge = Auth::bolge();
        if ($istenenBolge !== null && $istenenBolge !== $etkinBolge) {
            throw new AppError('Yalnız kendi bölgenizin dağıtım listesini indirebilirsiniz.', 403);
        }
    } else {
        $etkinBolge = $istenenBolge;
    }

    // Slaughter::dagitimListesi iç mantığını yeniden kullan (sayfalı;
    // XLSX için tüm sayfaları dolaş). Saha kapsamını method kendisi uygular.
    $satirlar = [];
    $sayfa = 1;
    $sayfaSayisi = 1;
    do {
        $q = ['sayfa' => $sayfa, 'boy' => 200];
        if ($rol !== 'saha' && $etkinBolge !== null) {
            $q['bolge'] = $etkinBolge;
        }
        $sonuc = Slaughter::dagitimListesi($q);
        $satirlar = array_merge($satirlar, $sonuc['items'] ?? []);
        $sayfaSayisi = (int)($sonuc['meta']['sayfaSayisi'] ?? 1);
        $sayfa++;
    } while ($sayfa <= $sayfaSayisi);

    // XLSX satırları: Hisse "{share_no}/{share_count}" biçiminde yazılır;
    // küpe no DagitimExcel'de metin hücresi olur (tarihe dönmez).
    // XLSX metin hücreleri formül sayılmaz; eski CSV başa "'" koruma deseni gerekmez.
    $hazirSatirlar = [];
    foreach ($satirlar as $h) {
        if (!empty($h['delivered_at'])) {
            $teslimDurumu = 'Teslim edildi / ' . Fmt::dateTime((string)$h['delivered_at']);
        } elseif (($h['stage'] ?? '') === 'TeslimEdildi') {
            $teslimDurumu = 'Teslim edildi';
        } else {
            $teslimDurumu = 'Bekliyor';
        }
        $shareNo = isset($h['share_no']) ? (int)$h['share_no'] : 0;
        $shareCount = isset($h['share_count']) ? (int)$h['share_count'] : 0;
        $hazirSatirlar[] = [
            'share_id'       => (string)($h['id'] ?? ''),
            'tag_no'         => (string)($h['tag_no'] ?? ''),
            'hisse'          => $shareCount > 0 ? $shareNo . '/' . $shareCount : (string)$shareNo,
            'asama'          => (string)($h['asama_etiketi'] ?? ($h['stage'] ?? '')),
            'bolge'          => (string)($h['bolge'] ?? ''),
            'musteri'        => (string)($h['musteri'] ?? ''),
            'telefon'        => (string)($h['telefon'] ?? ''),
            'adres'          => (string)($h['adres'] ?? ''),
            'teslim_durumu'  => $teslimDurumu,
        ];
    }

    // Etiket kökü mevcut desenle aynı (bkz. /etiket/{id}/qr.png uçları)
    $base = rtrim((string)Config::get('app.base_url', ''), '/');
    $xlsx = DagitimExcel::uret($hazirSatirlar, $base);

    // Audit'e telefon/adres YOK; yalnız bölge + satır sayısı
    Audit::yaz('dagitim_excel_indir', 'regions', $etkinBolge, [
        'bolge_id'     => $etkinBolge,
        'satir_sayisi' => count($satirlar),
    ]);

    $dosyaAdi = 'dagitim-' . str_replace('-', '', Fmt::today()) . '.xlsx';
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $dosyaAdi . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $xlsx;
    return;
});
