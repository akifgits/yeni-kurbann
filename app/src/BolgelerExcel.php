<?php
declare(strict_types=1);

/**
 * Bölge-müşteri listesini gerçek XLSX (OOXML) olarak üretir.
 *
 * Satırlar Regions::musteriSatirlari() çıktısıdır: her müşteri en az bir
 * satırdır; hissesi olan müşteri her hisse için ayrı satır gelir, hissesi
 * olmayan müşterinin kesim/hisse kolonları boş kalır.
 *
 * DagitimExcel ile aynı teknik: depolamalı (stored) ZIP el ile yazılır
 * (Xlsx::zipDeposu); her satırın QR görseli drawing parçasında kendi
 * hücresine (K) çapalanır. QR içeriği satırdaki adresin Google Haritalar
 * aramasıdır: https://www.google.com/maps/search/?api=1&query=<adres>
 * Adresi boş olan satırda QR yoktur.
 *
 * Bağımlılık: ZipArchive ve GD KULLANILMAZ. QR PNG'si Qr::png() ile üretilir.
 */
final class BolgelerExcel
{
    /** QR içeriği: sitenin kök adresi (Bölgeler ekranındaki site QR'ı) */
    public const SITE_ADRESI = 'https://ckurban.liveblog365.com';

    /** QR modül başına piksel (Qr::png ikinci parametre); küçük tutulur */
    public const QR_MODUL = 2;

    /** Kolon başlıkları (sıra sözleşmeyle sabittir) */
    private const KOLONLAR = [
        'Kesim Sırası', 'Hisse No', 'Bölge', 'Müşteri', 'Telefon', 'Adres',
        'Aşama', 'Fiyat', 'Ödenen', 'Kalan', 'QR',
    ];

    /**
     * Kolon genişlikleri (birim: yaklaşık karakter genişliği).
     * Son kolon (K, QR): 19 birim ≈ 138 px; en büyük QR (sürüm 10) 130 px
     * olduğu için kare bozulmadan sığar.
     */
    private const GENISLIKLER = [12, 9, 18, 26, 15, 40, 22, 12, 12, 12, 19];

    private const HARFLER = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'];

    /** QR kolonunun 0 tabanlı indeksi (K) */
    private const QR_KOLON = 10;

    /** 1 px = 9525 EMU (914400 EMU/inç ÷ 96 px/inç) */
    private const EMU_PER_PX = 9525;

    /** Para hücreleri için styles.xml'deki özel sayı biçimi kimliği */
    private const PARA_BICIM = 164;

    /**
     * Satır adresini haritada açan bağlantı (QR içeriği).
     * Adres boşsa boş dize döner (QR üretilmez).
     */
    public static function haritaAdresi(string $adres): string
    {
        $adres = trim($adres);
        if ($adres === '') {
            return '';
        }
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($adres);
    }

