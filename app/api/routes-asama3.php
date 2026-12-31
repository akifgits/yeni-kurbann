<?php
declare(strict_types=1);

/**
 * Aşama 3 rotaları: dönem, bölge, müşteri, hayvan, hisse, ödeme.
 * api/index.php bunu require eder.
 */

$api->get('/donemler', static function (): array {
    Auth::require();
    return ['items' => Periods::liste()];
});

$api->get('/donem/aktif', static function (): array {
    Auth::require();
    $d = Periods::aktif();
    if ($d === null) {
        throw new AppError('Aktif dönem tanımlı değil.', 404);
    }
    return ['period' => $d];
});

$api->post('/donemler', static function (array $p, array $govde): array {
    return ['period' => Periods::ac($govde)];
});

$api->get('/donemler/{id}', static function (array $p): array {
    Auth::require();
    return ['period' => Periods::detay($p['id'])];
});

// ---------------- Bölgeler ----------------

$api->get('/bolgeler', static function (): array {
    Auth::require();
    return ['items' => Regions::liste()];
});

/**
 * Bölge-müşteri listesi Excel (QR görseli gömülü).
 * Sabit yol; /bolgeler/{id} gibi parametreli bir rota yok, çakışma olmaz.
 * Yetki bölge listesiyle aynı: giriş zorunlu, veri Auth::scope ile kısıtlı
 * (saha yalnız kendi bölgesini görür).
 *
 * ?region_id=<uuid> yalnız o bölgenin satırlarını verir; parametre yoksa
 * bütün bölgeler (eski davranış). Saha başka bir bölge istese bile
 * Auth::scope yalnız kendi bölgesini döndürür.
 */
$api->get('/regions/excel', static function (): void {
    Auth::require();

    $bolgeId = $_GET['region_id'] ?? '';
    if (!is_string($bolgeId)) {
        throw new AppError('Bölge seçimi geçersiz.', 422);
    }
    $bolgeId = trim($bolgeId);
    if ($bolgeId !== '' && !Db::uuidValid($bolgeId)) {
        throw new AppError('Bölge seçimi geçersiz.', 422);
    }

    $satirlar = Regions::musteriSatirlari($bolgeId !== '' ? $bolgeId : null);

    try {
        $xlsx = BolgelerExcel::uret($satirlar);
    } catch (AppError $e) {
        throw $e;
    } catch (Throwable $e) {
        // Ham ayrıntı istemciye gitmez; yalnız sunucu günlüğüne yazılır.
        Api::logla($e);
        throw new AppError('Excel oluşturulamadı. Lütfen tekrar deneyin.', 500);
    }

    // Denetimde kişisel veri yok: yalnız bölge ve satır sayısı.
    $bolgeler = [];
    foreach ($satirlar as $s) {
        $bolgeler[(string)$s['bolge']] = true;
    }
    Audit::yaz('bolge_excel_indir', 'regions', null, [
        'bolge_sayisi' => count($bolgeler),
        'satir_sayisi' => count($satirlar),
    ]);

    $dosyaAdi = 'bolgeler-' . str_replace('-', '', Fmt::today()) . '.xlsx';
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $dosyaAdi . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $xlsx;
});

/**
 * Bölgeler ekranındaki küçük site QR'ı (PNG).
 * İçerik sabit: sitenin kök adresi. Parametre yok → rastgele QR üretimi yok.
 * Giriş zorunlu; görsel tarayıcıda oturum jetonuyla fetch + blob ile çekilir.
 */
$api->get('/qr.png', static function (): void {
    Auth::require();

    $png = Qr::png(BolgelerExcel::SITE_ADRESI, 8, 4);

    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="site-qr.png"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $png;
    exit;
});

$api->get('/bolgeler/{id}', static function (array $p): array {
    Auth::require();
    return ['region' => Regions::detay($p['id'])];
});

$api->post('/bolgeler', static function (array $p, array $govde): array {
    return ['region' => Regions::ekle($govde)];
});

$api->put('/bolgeler/{id}', static function (array $p, array $govde): array {
    return ['region' => Regions::guncelle($p['id'], $govde)];
});

$api->delete('/bolgeler/{id}', static function (array $p): array {
    return Regions::sil($p['id']);
});

