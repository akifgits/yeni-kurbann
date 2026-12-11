<?php
declare(strict_types=1);

/**
 * Aşama 6 rotaları: kullanıcı yönetimi (yalnız admin).
 */

$api->get('/kullanicilar', static function (): array {
    return Users::liste($_GET);
});

$api->get('/kullanicilar/{id}', static function (array $p): array {
    return ['user' => Users::detay($p['id'])];
});

$api->post('/kullanicilar', static function (array $p, array $govde): array {
    return ['user' => Users::ekle($govde)];
});

$api->put('/kullanicilar/{id}', static function (array $p, array $govde): array {
    return ['user' => Users::guncelle($p['id'], $govde)];
});

$api->post('/kullanicilar/{id}/sifre-sifirla', static function (array $p, array $govde): array {
    return Users::sifreSifirla($p['id'], $govde);
});

$api->post('/kullanicilar/{id}/devre-disi', static function (array $p): array {
    return Users::devreDisi($p['id']);
});

$api->post('/kullanicilar/{id}/aktiflestir', static function (array $p): array {
    return Users::aktiflestir($p['id']);
});

$api->post('/kullanicilar/{id}/kilit-ac', static function (array $p): array {
    return Users::kilitAc($p['id']);
});

$api->post('/kullanicilar/{id}/oturumlari-kapat', static function (array $p): array {
    return Users::oturumlariKapat($p['id']);
});

$api->get('/menu-tanimlari', static function (): array {
    Auth::require();
    $u = Auth::user();
    $liste = [];
    foreach (Users::MENULER as $kod => $ad) {
        $liste[] = ['kod' => $kod, 'ad' => $ad];
    }
    return [
        'items' => $liste,
        'etkin' => Users::etkinMenu($u),
        'rol_varsayilan' => Users::ROL_MENU[$u['role']] ?? [],
    ];
});