    /**
     * Bölge-müşteri satırlarını XLSX bayt dizisine çevirir.
     *
     * @param array<int, array<string, mixed>> $satirlar Regions::musteriSatirlari()
     *        satırları: kesim_sirasi, share_no, bolge, musteri, phone, address,
     *        stage, price, paid_amount, kalan.
     */
    public static function uret(array $satirlar): string
    {
        $satirlar = array_values($satirlar);
        $veriSon = count($satirlar) + 1; // 1. satır başlık

        // ---- çalışma sayfası satırları ----
        $satirXml = [];
        $satirXml[] = '<row r="1">'
            . implode('', array_map(
                static fn(int $i): string => self::metinHucre(
                    self::HARFLER[$i] . '1',
                    self::KOLONLAR[$i],
                    true
                ),
                range(0, count(self::KOLONLAR) - 1)
            ))
            . '</row>';

        $gorseller = [];   // [['ad'=>..., 'veri'=>..., 'satir0'=>..., 'px'=>...]]
        $qrOnbellek = [];  // adres => PNG|null (aynı adres için yeniden üretilmez)
        $qrAtlanan = 0;

        foreach ($satirlar as $idx => $s) {
            $r = $idx + 2;
            $adres = trim((string)($s['address'] ?? ''));
            $hisseVar = isset($s['share_no']) && $s['share_no'] !== null;

            // ---- satır QR'ı: adres varsa harita bağlantısı ----
            $qrPng = null;
            if ($adres !== '') {
                if (!array_key_exists($adres, $qrOnbellek)) {
                    try {
                        $qrOnbellek[$adres] = Qr::png(self::haritaAdresi($adres), self::QR_MODUL);
                    } catch (Throwable) {
                        // Adres QR sınırını aşıyorsa satır yine yazılır; Excel
                        // indirmesi tek satır yüzünden bozulmaz.
                        $qrOnbellek[$adres] = null;
                    }
                }
                $qrPng = $qrOnbellek[$adres];
                if ($qrPng === null) {
                    $qrAtlanan++;
                }
            }

            $qrPx = $qrPng !== null ? self::pngGenisligi($qrPng) : 0;
            if ($qrPx <= 0) {
                $qrPng = null;
                $qrPx = 0;
            }

            // Görsel satır yüksekliğine sığsın: px → pt (72/96) + küçük pay.
            $yukseklik = $qrPx > 0 ? (int)ceil($qrPx * 72 / 96) + 1 : null;

            $xml = self::satirAc($r, $yukseklik)
                . self::sayiHucre('A' . $r, $s['kesim_sirasi'] ?? null)
                . self::sayiHucre('B' . $r, $hisseVar ? (int)$s['share_no'] : null)
                . self::metinHucre('C' . $r, (string)($s['bolge'] ?? ''))
                . self::metinHucre('D' . $r, (string)($s['musteri'] ?? ''))
                . self::metinHucre('E' . $r, (string)($s['phone'] ?? ''))
                . self::metinHucre('F' . $r, $adres);

            // Hissesi olmayan müşteride G-J (aşama ve tutarlar) boş kalır.
            if ($hisseVar) {
                $xml .= self::metinHucre('G' . $r, self::asamaEtiketi((string)($s['stage'] ?? '')))
                    . self::paraHucre('H' . $r, $s['price'] ?? null)
                    . self::paraHucre('I' . $r, $s['paid_amount'] ?? null)
                    . self::paraHucre('J' . $r, $s['kalan'] ?? null);
            }

            $satirXml[] = $xml . '</row>';

            if ($qrPng !== null) {
                $gorseller[] = [
                    'ad'     => 'qr-satir-' . $r . '.png',
                    'veri'   => $qrPng,
                    'satir0' => $r - 1, // anchor satırı 0 tabanlı
                    'px'     => $qrPx,
                ];
            }
        }

        if ($qrAtlanan > 0) {
            error_log("BolgelerExcel: {$qrAtlanan} satırın adresi QR sınırını aştığı için QR eklenemedi.");
        }

        // ---- çizim (drawing) parçası: her QR kendi satırına, K sütununa ----
        $anchorXml = '';
        $drawingRels = '';
        $media = [];
        foreach ($gorseller as $i => $g) {
            $rid = 'rId' . ($i + 1);
            $cx = $g['px'] * self::EMU_PER_PX;
            $cy = $g['px'] * self::EMU_PER_PX;

            $anchorXml .= '<xdr:oneCellAnchor>'
                . '<xdr:from><xdr:col>' . self::QR_KOLON . '</xdr:col><xdr:colOff>0</xdr:colOff>'
                . '<xdr:row>' . $g['satir0'] . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
                . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>'
                . '<xdr:pic><xdr:nvPicPr>'
                . '<xdr:cNvPr id="' . ($i + 2) . '" name="' . Xlsx::kacir($g['ad']) . '"/>'
                . '<xdr:cNvPicPr/></xdr:nvPicPr>'
                . '<xdr:blipFill><a:blip r:embed="' . $rid . '"/>'
                . '<a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
                . '</xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';

            $drawingRels .= '<Relationship Id="' . $rid . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
                . ' Target="../media/' . Xlsx::kacir($g['ad']) . '"/>';

            $media['xl/media/' . $g['ad']] = $g['veri'];
        }

        $qrVar = $gorseller !== [];

        $colsXml = '';
        foreach (self::GENISLIKLER as $i => $w) {
            $colsXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
                . '" width="' . rtrim(rtrim(number_format($w, 2, '.', ''), '0'), '.')
                . '" customWidth="1"/>';
        }

        $filtreXml = count($satirlar) > 0 ? '<autoFilter ref="A1:K' . $veriSon . '"/>' : '';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:K' . max(1, $veriSon) . '"/>'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . '<cols>' . $colsXml . '</cols>'
            . '<sheetData>' . implode('', $satirXml) . '</sheetData>'
            . $filtreXml
            . ($qrVar ? '<drawing r:id="rId1"/>' : '')
            . '</worksheet>';

        $drawingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . $anchorXml
            . '</xdr:wsDr>';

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
                . ($qrVar ? '<Default Extension="png" ContentType="image/png"/>' : '')
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . ($qrVar ? '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>' : '')
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Bölgeler" sheetId="1" r:id="rId1"/></sheets>'
                . '</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/worksheets/sheet1.xml' => $sheetXml,
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<numFmts count="1">'
                . '<numFmt numFmtId="' . self::PARA_BICIM . '" formatCode="#,##0.00&quot; ₺&quot;"/>'
                . '</numFmts>'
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
                . '<cellXfs count="3">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="' . self::PARA_BICIM . '" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '</cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>',
        ];

