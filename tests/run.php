<?php
declare(strict_types=1);

/**
 * Birim testleri — veritabanı gerektirmez.
 * Çalıştırma: php tests/run.php
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Tc.php';
require_once $kok . '/V.php';
require_once $kok . '/Imza.php';

mb_internal_encoding('UTF-8');
setlocale(LC_COLLATE, 'tr_TR.UTF-8', 'tr_TR', 'Turkish_Turkey', 'tr_TR.utf8');

$gecti = 0;
$kaldi = 0;
$hatalar = [];

function t(string $ad, callable $fn): void
{
    global $gecti, $kaldi, $hatalar;
    try {
        $fn();
        $gecti++;
        echo "  ✓ {$ad}\n";
    } catch (Throwable $e) {
        $kaldi++;
        $hatalar[] = "{$ad} → {$e->getMessage()}";
        echo "  ✗ {$ad}\n     {$e->getMessage()}\n";
    }
}

function esit(mixed $beklenen, mixed $gercek, string $not = ''): void
{
    if ($beklenen !== $gercek) {
        $b = var_export($beklenen, true);
        $g = var_export($gercek, true);
        throw new RuntimeException("beklenen {$b}, gelen {$g}" . ($not ? " ({$not})" : ''));
    }
}

// ---------------------------------------------------------
echo "\n[Tr] Türkçe harf dönüşümleri\n";

t('lower: I → ı (noktasız)', function () {
    esit('ıspanak', Tr::lower('ISPANAK'));
});
t('lower: İ → i (noktalı)', function () {
    esit('istanbul', Tr::lower('İSTANBUL'));
});
t('lower: karışık metin', function () {
    esit('çiğdem şükrü', Tr::lower('ÇİĞDEM ŞÜKRÜ'));
});
t('upper: i → İ', function () {
    esit('İKİ', Tr::upper('iki'));
});
t('upper: ı → I', function () {
    esit('KIRMIZI', Tr::upper('kırmızı'));
});
t('title: kelime başları büyür', function () {
    esit('Batı Kent', Tr::title('batı kent'));
});
t('title: i ile başlayan kelime → İ', function () {
    esit('İnce Kum', Tr::title('ince kum'));
});
t('title: fazla boşluk sadeleşir', function () {
    esit('Gök Meydan', Tr::title('  gök   meydan  '));
});
t('key: büyük/küçük eşit', function () {
    esit(Tr::key('BATIKENT'), Tr::key('batıkent'));
});
t('key: Türkçe I/ı doğru', function () {
    esit('ılık', Tr::key('ILIK'));
});
t('sort: Türkçe alfabetik (ç,ğ,ı,ö,ş,ü)', function () {
    $girdi = ['Zeytin', 'Çarşı', 'Adalar', 'Şafak', 'Ömür', 'Ihlamur', 'İnönü', 'Ümit', 'Batı'];
    $sirali = Tr::sort($girdi);
    // Türkçe alfabe: A B C Ç D E F G Ğ H I İ J K L M N O Ö P R S Ş T U Ü V Y Z
    $beklenen = ['Adalar', 'Batı', 'Çarşı', 'Ihlamur', 'İnönü', 'Ömür', 'Şafak', 'Ümit', 'Zeytin'];
    esit($beklenen, $sirali);
});

// ---------------------------------------------------------
echo "\n[Fmt] Para, tarih, telefon\n";

t('money: binlik nokta', function () {
    esit('₺210.000', Fmt::money(210000));
});
t('money: kuruşsuz yuvarlar', function () {
    esit('₺1.250', Fmt::money(1250.49));
});
t('money2: iki hane', function () {
    esit('₺1.250,50', Fmt::money2(1250.5));
});
t('money: null → sıfır', function () {
    esit('₺0', Fmt::money(null));
});
t('date: ISO → GG.AA.YYYY', function () {
    esit('19.08.2027', Fmt::date('2027-08-19'));
});
t('date: boş → tire', function () {
    esit('—', Fmt::date(null));
});
t('date: geçersiz → tire', function () {
    esit('—', Fmt::date('bozuk'));
});
t('dateTime: saat damgalı', function () {
    esit('24.08.2026 14:26', Fmt::dateTime('2026-08-24 14:26:31'));
});
t('waPhone: 0555 → 90555', function () {
    esit('905551112233', Fmt::waPhone('0555 111 22 33'));
});
t('waPhone: +90 ile', function () {
    esit('905551112233', Fmt::waPhone('+90 555 111 22 33'));
});
t('waPhone: geçersiz → null', function () {
    esit(null, Fmt::waPhone('123'));
});
t('maskTc: son iki hane görünür', function () {
    esit('••••••••42', Fmt::maskTc('42'));
});

// ---------------------------------------------------------
echo "\n[Tc] TC doğrulama ve şifreleme\n";

t('valid: bilinen geçerli TC', function () {
    esit(true, Tc::valid('10000000146'));
});
t('valid: hatalı sağlama', function () {
    esit(false, Tc::valid('10000000147'));
});
t('valid: 11 haneden az', function () {
    esit(false, Tc::valid('1234567890'));
});
t('valid: 0 ile başlayamaz', function () {
    esit(false, Tc::valid('01234567890'));
});
t('valid: harf içeremez', function () {
    esit(false, Tc::valid('1000000014a'));
});

// Şifreleme: test anahtarları bellekten
$GLOBALS['__tcTestKey'] = base64_encode(random_bytes(32));

// Config bağımlılığını test için basit enjeksiyon
final class TestConfig
{
    public static array $d = [];
}
$GLOBALS['tc_test_mode'] = true;

t('encode+decode: roundtrip', function () {
    // Tc::ready() Config::has kullanır; testte Config::load() çağrısı
    // config dosyası olmadan boş döner → anahtar yok senaryosu test edilir
    $hazir = Tc::ready();
    if (!$hazir) {
        // anahtar yok: encode hata vermeli
        $hata = null;
        try {
            Tc::encode('10000000146');
        } catch (RuntimeException $e) {
            $hata = $e->getMessage();
        }
        if ($hata === null || !str_contains($hata, 'anahtar')) {
            throw new RuntimeException('anahtar yokken encode hata vermeliydi');
        }
        return;
    }
    $k = Tc::encode('10000000146');
    esit(2, strlen($k['tc_son2']));
    esit(false, $k['tc_enc'] === '10000000146');
    esit('10000000146', Tc::decode($k['tc_enc']));
});
t('encode: geçersiz TC reddedilir', function () {
    $hata = null;
    try {
        Tc::encode('12345678901');
    } catch (Throwable $e) {
        $hata = $e->getMessage();
    }
    if ($hata === null) {
        throw new RuntimeException('geçersiz TC kabul edildi');
    }
});

// ---------------------------------------------------------
echo "\n[V] Doğrulama ve Türkçe hata mesajları\n";

t('zorunlu: boş alan hata verir', function () {
    $v = V::make(['ad' => '']);
    $v->zorunlu('ad', 'Ad');
    esit(false, $v->gecerliMi());
    esit('Ad zorunludur.', $v->hatalar()['ad']);
});
t('zorunlu: dolu alan geçer', function () {
    $v = V::make(['ad' => 'Ahmet']);
    $v->zorunlu('ad', 'Ad');
    esit(true, $v->gecerliMi());
});
t('metin: max aşımı', function () {
    $v = V::make(['ad' => str_repeat('a', 300)]);
    $v->metin('ad', 'Ad', 2, 120);
    esit(false, $v->gecerliMi());
});
t('uuid: geçersiz biçim yakalanır', function () {
    $v = V::make(['id' => 'test-123']);
    $v->uuid('id', 'Kayıt');
    esit(false, $v->gecerliMi());
    esit('Kayıt geçersiz.', $v->hatalar()['id']);
});
t('uuid: geçerli biçim kabul', function () {
    $id = Db::uuid();
    $v = V::make(['id' => $id]);
    $v->uuid('id', 'Kayıt');
    esit(true, $v->gecerliMi());
});
t('sayi: negatif reddedilir', function () {
    $v = V::make(['tutar' => -5]);
    $v->sayi('tutar', 'Tutar', 0);
    esit(false, $v->gecerliMi());
});
t('secim: listede olmayan reddedilir', function () {
    $v = V::make(['tur' => 'XYZ']);
    $v->secim('tur', 'Tür', ['BBAS', 'KBAS']);
    esit(false, $v->gecerliMi());
});
t('tarih: geçersiz tarih', function () {
    $v = V::make(['t' => '2027-13-45']);
    $v->tarih('t', 'Tarih');
    esit(false, $v->gecerliMi());
});
t('dogrula: hata varsa AppError fırlatır', function () {
    $v = V::make([]);
    $v->zorunlu('ad', 'Ad');
    $hata = null;
    try {
        $v->dogrula();
    } catch (AppError $e) {
        $hata = $e;
    }
    if (!$hata instanceof AppError) {
        throw new RuntimeException('AppError beklenirdi');
    }
    esit(422, $hata->httpKod);
});

// ---------------------------------------------------------
echo "\n[Db] UUID üretimi\n";

t('uuid: biçim doğru', function () {
    $u = Db::uuid();
    esit(true, Db::uuidValid($u));
    esit(36, strlen($u));
});
t('uuid: 1000 üretimde çakışma yok', function () {
    $set = [];
    for ($i = 0; $i < 1000; $i++) {
        $set[Db::uuid()] = true;
    }
    esit(1000, count($set));
});
t('uuid: v4 işareti', function () {
    $u = Db::uuid();
    esit('4', $u[14]);
});

// ---------------------------------------------------------
echo "\n[Imza] Misafir hisse bağlantısı\n";

t('üretilen imza doğrulanır (64 hex)', function () {
    $id = Db::uuid();
    $bitis = time() + 3600;
    $imza = Imza::uret($id, $bitis);
    esit(64, strlen($imza));
    esit(true, Imza::dogrula($id, $bitis, $imza));
});
t('başka hisse ya da son kullanma imzayı bozar', function () {
    $id = Db::uuid();
    $bitis = time() + 3600;
    $imza = Imza::uret($id, $bitis);
    esit(false, Imza::dogrula(Db::uuid(), $bitis, $imza));
    esit(false, Imza::dogrula($id, $bitis + 1, $imza));
});
t('bozuk imza biçimi reddedilir', function () {
    $id = Db::uuid();
    esit(false, Imza::dogrula($id, time(), 'kisa'));
    esit(false, Imza::dogrula($id, time(), str_repeat('z', 64)));
});
t('süre sınırı: son an geçerli, bir saniye sonra değil', function () {
    $id = Db::uuid();
    $simdi = 1_800_000_000;
    $bitis = $simdi + 60;
    $imza = Imza::uret($id, $bitis);
    esit(true, Imza::gecerli($id, $bitis, $imza, $simdi));
    esit(false, Imza::gecerli($id, $bitis, $imza, $bitis + 1));
});
t('bağlantı 30 gün geçerli, hisse sayfasını gösterir', function () {
    $id = Db::uuid();
    $simdi = 1_800_000_000;
    $url = Imza::baglanti($id, $simdi);
    $parca = parse_url($url);
    esit('/hisse.html', $parca['path'] ?? null);
    parse_str($parca['query'] ?? '', $q);
    esit($id, $q['h'] ?? null);
    esit($simdi + Imza::GECERLILIK, (int)($q['b'] ?? 0));
    esit(true, Imza::dogrula($id, (int)$q['b'], (string)($q['i'] ?? '')));
});
t('maskeli ad yalnız baş harfleri gösterir', function () {
    esit('A. Y.', Imza::maskeliAd('Ahmet Yılmaz'));
    esit('İ. Ç.', Imza::maskeliAd('ibrahim çelik'));
    esit('A.', Imza::maskeliAd('  Ayşe  '));
    esit(null, Imza::maskeliAd('   '));
});
t('maskeli telefon yalnız son 2 haneyi gösterir', function () {
    $m = (string)Imza::maskeliTelefon('0555 111 22 33');
    esit(true, str_ends_with($m, '33'));
    esit(false, str_contains($m, '111'));
    esit(false, str_contains($m, '0555'));
    esit(null, Imza::maskeliTelefon(''));
});

// ---------------------------------------------------------
echo "\n" . str_repeat('=', 50) . "\n";
echo "GEÇTİ: {$gecti}   KALDI: {$kaldi}\n";
if ($kaldi > 0) {
    echo "\nBaşarısız:\n";
    foreach ($hatalar as $h) {
        echo " - {$h}\n";
    }
}
echo str_repeat('=', 50) . "\n";
exit($kaldi === 0 ? 0 : 1);
