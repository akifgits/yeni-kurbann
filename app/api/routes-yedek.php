<?php
declare(strict_types=1);

/**
 * Yedek indirme rotası.
 * Yalnız admin; SQL çıktısı Backup::indir içinde akışlı üretilir.
 */

$api->get('/admin/yedek', static function (): ?array {
    Backup::indir();
    return null;
});
