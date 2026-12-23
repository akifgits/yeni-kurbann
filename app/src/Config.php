<?php
declare(strict_types=1);

/**
 * Yapılandırma: config.php (sır yok) + config.local.php (sırlar, repoda YOK).
 * Erişim: Config::get('db.host'), Config::has('tc.key')
 */
final class Config
{
    private static ?array $data = null;

    public static function load(): void
    {
        if (self::$data !== null) {
            return;
        }
        $kok = dirname(__DIR__);            // app/
        $ana = $kok . '/config/config.php';
        $yerel = $kok . '/config/config.local.php';

        $base = is_file($ana) ? require $ana : [];
        $lokal = is_file($yerel) ? require $yerel : [];

        // Ortam değişkenleri (ProFreeHost'ta set edilemezse config.local.php kullanılır)
        $env = static function (string $k, mixed $varsayilan = null): mixed {
            $v = getenv($k);
            return ($v === false || $v === '') ? $varsayilan : $v;
        };

        $birlesik = array_replace_recursive($base, $lokal);

        // Env önceliği
        $envMap = [
            'db.host' => 'DB_HOST',
            'db.name' => 'DB_NAME',
            'db.user' => 'DB_USER',
            'db.pass' => 'DB_PASS',
            'db.port' => 'DB_PORT',
            'tc.key'  => 'TC_ENCRYPTION_KEY',
            'tc.pepper' => 'TC_HASH_PEPPER',
            'imza.anahtar' => 'IMZA_ANAHTAR',
            'app.base_url' => 'APP_BASE_URL',
        ];
        foreach ($envMap as $yol => $degisken) {
            $v = $env($degisken);
            if ($v !== null) {
                self::setPath($birlesik, $yol, $v);
            }
        }

        self::$data = $birlesik;
    }

    private static function setPath(array &$dizi, string $yol, mixed $deger): void
    {
        $p = explode('.', $yol);
        $ref = &$dizi;
        foreach ($p as $i => $k) {
            if ($i === count($p) - 1) {
                $ref[$k] = $deger;
                return;
            }
            if (!isset($ref[$k]) || !is_array($ref[$k])) {
                $ref[$k] = [];
            }
            $ref = &$ref[$k];
        }
    }

    public static function get(string $yol, mixed $varsayilan = null): mixed
    {
        self::load();
        $ref = self::$data;
        foreach (explode('.', $yol) as $k) {
            if (!is_array($ref) || !array_key_exists($k, $ref)) {
                return $varsayilan;
            }
            $ref = $ref[$k];
        }
        return $ref;
    }

    public static function has(string $yol): bool
    {
        $v = self::get($yol);
        return $v !== null && $v !== '';
    }
}
