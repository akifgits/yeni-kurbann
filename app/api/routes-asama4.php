<?php
declare(strict_types=1);

/**
 * Aşama 4 rotaları: kesim planı + et dağıtımı.
 */

// ---------------- Kesim planı ----------------

$api->get('/kesim-planlari', static function (): array {
    Auth::require();
    return Slaughter::liste($_GET);
});

$api->get('/kesim-planlari/{id}', static function (array $p): array {
    Auth::require();
    return ['plan' => Slaughter::detay($p['id'])];
});

$api->put('/kesim-planlari/{id}', static function (array $p, array $govde): array {
    return ['plan' => Slaughter::duzelt($p['id'], $govde)];
});

$api->post('/kesim-planlari', static function (array $p, array $govde): array {
    return ['plan' => Slaughter::ekle($govde)];
});

$api->post('/kesim-planlari/{id}/tamamla', static function (array $p): array {
    return ['plan' => Slaughter::tamamla($p['id'])];
});

$api->post('/kesim-planlari/{id}/iptal', static function (array $p): array {
    return ['plan' => Slaughter::iptal($p['id'])];
});

// ---------------- Et dağıtımı ----------------

$api->get('/dagitim', static function (): array {
    Auth::require();
    return Slaughter::dagitimListesi($_GET);
});

$api->get('/dagitim/asamalar', static function (): array {
    Auth::require();
    $liste = [];
    foreach (Slaughter::ASAMALAR as $a) {
        $liste[] = ['kod' => $a, 'etiket' => Slaughter::ASAMA_ETIKET[$a]];
    }
    return ['items' => $liste];
});

$api->post('/dagitim/{id}/asama', static function (array $p, array $govde): array {
    if (empty($govde['asama'])) {
        throw new AppError('Aşama belirtilmedi.', 422);
    }
    return Slaughter::asamaIlerlet($p['id'], (string)$govde['asama']);
});

$api->post('/dagitim/{id}/teslim', static function (array $p, array $govde): array {
    return Slaughter::teslimEt($p['id'], $govde);
});

$api->post('/dagitim/{id}/odeme', static function (array $p, array $govde): array {
    return Animals::odemeEkle($p['id'], $govde);
});

$api->get('/odemeler/{id}/makbuz', static function (array $p): array {
    return ['makbuz' => Animals::odemeMakbuz($p['id'])];
});

$api->put('/odemeler/{id}', static function (array $p, array $govde): array {
    return ['makbuz' => Animals::odemeDuzelt($p['id'], $govde)];
});
