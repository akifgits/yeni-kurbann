<?php
declare(strict_types=1);

/**
 * Dağıtım listesini gerçek XLSX (OOXML) olarak üretir.
 *
 * Neden CSV değil: küpe no gibi "2027-01" değerleri CSV'de Excel tarafından
 * tarihe çevriliyordu (jan-27 görünümü). XLSX'te küpe no metin (inlineStr)
 * yazılır; ayrıca satır sonunda QR görseli gömülebilir.
 *
 * Bağımlılık: ZipArchive KULLANILMAZ. Depolamalı (stored) ZIP el ile yazılır
 * (yerel başlık + merkezi dizin + CRC32, pack ile); böylece paylaşılan
 * barındırma (hosting) ortamında zip uzantısı olmasa da çalışır.
 * QR görselleri Qr::png($url, 2) ile üretilir (mevcut etiket deseni).
 */
final class DagitimExcel
{
    /** Kolon başlıkları (sıra sözleşmeyle sabittir) */
    private const KOLONLAR = [
        'Sıra', 'Küpe No', 'Hisse', 'Aşama', 'Bölge',
        'Müşteri', 'Telefon', 'Adres', 'Teslim Durumu', 'QR',
    ];

    /**
     * Excel kolon genişlikleri (birim: yaklaşık karakter genişliği).
     * Son kolon (QR): 18,29 birim ≈ 133 px (genişlik × 7 + 5); satır yüksekliği
     * 100 pt ≈ 133 px olduğu için QR karesi bozulmadan (1:1) sığar.
     */
    private const GENISLIKLER = [6, 14, 9, 22, 16, 24, 15, 28, 22, 18.29];

