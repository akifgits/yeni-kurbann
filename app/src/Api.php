<?php
declare(strict_types=1);

/**
 * Küçük yönlendirici. Rotalar: "GET /api/musteriler" gibi.
 * Tüm yanıtlar JSON. Hatalar Türkçe ve teknik ayrıntı sızdırmaz.
 */
final class Api
{
    private array $rotalar = [];
    private string $onek = '';

    public function __construct(string $onek = '')
    {
        $this->onek = rtrim($onek, '/');
    }

    public function get(string $yol, callable $fn, bool $acik = false): void
    {
        $this->ekle('GET', $yol, $fn, $acik);
    }

    public function post(string $yol, callable $fn, bool $acik = false): void
    {
        $this->ekle('POST', $yol, $fn, $acik);
    }

    public function put(string $yol, callable $fn, bool $acik = false): void
    {
        $this->ekle('PUT', $yol, $fn, $acik);
    }

    public function delete(string $yol, callable $fn, bool $acik = false): void
    {
        $this->ekle('DELETE', $yol, $fn, $acik);
    }

    private function ekle(string $yontem, string $yol, callable $fn, bool $acik = false): void
    {
        $tam = $this->onek . '/' . ltrim($yol, '/');
        $tam = rtrim($tam, '/') ?: '/';
        // {id} → isimli parametre
        $desen = preg_replace('#\{([a-zA-Z_]+)\}#', '(?P<$1>[^/]+)', $tam);
        $this->rotalar[] = [
            'yontem' => $yontem,
            'desen'  => '#^' . $desen . '$#u',
            'fn'     => $fn,
            'acik'   => $acik,
        ];
    }

    public function calistir(): void
    {
        $yontem = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $yol = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $yol = rtrim($yol, '/') ?: '/';

        foreach ($this->rotalar as $r) {
            if ($r['yontem'] !== $yontem) {
                continue;
            }
            if (preg_match($r['desen'], $yol, $m)) {
                $parametreler = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                try {
                    // ---- MERKEZÎ KİMLİK KONTROLÜ ----
                    // Varsayılan: GİRİŞ ZORUNLU. Yalnız $acik=true olan rotalar açıktır.
                    // Savunma derinliği: rota gövdesinde Auth çağrısı unutulsa bile
                    // burada yakalanır.
                    if (!$r['acik']) {
                        Auth::require();
                    }

                    $sonuc = ($r['fn'])($parametreler, self::govde());
                    if ($sonuc !== null) {
                        self::json($sonuc);
                    }
                } catch (AppError $e) {
                    self::hata($e);
                } catch (Throwable $e) {
                    self::beklenmeyen($e);
                }
                return;
            }
        }

        self::json(['error' => 'İstenen adres bulunamadı.'], 404);
    }

    // ---------------- yardımcılar ----------------

    public static function govde(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') {
            return $_POST;
        }
        $j = json_decode($raw, true);
        return is_array($j) ? $j : $_POST;
    }

    public static function json(mixed $veri, int $kod = 200): void
    {
        if (!headers_sent()) {
            http_response_code($kod);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
        }
        echo json_encode($veri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function hata(AppError $e): void
    {
        $govde = ['error' => $e->getMessage()];
        if ($e->ayrinti !== []) {
            $govde['fields'] = $e->ayrinti;
        }
        self::json($govde, $e->httpKod);
    }

    private static function beklenmeyen(Throwable $e): void
    {
        // Teknik ayrıntı kullanıcıya GİTMEZ; loga yazılır.
        self::logla($e);
        $debug = (bool)Config::get('app.debug', false);
        self::json([
            'error' => 'Beklenmeyen bir hata oluştu. Lütfen tekrar deneyin.',
            // debug açıksa yalnız yerelde ipucu
            'hint'  => $debug ? $e->getMessage() : null,
        ], 500);
    }

    public static function logla(Throwable $e): void
    {
        $dizin = dirname(__DIR__) . '/../logs';
        if (!is_dir($dizin)) {
            @mkdir($dizin, 0775, true);
        }
        $satir = sprintf(
            "[%s] %s: %s @ %s:%d\n",
            Fmt::now(),
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
        @file_put_contents($dizin . '/hata.log', $satir, FILE_APPEND | LOCK_EX);
    }
}

/** Basit hız sınırı (dosya tabanlı; ücretsiz hostingte APCu yok) */
final class RateLimit
{
    public static function kontrol(string $anahtar, int $adet, int $saniye): void
    {
        $dizin = sys_get_temp_dir() . '/ck_rl';
        if (!is_dir($dizin)) {
            @mkdir($dizin, 0775, true);
        }
        $dosya = $dizin . '/' . sha1($anahtar) . '.json';
        $simdi = time();
        $kayit = ['baslangic' => $simdi, 'adet' => 0];

        if (is_file($dosya)) {
            $ic = json_decode((string)@file_get_contents($dosya), true);
            if (is_array($ic) && ($simdi - (int)$ic['baslangic']) < $saniye) {
                $kayit = $ic;
            }
        }

        $kayit['adet'] = (int)$kayit['adet'] + 1;
        @file_put_contents($dosya, json_encode($kayit), LOCK_EX);

        if ($kayit['adet'] > $adet) {
            throw new AppError('Çok fazla istek. Lütfen biraz bekleyin.', 429);
        }
    }
}
