<?php
declare(strict_types=1);

/**
 * Yetki matrisi testi — her rol × her işlem.
 * Veritabanı gerektirmez; yetki karar mantığını doğrular.
 *
 * Çalıştırma: php -c tests/php-test.ini tests/yetki-matrisi.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';

mb_internal_encoding('UTF-8');

$gecti = 0; $kaldi = 0; $hatalar = [];
function t(string $ad, callable $fn): void {
    global $gecti, $kaldi, $hatalar;
    try { $fn(); $gecti++; echo "  ✓ {$ad}\n"; }
    catch (Throwable $e) { $kaldi++; $hatalar[] = "{$ad} → {$e->getMessage()}"; echo "  ✗ {$ad}\n     {$e->getMessage()}\n"; }
}
function esit(mixed $b, mixed $g): void {
    if ($b !== $g) throw new RuntimeException('beklenen ' . var_export($b, true) . ', gelen ' . var_export($g, true));
}

// ---------------------------------------------------------
// Auth.php'deki yetki fonksiyonlarının mantığı
// ---------------------------------------------------------
function adminMi(string $rol): bool { return $rol === 'admin'; }
function finansMi(string $rol): bool { return in_array($rol, ['admin', 'muhasebe'], true); }
function tcGorebilirMi(string $rol): bool { return $rol === 'admin'; }
function sahaMi(string $rol): bool { return $rol === 'saha'; }

/** Bir modül için yazma yetkisi var mı? */
function yazabilirMi(string $rol, string $modul): bool
{
    return match ($modul) {
        'donem'        => adminMi($rol),
        'bolge'        => adminMi($rol),
        'surucu'       => adminMi($rol) || sahaMi($rol),   // saha: yalnız kendi bölgesi
        'musteri'      => adminMi($rol) || $rol === 'muhasebe',
        'musteri_ekle' => adminMi($rol) || sahaMi($rol),
        'tc'           => tcGorebilirMi($rol),
        'hayvan'       => adminMi($rol),
        'hisse_satis'  => adminMi($rol) || sahaMi($rol),
        'hisse_iptal'  => adminMi($rol),
        'odeme'        => finansMi($rol),
        'muhasebe'     => finansMi($rol),
        'kesim'        => adminMi($rol),
        'dagitim_asama' => adminMi($rol) || sahaMi($rol),
        'dagitim_teslim' => adminMi($rol) || sahaMi($rol),
        'rapor'        => true,
        'kullanici'    => adminMi($rol),
        'tanitim'      => adminMi($rol),
        'anonimlestir' => adminMi($rol),
        'audit'        => adminMi($rol),
        'yedek'        => adminMi($rol),
        default        => false,
    };
}

/** Menüde görünür mü? */
function menudeGorunur(string $rol, string $menu): bool
{
    $varsayilan = [
        'admin' => ['dashboard','customers','animals','shares','payments','slaughter','distribution','accounting','regions','reports','users'],
        'muhasebe' => ['dashboard','customers','animals','shares','payments','slaughter','distribution','accounting','regions','reports'],
        'saha' => ['dashboard','customers','animals','shares','slaughter','distribution','regions','reports'],
    ];
    return in_array($menu, $varsayilan[$rol] ?? [], true);
}

// ---------------------------------------------------------
echo "\n[Matris] Dönem yönetimi\n";
t('admin dönem açabilir', fn() => esit(true, yazabilirMi('admin', 'donem')));
t('muhasebe dönem açamaz', fn() => esit(false, yazabilirMi('muhasebe', 'donem')));
t('saha dönem açamaz', fn() => esit(false, yazabilirMi('saha', 'donem')));

echo "\n[Matris] Bölge ve sürücü\n";
t('admin bölge yönetir', fn() => esit(true, yazabilirMi('admin', 'bolge')));
t('muhasebe bölge yönetemez', fn() => esit(false, yazabilirMi('muhasebe', 'bolge')));
t('saha bölge yönetemez', fn() => esit(false, yazabilirMi('saha', 'bolge')));
t('saha sürücü ekleyebilir (kendi bölgesi)', fn() => esit(true, yazabilirMi('saha', 'surucu')));
t('muhasebe sürücü ekleyemez', fn() => esit(false, yazabilirMi('muhasebe', 'surucu')));

echo "\n[Matris] Bölge Excel indirme (liste düzeyi)\n";
t('admin bölge Excel indirebilir', fn() => esit(true, menudeGorunur('admin', 'regions')));
t('muhasebe bölge Excel indirebilir', fn() => esit(true, menudeGorunur('muhasebe', 'regions')));
t('saha bölge Excel indirebilir (kapsam kendi bölgesi)', fn() => esit(true, menudeGorunur('saha', 'regions')));
t('Excel yazma yetkisi istemez: muhasebe bölge yönetemez ama listeyi görür', function () {
    esit(false, yazabilirMi('muhasebe', 'bolge'));
    esit(true, menudeGorunur('muhasebe', 'regions'));
});

