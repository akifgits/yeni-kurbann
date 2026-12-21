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

$api->get('/rapor/odeme-hareketleri', static function (): array {
    Auth::require();
    return Reports::odemeHareketleri($_GET);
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
    $url = $base . '/etiket/' . $p['shareId'];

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
    $url = $base . '/etiket/' . $p['shareId'];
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
        . '.qr{text-align:center;margin:12px 0}.qr svg{width:48mm;height:48mm}@media print{body{margin:0}.kart{border-width:1px}}</style>'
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
        . '<p style="font-size:12px;color:#666;margin:8px 0 0">'
        . 'Bu etiket dağıtım ekibi içindir. TC kimlik ve ödeme bilgisi içermez.</p>'
        . '</div></body></html>';
    exit;
});
