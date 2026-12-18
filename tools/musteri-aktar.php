<?php
declare(strict_types=1);

/**
 * Gökmeydan 2023 müşteri listesini (Markdown tablo) ÇATI Kurban veritabanına aktarır.
 *
 * Kullanım:
 *   php tools/musteri-aktar.php yedek/gokmeydan-2023.md
 *
 * Hedef: uygulamanın Config/Db bağlantısı. Canlıya yanlışlıkla bağlanmamak için
 * DB_HOST ve DB_NAME ortam değişkenleri ZORUNLUDUR; verilmezse betik durur
 * (config.local.php'deki canlı ayarlara düşmez).
 *
 * Sahip onaylı kurallar:
 *  - Tekilleştirme (dosya içinde): aynı isim + aynı telefon = tek kayıt;
 *    aynı isim farklı telefon = ayrı kayıt.
 *  - Telefon: yalnız rakamlar; 10 hane ise başına 0; "90" ile başlayan 12 hane
 *    ise 0 + kalan; boş/eksik olanlar ham bırakılır (boşsa NULL).
 *  - Tel1 boşsa Tel2 kullanılır (tek telefon alanı var).
 *  - Bölge: "Kesimhane" kolonu. Büyük/küçük harf farkı aynı bölge sayılır;
 *    görünen adlar: Odunpazarı, Tepebaşı, Küçükbaş. Yoksa oluşturulur.
 *  - Adres address alanına; notes: "2023 Gökmeydan listesi · kesim sırası N · teslimat X".
 *  - TC alanları boş bırakılır.
 *  - İdempotent: aynı isim + telefon + bölge zaten varsa satır atlanır.
 *
 * Kişisel veri ekrana yazdırılmaz; yalnız sayılar basılır.
 */

$kok = dirname(__DIR__) . '/app/src';
require_once $kok . '/Config.php';
require_once $kok . '/Tr.php';
require_once $kok . '/AppError.php';
require_once $kok . '/Db.php';
require_once $kok . '/Api.php';

mb_internal_encoding('UTF-8');

// ---- güvenlik: canlı ayarlara düşmeyi engelle ----
if (getenv('DB_HOST') === false || getenv('DB_NAME') === false) {
    fwrite(STDERR, "DB_HOST ve DB_NAME ortam değişkenleri gerekli; canlı ayarlara düşmemek için durduruldu.\n");
    exit(2);
}

$girdi = $argv[1] ?? '';
if ($girdi === '' || !is_file($girdi)) {
    fwrite(STDERR, "Kullanım: php tools/musteri-aktar.php <markdown-dosya>\n");
    exit(2);
}

$icerik = file_get_contents($girdi);
if ($icerik === false) {
    fwrite(STDERR, "Girdi dosyası okunamadı.\n");
    exit(2);
}

/** Telefon kuralı: yalnız rakam; 10 hane → 0 önek; 90+10 hane → 0 + kalan. */
function telefonDuzelt(?string $ham): ?string
{
    $d = preg_replace('/\D+/', '', (string)$ham) ?? '';
    if ($d === '') {
        return null;
    }
    if (strlen($d) === 12 && str_starts_with($d, '90')) {
        return '0' . substr($d, 2);
    }
    if (strlen($d) === 10) {
        return '0' . $d;
    }
    return $d; // eksik/uzun: ham rakamlar korunur
}

/** Markdown tablosunun veri satırlarını hücre dizileri olarak döndürür. */
function tabloSatirlari(string $icerik): array
{
    $satirlar = [];
    foreach (preg_split('/\r\n|\r|\n/', $icerik) ?: [] as $satir) {
        $s = trim($satir);
        if ($s === '' || !str_starts_with($s, '|')) {
            continue;
        }
        if (preg_match('/^\|[\s:\-|]+\|$/', $s) === 1) {
            continue; // ayırıcı satır (| --- | --- |)
        }
        $hucre = array_map('trim', explode('|', trim($s, '|')));
        if (isset($hucre[0]) && Tr::key($hucre[0]) === 'kesimhane') {
            continue; // başlık satırı
        }
        $satirlar[] = $hucre;
    }
    return $satirlar;
}

// Bölge görünen adları (karşılaştırma Tr::key ile: büyük/küçük harf farkı aynı sayılır)
$BOLGE_ADLARI = [
    'odunpazarı' => 'Odunpazarı',
    'tepebaşı'   => 'Tepebaşı',
    'küçükbaş'   => 'Küçükbaş',
];

try {
    Db::val('SELECT 1');
} catch (Throwable $e) {
    fwrite(STDERR, "Veritabanına bağlanılamadı.\n");
    exit(1);
}

// ---- bölge haritası: mevcut adlar (Türkçe küçük harfe indirgenmiş) → id ----
$bolgeHarita = [];
foreach (Db::all('SELECT id, name FROM regions') as $b) {
    $bolgeHarita[Tr::key((string)$b['name'])] = (string)$b['id'];
}
$yeniBolge = 0;
$kullanilanBolge = [];

// ---- sayaçlar ----
$okunan = 0;
$tekil = 0;
$eklenen = 0;
$atlanan = 0;
$dosyaIcindeYinelenen = 0;
$zatenVar = 0;
$hatali = 0;
$hatalar = [];
$gorulen = [];