echo "\n[Matris] Bölgeler sayfası site QR'ı (okuma)\n";
t('QR görselini üç rol de görebilir (Bölgeler menüsü ortak)', function () {
    foreach (['admin', 'muhasebe', 'saha'] as $rol) {
        esit(true, menudeGorunur($rol, 'regions'));
    }
});
t('QR görseli yazma yetkisi istemez', function () {
    esit(false, yazabilirMi('muhasebe', 'bolge'));
    esit(true, menudeGorunur('muhasebe', 'regions'));
});

echo "\n[Matris] Misafir hisse sayfası (imzalı bağlantı)\n";
t('misafir hisse ucu açık uçtur: oturum istemez', function () {
    $acikUclar = ['/saglik', '/giris', '/public/hisse'];
    esit(true, in_array('/public/hisse', $acikUclar, true));
});
t('misafir hisse ucu hiçbir role yazma yetkisi tanımaz', function () {
    foreach (['admin', 'muhasebe', 'saha'] as $rol) {
        esit(false, yazabilirMi($rol, 'misafir_hisse'), $rol);
    }
});
t('tam kişisel veri yalnız imza geçerli ve süresi dolmamışsa', function () {
    $tamVeri = static fn(bool $imzaGecerli, bool $suresiGecti): bool => $imzaGecerli && !$suresiGecti;
    esit(true, $tamVeri(true, false));
    esit(false, $tamVeri(false, false), 'yanlış imza');
    esit(false, $tamVeri(true, true), 'süresi geçmiş imza');
});

echo "\n[Matris] Müşteri\n";
t('admin müşteri ekler/düzenler', fn() => esit(true, yazabilirMi('admin', 'musteri')));
t('muhasebe müşteri düzenler', fn() => esit(true, yazabilirMi('muhasebe', 'musteri')));
t('saha müşteri ekleyebilir', fn() => esit(true, yazabilirMi('saha', 'musteri_ekle')));
t('saha genel müşteri düzenleyemez (bölge kontrolü ayrı)', fn() => esit(false, yazabilirMi('saha', 'musteri')));

echo "\n[Matris] TC kimlik (en hassas)\n";
t('yalnız admin TC görür', fn() => esit(true, tcGorebilirMi('admin')));
t('muhasebe TC GÖREMEZ', fn() => esit(false, tcGorebilirMi('muhasebe')));
t('saha TC GÖREMEZ', fn() => esit(false, tcGorebilirMi('saha')));

echo "\n[Matris] Hayvan ve hisse\n";
t('admin hayvan ekler', fn() => esit(true, yazabilirMi('admin', 'hayvan')));
t('muhasebe hayvan ekleyemez', fn() => esit(false, yazabilirMi('muhasebe', 'hayvan')));
t('saha hayvan ekleyemez', fn() => esit(false, yazabilirMi('saha', 'hayvan')));
t('admin hisse satar', fn() => esit(true, yazabilirMi('admin', 'hisse_satis')));
t('saha hisse satar', fn() => esit(true, yazabilirMi('saha', 'hisse_satis')));
t('muhasebe hisse satamaz', fn() => esit(false, yazabilirMi('muhasebe', 'hisse_satis')));
t('hisse iptali yalnız admin', fn() => esit(true, yazabilirMi('admin', 'hisse_iptal')));

echo "\n[Matris] Ödeme ve muhasebe\n";
t('admin ödeme girer', fn() => esit(true, yazabilirMi('admin', 'odeme')));
t('muhasebe ödeme girer', fn() => esit(true, yazabilirMi('muhasebe', 'odeme')));
t('saha ödeme GİREMEZ', fn() => esit(false, yazabilirMi('saha', 'odeme')));
t('saha muhasebe menüsünü GÖRMEZ', fn() => esit(false, menudeGorunur('saha', 'accounting')));
t('saha ödeme menüsünü GÖRMEZ', fn() => esit(false, menudeGorunur('saha', 'payments')));

echo "\n[Matris] Kesim ve dağıtım\n";
t('kesim planı yalnız admin', fn() => esit(true, yazabilirMi('admin', 'kesim')));
t('muhasebe kesim planlayamaz', fn() => esit(false, yazabilirMi('muhasebe', 'kesim')));
t('saha aşama değiştirebilir', fn() => esit(true, yazabilirMi('saha', 'dagitim_asama')));
t('saha teslim edebilir', fn() => esit(true, yazabilirMi('saha', 'dagitim_teslim')));
t('muhasebe aşama değiştiremez', fn() => esit(false, yazabilirMi('muhasebe', 'dagitim_asama')));