$api->post('/bolgeler/{id}/suruculer', static function (array $p, array $govde): array {
    return ['driver' => Regions::surucuEkle($p['id'], $govde)];
});

$api->delete('/bolgeler/{id}/suruculer/{surucu}', static function (array $p): array {
    return Regions::surucuSil($p['id'], $p['surucu']);
});

// ---------------- Müşteriler ----------------

$api->get('/musteriler', static function (): array {
    Auth::require();
    return Customers::liste($_GET);
});

// DİKKAT: sabit yollar /musteriler/{id}'den ÖNCE gelmeli (yoksa {id} yutar).
$api->get('/musteriler/anonim-adaylar', static function (): array {
    return ['items' => Customers::anonimAdaylar((int)($_GET['yil'] ?? 5))];
});

$api->get('/musteriler/{id}', static function (array $p): array {
    Auth::require();
    $tcIste = ($_GET['tc'] ?? '') === '1';
    return ['customer' => Customers::detay($p['id'], $tcIste)];
});

$api->post('/musteriler', static function (array $p, array $govde): array {
    Auth::require();
    if (!Auth::finansMi() && Auth::rol() !== 'saha') {
        throw new AppError('Bu işlem için yetkiniz yok.', 403);
    }
    return ['customer' => Customers::ekle($govde)];
});

$api->put('/musteriler/{id}', static function (array $p, array $govde): array {
    Auth::require();
    if (!Auth::finansMi() && Auth::rol() !== 'saha') {
        throw new AppError('Bu işlem için yetkiniz yok.', 403);
    }
    return ['customer' => Customers::guncelle($p['id'], $govde)];
});

$api->delete('/musteriler/{id}', static function (array $p): array {
    return Customers::sil($p['id']);
});

$api->post('/musteriler/{id}/arsiv', static function (array $p, array $govde): array {
    return Customers::arsivle($p['id'], ($govde['arsivle'] ?? true) !== false);
});

// Anonimleştirme onayı (admin, açık onay) — liste ucu yukarıda
$api->post('/musteriler/{id}/anonimlestir', static function (array $p, array $govde): array {
    return Customers::anonimlestir($p['id'], ($govde['onay'] ?? false) === true);
});

// Tanıtım listesi (6563 filtresi aşılamaz)
$api->get('/tanitim-listesi', static function (): array {
    return ['items' => Customers::tanitimListesi($_GET)];
});

// ---------------- Hayvanlar ----------------

$api->get('/hayvanlar', static function (): array {
    Auth::require();
    return Animals::liste($_GET);
});

$api->get('/hayvanlar/{id}', static function (array $p): array {
    Auth::require();
    return ['animal' => Animals::detay($p['id'])];
});

// Hayvan resmi (BLOB): JSON yerine doğrudan görsel çıktı. Giriş zorunludur;
// <img> Authorization başlığı taşıyamadığı için ön yüz fetch + blob kullanır.
$api->get('/hayvanlar/{id}/resim', static function (array $p): void {
    $r = Animals::resimVer($p['id']);
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: ' . $r['tur']);
        header('Content-Length: ' . (string) strlen($r['ikili']));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo $r['ikili'];
    exit;
});

$api->post('/hayvanlar', static function (array $p, array $govde): array {
    return ['animal' => Animals::ekle($govde)];
});

$api->put('/hayvanlar/{id}', static function (array $p, array $govde): array {
    return ['animal' => Animals::guncelle($p['id'], $govde)];
});

$api->post('/hayvanlar/{id}/kesim-sirasi', static function (array $p, array $govde): array {
    return ['animal' => Animals::siraDegistir($p['id'], (string)($govde['yon'] ?? ''))];
});

$api->delete('/hayvanlar/{id}', static function (array $p): array {
    return Animals::sil($p['id']);
});

$api->post('/hayvanlar/{id}/hisse-sat', static function (array $p, array $govde): array {
    Auth::require();
    if (!in_array(Auth::rol(), ['admin', 'saha'], true)) {
        throw new AppError('Hisse satışını yalnız yönetici veya saha yapabilir.', 403);
    }
    return ['animal' => Animals::hisseSat($p['id'], $govde)];
});

$api->delete('/hayvanlar/{id}/hisse/{no}', static function (array $p): array {
    return ['animal' => Animals::hisseIptal($p['id'], (int)$p['no'])];
});
