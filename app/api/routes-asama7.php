<?php
declare(strict_types=1);

/**
 * Panel yapılacaklar listesi rotaları ("Sırada sende").
 * Yazma ve okuma yalnız admin.
 */

$api->get('/yapilacaklar', static function (): array {
    return Checklist::liste();
});

$api->post('/yapilacaklar', static function (array $p, array $govde): array {
    return ['item' => Checklist::ekle($govde)];
});

$api->put('/yapilacaklar/{id}', static function (array $p, array $govde): array {
    return ['item' => Checklist::guncelle($p['id'], $govde)];
});

$api->post('/yapilacaklar/{id}/tamamla', static function (array $p): array {
    return ['item' => Checklist::tamamla($p['id'])];
});

$api->delete('/yapilacaklar/{id}', static function (array $p): array {
    return Checklist::sil($p['id']);
});
