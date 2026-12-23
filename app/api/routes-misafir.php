<?php
declare(strict_types=1);

/**
 * Misafir hisse sayfası ucu (AÇIK rota).
 *
 * GET /api/public/hisse?h=<hisse uuid>&b=<son kullanma unix>&i=<imza>
 *
 * - İmza (HMAC-SHA256) geçerli ve süresi dolmamışsa: hisse özeti + müşteri
 *   iletişim bilgileri (salt okunur) döner.
 * - İmza geçersiz ya da süresi dolmuşsa: yalnız maskeli özet döner
 *   (müşteri baş harfleri, telefonun son 2 hanesi; adres YOK).
 * - Bilinmeyen hisse: genel 404.
 *
 * YAZMA İŞLEMİ YOKTUR; yalnız okuma yapar. Hız sınırı IP başına dakikada 60.
 */
$api->get('/public/hisse', static function (): array {
    RateLimit::kontrol(
        'misafir-hisse:' . ($_SERVER['REMOTE_ADDR'] ?? '?'),
        (int)Config::get('guvenlik.misafir_deneme', 60),
        (int)Config::get('guvenlik.misafir_pencere', 60)
    );

    $h = trim((string)($_GET['h'] ?? ''));
    $bMetin = trim((string)($_GET['b'] ?? ''));
    $i = trim((string)($_GET['i'] ?? ''));

    // Eski kurulumlarda kesim_sirasi sütunu yoksa sorgu bozulmasın.
    $kesimSirasiVar = Db::val("SHOW COLUMNS FROM animals LIKE 'kesim_sirasi'") !== null;

    $hisse = Db::uuidValid($h) ? Db::one(
        'SELECT s.id, s.share_no, s.stage,
                ' . ($kesimSirasiVar ? 'a.kesim_sirasi' : 'NULL AS kesim_sirasi') . ',
                c.name AS musteri, c.phone, c.address
           FROM shares s
           JOIN animals a ON a.id = s.animal_id
           LEFT JOIN customers c ON c.id = s.customer_id
          WHERE s.id = ?',
        [$h]
    ) : null;

    if ($hisse === null) {
        // Genel mesaj: hisse kimliği ya da müşteri bilgisi sızdırmaz.
        throw new AppError('Hisse bulunamadı.', 404);
    }

    $bitis = preg_match('/^\d{1,12}$/', $bMetin) === 1 ? (int)$bMetin : 0;
    $tam = $bitis > 0 && Imza::gecerli($h, $bitis, $i);

    if (!$tam) {
        // Maskeli özet: adres ve hisse ayrıntısı asla dönmez.
        return ['hisse' => [
            'maskeli' => true,
            'musteri' => Imza::maskeliAd($hisse['musteri']),
            'telefon' => Imza::maskeliTelefon($hisse['phone']),
        ]];
    }

    $teslim = Db::one('SELECT delivered_at FROM distributions WHERE share_id = ?', [$h]);
    $teslimDurumu = ($teslim !== null || $hisse['stage'] === 'TeslimEdildi')
        ? 'Teslim edildi'
        : 'Bekliyor';

    $kesim = $hisse['kesim_sirasi'];
    $kesim = ($kesim !== null && $kesim !== '') ? (float)$kesim : null;

    return ['hisse' => [
        'maskeli'       => false,
        'hisse_no'      => (int)$hisse['share_no'],
        'kesim_sirasi'  => $kesim,
        'asama'         => (string)$hisse['stage'],
        'asama_etiket'  => Slaughter::ASAMA_ETIKET[$hisse['stage']] ?? (string)$hisse['stage'],
        'teslim_durumu' => $teslimDurumu,
        'musteri'       => $hisse['musteri'],
        'telefon'       => $hisse['phone'],
        'adres'         => $hisse['address'],
    ]];
}, true);   // AÇIK: imzalı bağlantı; hesap gerekmez