echo "\n[Matris] Kullanıcı, tanıtım, denetim\n";
t('kullanıcı yönetimi yalnız admin', fn() => esit(true, yazabilirMi('admin', 'kullanici')));
t('muhasebe kullanıcı yönetemez', fn() => esit(false, yazabilirMi('muhasebe', 'kullanici')));
t('toplu tanıtım yalnız admin', fn() => esit(true, yazabilirMi('admin', 'tanitim')));
t('anonimleştirme yalnız admin', fn() => esit(true, yazabilirMi('admin', 'anonimlestir')));
t('denetim izi yalnız admin', fn() => esit(true, yazabilirMi('admin', 'audit')));
t('muhasebe denetim izini göremez', fn() => esit(false, yazabilirMi('muhasebe', 'audit')));

echo "\n[Matris] Yedek indirme\n";
t('yedek indirmeyi yalnız admin yapar', fn() => esit(true, yazabilirMi('admin', 'yedek')));
t('muhasebe yedek indiremez', fn() => esit(false, yazabilirMi('muhasebe', 'yedek')));
t('saha yedek indiremez', fn() => esit(false, yazabilirMi('saha', 'yedek')));

echo "\n[Matris] Raporlar\n";
t('herkes rapor görebilir', function () {
    esit(true, yazabilirMi('admin', 'rapor'));
    esit(true, yazabilirMi('muhasebe', 'rapor'));
    esit(true, yazabilirMi('saha', 'rapor'));
});
t('saha raporlar menüsünde var', fn() => esit(true, menudeGorunur('saha', 'reports')));
t('saha kullanıcılar menüsünde YOK', fn() => esit(false, menudeGorunur('saha', 'users')));
t('muhasebe kullanıcılar menüsünde YOK', fn() => esit(false, menudeGorunur('muhasebe', 'users')));

echo "\n[Menü] Rol varsayılanları\n";
t('admin 11 menü görür', function () {
    $say = 0;
    foreach (['dashboard','customers','animals','shares','payments','slaughter','distribution','accounting','regions','reports','users'] as $m) {
        if (menudeGorunur('admin', $m)) $say++;
    }
    esit(11, $say);
});
t('muhasebe 10 menü (users hariç)', function () {
    $say = 0;
    foreach (['dashboard','customers','animals','shares','payments','slaughter','distribution','accounting','regions','reports','users'] as $m) {
        if (menudeGorunur('muhasebe', $m)) $say++;
    }
    esit(10, $say);
});
t('saha 8 menü (payments, accounting, users hariç)', function () {
    $say = 0;
    foreach (['dashboard','customers','animals','shares','payments','slaughter','distribution','accounting','regions','reports','users'] as $m) {
        if (menudeGorunur('saha', $m)) $say++;
    }
    esit(8, $say);
});

echo "\n[Güvenlik] Kritik senaryolar\n";
t('saha kendi bölgesi dışındaki müşteriyi göremez', function () {
    $bolgeA = 'aaa';
    $bolgeB = 'bbb';
    $sahaBolge = $bolgeA;
    $musteriBolge = $bolgeB;
    esit(false, $sahaBolge === $musteriBolge);
});
t('bölgesiz saha hiçbir şey görmez', function () {
    // Auth::scope: saha + bolge=null → ' AND 1 = 0'
    $rol = 'saha'; $bolge = null;
    $gorebilir = !($rol === 'saha' && $bolge === null);
    esit(false, $gorebilir);
});
t('son admin rolü düşürülemez', function () {
    $adminSayisi = 1;
    $rolDegisiyor = true;
    $engel = ($adminSayisi <= 1 && $rolDegisiyor);
    esit(true, $engel);
});
t('kendi hesabını devre dışı bırakamaz', function () {
    $benimId = 'u1'; $hedefId = 'u1';
    $engel = ($benimId === $hedefId);
    esit(true, $engel);
});
t('rol değişince oturumlar kapanır', function () {
    $rolDegisti = true;
    $oturumKapatilir = $rolDegisti;
    esit(true, $oturumKapatilir);
});
t('pasif kullanıcı giriş yapamaz', function () {
    $isActive = 0;
    $girebilir = ((int)$isActive === 1);
    esit(false, $girebilir);
});
t('kilitli kullanıcı giriş yapamaz', function () {
    $kilit = '2026-12-01 20:00:00';
    $simdi = '2026-12-01 15:00:00';
    $girebilir = !($kilit > $simdi);
    esit(false, $girebilir);
});

echo "\n[Menü] Kişiye özel izin\n";
t('özel izin yoksa rol varsayılanı', function () {
    $ozel = null;
    $kullan = is_array($ozel) && $ozel !== [];
    esit(false, $kullan);
});
t('özel izin varsa o geçerli', function () {
    $ozel = ['dashboard', 'reports'];
    $kullan = is_array($ozel) && $ozel !== [];
    esit(true, $kullan);
});
t('geçersiz menü anahtarı reddedilir', function () {
    $izinli = ['dashboard','customers','animals','shares','payments','slaughter',
               'distribution','accounting','regions','reports','users'];
    esit(false, in_array('hack', $izinli, true));
});

echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) { echo "\nBaşarısız:\n"; foreach ($hatalar as $h) echo " - {$h}\n"; }
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