    private const HARFLER = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];

    /** Veri satırı yüksekliği (pt); QR görseli bu yüksekliğe sığar */
    private const SATIR_PT = 100;

    /** 1 px = 9525 EMU (914400 EMU/inç ÷ 96 px/inç) */
    private const EMU_PER_PX = 9525;

    /**
     * Satırları XLSX bayt dizisine çevirir.
     *
     * @param array<int, array<string, mixed>> $satirlar Her satırda beklenenler:
     *        share_id (veya id), tag_no, hisse (veya share_no/share_count),
     *        asama (veya asama_etiketi/stage), bolge, musteri, telefon, adres,
     *        teslim_durumu. Uç, dagitimListesi alanlarını bu ada çevirip verir.
     * @param string $kok Etiket kökü (Config app.base_url); QR içeriği
     *        "{kok}/?etiket={shareId}" olur (mevcut etiket bağlantısıyla aynı).
     */
    public static function uret(array $satirlar, string $kok = ''): string
    {
        $kok = rtrim($kok, '/');

        $qrGenPx = (int)round(((float)self::GENISLIKLER[9]) * 7 + 5);
        $qrYukPx = (int)round(self::SATIR_PT * 96 / 72);
        $cx = $qrGenPx * self::EMU_PER_PX;
        $cy = $qrYukPx * self::EMU_PER_PX;

        // ---- çalışma sayfası satırları + QR görselleri ----
        $satirXml = [];
        $satirXml[] = self::satirAc(1, null)
            . implode('', array_map(
                static fn(int $i): string => self::metinHucre(
                    self::HARFLER[$i] . '1',
                    self::KOLONLAR[$i],
                    true
                ),
                range(0, count(self::KOLONLAR) - 1)
            ))
            . '</row>';

        $gorseller = []; // [['ad'=>..., 'veri'=>..., 'satir0'=>...]]

        foreach (array_values($satirlar) as $idx => $r) {
            $sira = $idx + 1;
            $sheetSatir = $sira + 1; // 1. satır başlık; veriler 2'den başlar

            $shareId = trim((string)($r['share_id'] ?? $r['id'] ?? ''));

            // QR görseli: satır yüksekliği görsele göre ayarlanır
            $png = null;
            if ($shareId !== '') {
                try {
                    $png = Qr::png($kok . '/?etiket=' . $shareId, 2);
                } catch (Throwable) {
                    // Tek bozuk QR bütün Excel indirmesini bozmasın;
                    // görsel boş kalır, satır yine yazılır.
                    error_log('DagitimExcel: QR görseli üretilemedi.');
                    $png = null;
                }
            }

            $satirXml[] = self::satirAc($sheetSatir, $png !== null ? self::SATIR_PT : null)
                // Sıra: sayı hücresi
                . '<c r="A' . $sheetSatir . '"><v>' . $sira . '</v></c>'
                // Küpe No ve sonrası: metin (inlineStr). Küpe "2027-01" tarihe dönmez.
                // inlineStr hücre formül sayılmaz; "=..." ile başlayan değerler de güvenlidir.
                . self::metinHucre('B' . $sheetSatir, (string)($r['tag_no'] ?? ''))
                . self::metinHucre('C' . $sheetSatir, self::hisseMetni($r))
                . self::metinHucre('D' . $sheetSatir, (string)($r['asama'] ?? $r['asama_etiketi'] ?? $r['stage'] ?? ''))
                . self::metinHucre('E' . $sheetSatir, (string)($r['bolge'] ?? ''))
                . self::metinHucre('F' . $sheetSatir, (string)($r['musteri'] ?? ''))
                . self::metinHucre('G' . $sheetSatir, (string)($r['telefon'] ?? ''))
                . self::metinHucre('H' . $sheetSatir, (string)($r['adres'] ?? ''))
                . self::metinHucre('I' . $sheetSatir, (string)($r['teslim_durumu'] ?? ''))
                . self::bosHucre('J' . $sheetSatir)
                . '</row>';

            if ($png !== null) {
                $gorseller[] = [
                    'ad'     => 'qr-' . $sira . '.png',
                    'veri'   => $png,
                    'satir0' => $sheetSatir - 1, // anchor satırı 0 tabanlı
                ];
            }
        }

        $colsXml = '';
        foreach (self::GENISLIKLER as $i => $w) {
            $colsXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
                . '" width="' . rtrim(rtrim(number_format($w, 2, '.', ''), '0'), '.')
                . '" customWidth="1"/>';
        }

        $sonSatir = max(1, count($satirlar) + 1);
        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:J' . $sonSatir . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . '<cols>' . $colsXml . '</cols>'
            . '<sheetData>' . implode('', $satirXml) . '</sheetData>'
            . '<drawing r:id="rId1"/>'
            . '</worksheet>';

        // ---- çizim (drawing) parçası: her görsele oneCellAnchor ----
        $anchorXml = '';
        $media = [];
        foreach ($gorseller as $i => $g) {
            $rid = 'rId' . ($i + 1);
            $anchorXml .= '<xdr:oneCellAnchor>'
                . '<xdr:from><xdr:col>9</xdr:col><xdr:colOff>0</xdr:colOff>'
                . '<xdr:row>' . $g['satir0'] . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
                . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>'
                . '<xdr:pic><xdr:nvPicPr>'
                . '<xdr:cNvPr id="' . ($i + 2) . '" name="' . self::kacir($g['ad']) . '"/>'
                . '<xdr:cNvPicPr/></xdr:nvPicPr>'
                . '<xdr:blipFill><a:blip r:embed="' . $rid . '"/>'
                . '<a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
                . '</xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
            $media['xl/media/' . $g['ad']] = $g['veri'];
        }

        $drawingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . $anchorXml
            . '</xdr:wsDr>';

        $drawingRels = '';
        foreach ($gorseller as $i => $g) {
            $drawingRels .= '<Relationship Id="rId' . ($i + 1) . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                . ' Target="../media/' . self::kacir($g['ad']) . '"/>';
        }
        $drawingRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $drawingRels
            . '</Relationships>';

        // ---- paket parçaları ----
        $parcalar = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Default Extension="png" ContentType="image/png"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Dağıtım" sheetId="1" r:id="rId1"/></sheets>'
                . '</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/worksheets/sheet1.xml' => $sheetXml,
            // Sayfanın çizim parçası bağlantısı (drawing'e giden yol buradan çözülür)
            'xl/worksheets/_rels/sheet1.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2">'
                . '<font><sz val="11"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
                . '</fonts>'
                . '<fills count="2">'
                . '<fill><patternFill patternType="none"/></fill>'
                . '<fill><patternFill patternType="gray125"/></fill>'
                . '</fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '</cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>',
            'xl/drawings/drawing1.xml' => $drawingXml,
            'xl/drawings/_rels/drawing1.xml.rels' => $drawingRelsXml,
        ];

        return self::zipDeposu($parcalar + $media);
    }

    /** Hisse metni: "{share_no}/{share_count}" (hazır hisse verilmişse o) */
    private static function hisseMetni(array $r): string
    {
        if (isset($r['hisse']) && (string)$r['hisse'] !== '') {
            return (string)$r['hisse'];
        }
        $no = $r['share_no'] ?? null;
        if ($no === null || $no === '') {
            return '';
        }
        $adet = $r['share_count'] ?? null;
        if ($adet !== null && $adet !== '' && (int)$adet > 0) {
            return (int)$no . '/' . (int)$adet;
        }
        return (string)$no;
    }

    private static function satirAc(int $satirNo, ?int $yukseklikPt): string
    {
        if ($yukseklikPt === null) {
            return '<row r="' . $satirNo . '">';
        }
        return '<row r="' . $satirNo . '" ht="' . $yukseklikPt . '" customHeight="1">';
    }

    /** Metin hücresi (inlineStr); $kalin ise başlık stili (s="1") */
    private static function metinHucre(string $ref, string $deger, bool $kalin = false): string
    {
        return '<c r="' . $ref . '" t="inlineStr"' . ($kalin ? ' s="1"' : '')
            . '><is><t xml:space="preserve">' . self::kacir($deger) . '</t></is></c>';
    }

    private static function bosHucre(string $ref): string
    {
        return '<c r="' . $ref . '"/>';
    }

    /** XML metin kaçışı; bozuk UTF-8 ve XML'de yasak denetim uzaklaştırılır */
    private static function kacir(string $v): string
    {
        $k = htmlspecialchars($v, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $k) ?? $k;
    }

    /**
     * Depolamalı (stored, sıkıştırılmamış) ZIP'i el ile yazar.
     * Yerel başlık + merkezi dizin + CRC32; ZipArchive'a bağımlı değildir.
     *
     * @param array<string, string> $parcalar yol => içerik baytları
     */
    private static function zipDeposu(array $parcalar): string
    {
        $ts = time();
        $dosTarih = (((int)date('Y', $ts) - 1980) << 9) | ((int)date('n') << 5) | (int)date('j');
        $dosZaman = ((int)date('G') << 11) | ((int)date('i') << 5) | (int)(date('s') / 2);

        $govde = '';
        $merkez = '';
        $kume = 0;

        foreach ($parcalar as $ad => $veri) {
            $ad = (string)$ad;
            $veri = (string)$veri;
            $crc = (int)hexdec(hash('crc32b', $veri));
            $boy = strlen($veri);

            $yerel = pack(
                'VvvvvvVVVvv',
                0x04034b50, 20, 0, 0, $dosZaman, $dosTarih,
                $crc, $boy, $boy, strlen($ad), 0
            ) . $ad . $veri;

            $merkez .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, 20, 20, 0, 0, $dosZaman, $dosTarih,
                $crc, $boy, $boy, strlen($ad), 0, 0, 0, 0, 0, $kume
            ) . $ad;

            $govde .= $yerel;
            $kume += strlen($yerel);
        }

        $merkezOfset = $kume;
        $govde .= $merkez;
        $govde .= pack(
            'VvvvvVVv',
            0x06054b50, 0, 0, count($parcalar), count($parcalar),
            strlen($merkez), $merkezOfset, 0
        );

        return $govde;
    }
}