foreach (tabloSatirlari($icerik) as $hucre) {
    $h = array_pad($hucre, 7, '');
    // 0 Kesimhane | 1 Kesim Sırası | 2 İsim | 3 Adres | 4 Tel1 | 5 Tel2 | 6 Teslimat
    $okunan++;

    $ad = trim(preg_replace('/\s+/u', ' ', $h[2]) ?? $h[2]);
    if ($ad === '') {
        $hatali++;
        $hatalar['boş isim'] = ($hatalar['boş isim'] ?? 0) + 1;
        continue;
    }
    if (mb_strlen($ad, 'UTF-8') < 2 || mb_strlen($ad, 'UTF-8') > 120) {
        $hatali++;
        $hatalar['isim uzunluğu geçersiz'] = ($hatalar['isim uzunluğu geçersiz'] ?? 0) + 1;
        continue;
    }

    // Bölge: ada göre bul, yoksa oluştur
    $bolgeAnahtar = Tr::key($h[0]);
    if (!isset($BOLGE_ADLARI[$bolgeAnahtar])) {
        $hatali++;
        $hatalar['bilinmeyen bölge adı'] = ($hatalar['bilinmeyen bölge adı'] ?? 0) + 1;
        continue;
    }
    $bolgeAd = $BOLGE_ADLARI[$bolgeAnahtar];
    if (!isset($bolgeHarita[$bolgeAnahtar])) {
        $bolgeId = Db::uuid();
        Db::exec('INSERT INTO regions (id, name) VALUES (?,?)', [$bolgeId, $bolgeAd]);
        $bolgeHarita[$bolgeAnahtar] = $bolgeId;
        $yeniBolge++;
    }
    $bolgeId = $bolgeHarita[$bolgeAnahtar];
    $kullanilanBolge[$bolgeAd] = true;

    // Telefon: Tel1, boşsa Tel2
    $telefon = telefonDuzelt($h[4] !== '' ? $h[4] : $h[5]);
    if ($telefon !== null && strlen($telefon) > 24) {
        $hatali++;
        $hatalar['telefon çok uzun'] = ($hatalar['telefon çok uzun'] ?? 0) + 1;
        continue;
    }

    // Dosya içi tekilleştirme: aynı isim + aynı telefon
    $anahtar = Tr::key($ad) . '|' . ($telefon ?? '');
    if (isset($gorulen[$anahtar])) {
        $dosyaIcindeYinelenen++;
        $atlanan++;
        continue;
    }
    $gorulen[$anahtar] = true;
    $tekil++;

    $adres = trim($h[3]);
    if (mb_strlen($adres, 'UTF-8') > 2000) {
        $hatali++;
        $hatalar['adres çok uzun'] = ($hatalar['adres çok uzun'] ?? 0) + 1;
        continue;
    }

    $kesimSirasi = trim($h[1]);
    $teslimat = trim($h[6]) !== '' ? trim($h[6]) : 'Gökmeydan';
    $not = '2023 Gökmeydan listesi · kesim sırası ' . ($kesimSirasi !== '' ? $kesimSirasi : '?')
        . ' · teslimat ' . $teslimat;
    if (mb_strlen($not, 'UTF-8') > 2000) {
        $hatali++;
        $hatalar['not çok uzun'] = ($hatalar['not çok uzun'] ?? 0) + 1;
        continue;
    }

    // İdempotent kontrol: aynı isim + telefon + bölge
    $sqlVar = 'SELECT id FROM customers WHERE name = ? AND region_id = ?';
    $p = [$ad, $bolgeId];
    if ($telefon === null) {
        $sqlVar .= ' AND phone IS NULL';
    } else {
        $sqlVar .= ' AND phone = ?';
        $p[] = $telefon;
    }
    if (Db::val($sqlVar . ' LIMIT 1', $p) !== null) {
        $zatenVar++;
        $atlanan++;
        continue;
    }

    try {
        Db::exec(
            'INSERT INTO customers (id, name, phone, address, region_id, notes, vekalet,
                                    tc_enc, tc_hash, tc_son2,
                                    ticari_ileti_izni, ticari_ileti_izni_at, iletisim_kanallari,
                                    kvkk_aydinlatma_at, last_interaction_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                Db::uuid(),
                $ad,
                $telefon,
                $adres !== '' ? $adres : null,
                $bolgeId,
                $not,
                0,          // vekalet
                null, null, null,   // TC alanları: dosyada TC yok
                0, null, null,      // ticari ileti izni: rıza beyanı yok
                null, null,         // KVKK aydınlatma / son etkileşim: uydurulmaz
            ]
        );
        $eklenen++;
    } catch (Throwable $e) {
        $hatali++;
        $kod = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
        $neden = 'veritabanı hatası' . ($kod > 0 ? " (kod {$kod})" : '');
        $hatalar[$neden] = ($hatalar[$neden] ?? 0) + 1;
    }
}

// ---- özet: yalnız sayılar ----
echo "\n=== Gökmeydan müşteri aktarımı ===\n";
echo "Okunan satır          : {$okunan}\n";
echo "Tekil kayıt           : {$tekil}\n";
echo "Eklenen               : {$eklenen}\n";
echo "Atlanan               : {$atlanan}\n";
echo "  dosya içi yinelenen : {$dosyaIcindeYinelenen}\n";
echo "  veritabanında var  : {$zatenVar}\n";
echo "Hatalı satır          : {$hatali}\n";
foreach ($hatalar as $neden => $sayi) {
    echo "  - {$neden}: {$sayi}\n";
}
echo 'Bölge                 : ' . count($kullanilanBolge) . " kullanıldı, {$yeniBolge} oluşturuldu\n";

exit($hatali === 0 ? 0 : 1);