        if ($qrVar) {
            // Sayfanın çizim parçası bağlantısı (drawing'e giden yol buradan çözülür)
            $parcalar['xl/worksheets/_rels/sheet1.xml.rels'] =
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
                . '</Relationships>';
            $parcalar['xl/drawings/drawing1.xml'] = $drawingXml;
            $parcalar['xl/drawings/_rels/drawing1.xml.rels'] = $drawingRelsXml;
        }

        return Xlsx::zipDeposu($parcalar + $media);
    }

    /** Aşama kodunu kullanıcı diliyle yazar (Slaughter yüklüyse ortak tabloyu kullanır) */
    private static function asamaEtiketi(string $stage): string
    {
        if ($stage === '') {
            return '';
        }
        if (class_exists('Slaughter') && isset(Slaughter::ASAMA_ETIKET[$stage])) {
            return Slaughter::ASAMA_ETIKET[$stage];
        }
        return $stage;
    }

    /** PNG IHDR'dan genişlik (QR karesi olduğu için yükseklik de aynıdır) */
    private static function pngGenisligi(string $png): int
    {
        if (strlen($png) < 24 || substr($png, 12, 4) !== 'IHDR') {
            return 0;
        }
        $v = unpack('Ngenislik', substr($png, 16, 4));
        return (int)($v['genislik'] ?? 0);
    }

    private static function satirAc(int $satirNo, ?int $yukseklikPt): string
    {
        return '<row r="' . $satirNo . '"'
            . ($yukseklikPt !== null ? ' ht="' . $yukseklikPt . '" customHeight="1"' : '')
            . '>';
    }

    /** Metin hücresi (inlineStr); $kalin ise başlık stili (s="1") */
    private static function metinHucre(string $ref, string $deger, bool $kalin = false): string
    {
        return '<c r="' . $ref . '" t="inlineStr"' . ($kalin ? ' s="1"' : '')
            . '><is><t xml:space="preserve">' . Xlsx::kacir($deger) . '</t></is></c>';
    }

    /**
     * Sayı hücresi; boş/sayısal olmayan değerde hücre hiç yazılmaz.
     * DECIMAL metinleri ("12.50") gereksiz sondaki sıfırlardan arındırılır.
     */
    private static function sayiHucre(string $ref, mixed $deger): string
    {
        if ($deger === null || $deger === '' || !is_numeric($deger)) {
            return '';
        }
        $metin = (string)$deger;
        if (str_contains($metin, '.')) {
            $metin = rtrim(rtrim($metin, '0'), '.');
            if ($metin === '' || $metin === '-') {
                $metin = '0';
            }
        }
        return '<c r="' . $ref . '"><v>' . $metin . '</v></c>';
    }

    /** Para hücresi (iki ondalık, TL biçimli); boş değerde hücre hiç yazılmaz */
    private static function paraHucre(string $ref, mixed $deger): string
    {
        if ($deger === null || $deger === '') {
            return '';
        }
        return '<c r="' . $ref . '" s="2"><v>'
            . number_format((float)$deger, 2, '.', '')
            . '</v></c>';
    }
}
