<?php
declare(strict_types=1);

/**
 * Tek giriş noktası. Tüm istekler buradan geçer.
 * .htaccess: /api/* → index.php
 */

// ---- temel ----
$kok = dirname(__DIR__);           // app/
require_once $kok . '/src/Config.php';
require_once $kok . '/src/Tr.php';
require_once $kok . '/src/AppError.php';
require_once $kok . '/src/Db.php';
require_once $kok . '/src/Tc.php';
require_once $kok . '/src/Audit.php';
require_once $kok . '/src/Auth.php';
require_once $kok . '/src/V.php';
require_once $kok . '/src/Api.php';
require_once $kok . '/src/Repo.php';
require_once $kok . '/src/Periods.php';
require_once $kok . '/src/Regions.php';
require_once $kok . '/src/Customers.php';
require_once $kok . '/src/Animals.php';
require_once $kok . '/src/Slaughter.php';
require_once $kok . '/src/Reports.php';
require_once $kok . '/src/Qr.php';
require_once $kok . '/src/Imza.php';
require_once $kok . '/src/Xlsx.php';
require_once $kok . '/src/DagitimExcel.php';
require_once $kok . '/src/BolgelerExcel.php';
require_once $kok . '/src/Users.php';
require_once $kok . '/src/Checklist.php';
require_once $kok . '/src/Backup.php';

date_default_timezone_set((string)Config::get('app.timezone', 'Europe/Istanbul'));
mb_internal_encoding('UTF-8');
setlocale(LC_COLLATE, 'tr_TR.UTF-8', 'tr_TR', 'Turkish_Turkey.1254', 'tr-TR');

// Hata ayrıntısı istemciye gitmesin
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Güvenlik başlıkları
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(self)');

// CORS: aynı köken varsayılan; gerekirse APP_BASE_URL
$izinli = rtrim((string)Config::get('app.base_url', ''), '/');
$koken = $_SERVER['HTTP_ORIGIN'] ?? '';
// Capacitor kökenleri: yalnız bu iki sabit köken, tam eşleşme (wildcard yok)
$capacitorKokenleri = ['https://localhost', 'http://localhost'];
$baseUrlIzinli = $izinli !== '' && str_starts_with($koken, $izinli);
if ($koken !== '' && ($baseUrlIzinli || in_array($koken, $capacitorKokenleri, true))) {
    header('Access-Control-Allow-Origin: ' . $koken);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---- rotalar ----
$api = new Api('/api');

// Sağlık
// Sağlık (AÇIK — kimlik gerekmez)
$api->get('/saglik', static function (): array {
    // AÇIK uç: PHP sürümü ve veritabanı hata ayrıntısı dönülmez (bilgi sızıntısı).
    $db = 'ok';
    $dbHata = null;
    try {
        Db::val('SELECT 1');
    } catch (Throwable $e) {
        $db = 'hata';
        $dbHata = 'bağlantı kurulamadı';
    }
    return [
        'ok'      => true,
        'db'      => $db,
        'dbHata'  => $dbHata,
        'tc'      => Tc::ready() ? 'hazir' : 'anahtar-yok',
        'zaman'   => Fmt::now(),
    ];
}, true);   // AÇIK: sağlık kontrolü kimlik gerektirmez

// Kimlik
$api->post('/giris', static function (array $p, array $govde): array {
    RateLimit::kontrol(
        'giris:' . ($_SERVER['REMOTE_ADDR'] ?? '?'),
        (int)Config::get('guvenlik.giris_deneme', 10),
        (int)Config::get('guvenlik.giris_pencere', 600)
    );
    V::make($govde)
        ->zorunlu('email', 'E-posta')
        ->eposta('email', 'E-posta')
        ->zorunlu('password', 'Şifre')
        ->metin('password', 'Şifre', 1, 200)
        ->dogrula();
    return Auth::login((string)$govde['email'], (string)$govde['password']);
}, true);   // AÇIK: giriş ucu

$api->post('/cikis', static function (): array {
    Auth::require();
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $h, $m)) {
        Auth::logout($m[1]);
    }
    return ['ok' => true];
});

$api->get('/ben', static function (): array {
    $u = Auth::require();
    return ['user' => Auth::publicUser($u)];
});

$api->post('/sifre-degistir', static function (array $p, array $govde): array {
    $u = Auth::require();
    V::make($govde)
        ->zorunlu('mevcut', 'Mevcut şifre')
        ->zorunlu('yeni', 'Yeni şifre')
        ->metin('yeni', 'Yeni şifre', 8, 128)
        ->dogrula();

    if (!password_verify((string)$govde['mevcut'], $u['password_hash'])) {
        throw new AppError('Mevcut şifre hatalı.', 422);
    }
    Db::exec(
        'UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?',
        [password_hash((string)$govde['yeni'], PASSWORD_BCRYPT), $u['id']]
    );
    // Diğer oturumları kapat
    Db::exec('DELETE FROM sessions WHERE user_id = ?', [$u['id']]);
    Audit::yaz('sifre_degistir', 'users', $u['id']);
    return ['ok' => true, 'mesaj' => 'Şifreniz güncellendi. Lütfen tekrar giriş yapın.'];
});

// Aşama 3 rotaları (dönem, bölge, müşteri, hayvan, hisse)
require_once __DIR__ . '/routes-asama3.php';

// Aşama 4 rotaları (kesim planı, et dağıtımı)
require_once __DIR__ . '/routes-asama4.php';

// Aşama 5 rotaları (raporlar, muhasebe, girişli QR etiket)
require_once __DIR__ . '/routes-asama5.php';

// Aşama 6 rotaları (kullanıcı yönetimi)
require_once __DIR__ . '/routes-asama6.php';

// Panel yapılacaklar listesi ("Sırada sende")
require_once __DIR__ . '/routes-asama7.php';

// Yedek indirme (yalnız admin)
require_once __DIR__ . '/routes-yedek.php';

// Misafir hisse sayfası (AÇIK: imzalı bağlantı, yalnız okuma)
require_once __DIR__ . '/routes-misafir.php';


// Hızlı toplu KPI (Genel Bakış ekranı iskeleti)
$api->get('/ozet', static function (): array {
    Auth::require();
    $d = Db::one('SELECT id FROM periods WHERE is_active = 1 LIMIT 1');
    if ($d === null) {
        return ['period' => null, 'kpi' => []];
    }
    $pid = $d['id'];

    $buyukbas = (int)Db::val("SELECT COUNT(*) FROM animals WHERE period_id = ? AND type = 'BBAS'", [$pid]);
    $kucukbas = (int)Db::val("SELECT COUNT(*) FROM animals WHERE period_id = ? AND type = 'KBAS'", [$pid]);
    $satilan  = (int)Db::val('SELECT COUNT(*) FROM shares s JOIN animals a ON a.id = s.animal_id
                              WHERE a.period_id = ? AND s.customer_id IS NOT NULL', [$pid]);
    $bos      = (int)Db::val('SELECT COUNT(*) FROM shares s JOIN animals a ON a.id = s.animal_id
                              WHERE a.period_id = ? AND s.customer_id IS NULL', [$pid]);
    $tahsilat = (float)Db::val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE period_id = ?', [$pid]);
    $bekleyen = (float)Db::val('SELECT COALESCE(SUM(s.price - s.paid_amount),0)
                                 FROM shares s JOIN animals a ON a.id = s.animal_id
                                WHERE a.period_id = ? AND s.customer_id IS NOT NULL
                                  AND s.paid_amount < s.price', [$pid]);
    $teslim   = (int)Db::val("SELECT COUNT(*) FROM shares s JOIN animals a ON a.id = s.animal_id
                              WHERE a.period_id = ? AND s.stage = 'TeslimEdildi'", [$pid]);

    return [
        'period' => $pid,
        'kpi' => [
            'buyukbas'      => $buyukbas,
            'kucukbas'      => $kucukbas,
            'satilan_hisse' => $satilan,
            'bos_hisse'     => $bos,
            'tahsilat'      => $tahsilat,
            'bekleyen'      => $bekleyen,
            'teslim_edilen' => $teslim,
        ],
    ];
});

$api->calistir();
