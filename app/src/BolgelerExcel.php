<?php
declare(strict_types=1);

/**
 * Bölge listesini gerçek XLSX (OOXML) olarak üretir.
 *
 * DagitimExcel ile aynı teknik: depolamalı (stored) ZIP el ile yazılır
 * (Xlsx::zipDeposu); QR görseli drawing parçasıyla hücreye gömülür.
 * Listenin sonunda sitenin QR kod görseli bulunur: telefonla okutunca
 * https://ckurban.liveblog365.com açılır.
 *
 * Bağımlılık: ZipArchive ve GD KULLANILMAZ. QR PNG'si Qr::png() ile üretilir.
 */
final class BolgelerExcel
{
    /** QR içeriği: sitenin kök adresi (mobilde okutunca site açılır) */
    public const SITE_ADRESI = 'https://ckurban.liveblog365.com';

    /** QR modül başına piksel (Qr::png ikinci parametre) */
    public const QR_MODUL = 4;

    /** Kolon başlıkları (sıra sözleşmeyle sabittir) */
    private const KOLONLAR = ['Sıra', 'Bölge', 'Sürücü Sayısı', 'Müşteri Sayısı', 'Sürücüler', 'QR'];

    /**
     * Kolon genişlikleri (birim: yaklaşık karakter genişliği).
     * Son kolon (QR): 20,43 birim ≈ 148 px (genişlik × 7 + 5); QR satırı da
     * 112 pt ≈ 149 px olduğu için 148 px'lik QR karesi bozulmadan sığar.
     */
    private const GENISLIKLER = [6, 30, 14, 14, 40, 20.43];

    private const HARFLER = ['A', 'B', 'C', 'D', 'E', 'F'];

    /** QR satırı yüksekliği (pt); 148 px görsel 111 pt'dir, küçük pay bırakılır */
    private const QR_SATIR_PT = 112;

    /** 1 px = 9525 EMU (914400 EMU/inç ÷ 96 px/inç) */
    private const EMU_PER_PX = 9525;

    /**
     * Bölgeleri XLSX bayt dizisine çevirir.
     *
     * @param array<int, array<string, mixed>> $bolgeler Regions::liste() satırları:
     *        name, suruculer (dizi), musteri_sayisi.
     */
    public static function uret(array $bolgeler): string
    {
        $bolgeler = array_values($bolgeler);
        $qrSatir = count($bolgeler) + 2;      // 1. satır başlık; QR verilerin altında
        $sonSatir = max(1, $qrSatir);

        // ---- QR görseli ----
        $qrPng = Qr::png(self::SITE_ADRESI, self::QR_MODUL);
        $qrPx = self::pngGenisligi($qrPng);
        if ($qrPx <= 0) {
            $qrPx = 148; // beklenmeyen PNG: makul varsayılan kare
        }
        $cx = $qrPx * self::EMU_PER_PX;
        $cy = $qrPx * self::EMU_PER_PX;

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

        foreach ($bolgeler as $idx => $b) {
            $no = $idx + 1;
            $r = $no + 1;
            $suruculer = isset($b['suruculer']) && is_array($b['suruculer']) ? $b['suruculer'] : [];
            $surucuAdlari = [];
            foreach ($suruculer as $s) {
                $ad = trim((string)($s['name'] ?? ''));
                if ($ad !== '') {
                    $surucuAdlari[] = $ad;
                }
            }

            $satirXml[] = '<row r="' . $r . '">'
                . '<c r="A' . $r . '"><v>' . $no . '</v></c>'
                . self::metinHucre('B' . $r, (string)($b['name'] ?? ''))
                . '<c r="C' . $r . '"><v>' . count($suruculer) . '</v></c>'
                . '<c r="D' . $r . '"><v>' . (int)($b['musteri_sayisi'] ?? 0) . '</v></c>'
                . self::metinHucre('E' . $r, implode('; ', $surucuAdlari))
                . '</row>';
        }

        // Son satır: QR kod (görsel F sütununa çizimle yerleştirilir)
        $satirXml[] = '<row r="' . $qrSatir . '" ht="' . self::QR_SATIR_PT . '" customHeight="1">'
            . self::metinHucre('A' . $qrSatir, 'Site')
            . self::metinHucre('B' . $qrSatir, self::SITE_ADRESI)
            . self::metinHucre('C' . $qrSatir, "Telefonla okutunca site açılır.")
            . '</row>';

        $colsXml = '';
        foreach (self::GENISLIKLER as $i => $w) {
            $colsXml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
                . '" width="' . rtrim(rtrim(number_format($w, 2, '.', ''), '0'), '.')
                . '" customWidth="1"/>';
        }

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:F' . $sonSatir . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . '<cols>' . $colsXml . '</cols>'
            . '<sheetData>' . implode('', $satirXml) . '</sheetData>'
            . '<drawing r:id="rId1"/>'
            . '</worksheet>';

        // ---- çizim (drawing) parçası: tek görsel, F sütununda QR satırı ----
        $drawingXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<xdr:oneCellAnchor>'
            . '<xdr:from><xdr:col>5</xdr:col><xdr:colOff>0</xdr:colOff>'
            . '<xdr:row>' . ($qrSatir - 1) . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<xdr:pic><xdr:nvPicPr>'
            . '<xdr:cNvPr id="2" name="qr-site.png"/>'
            . '<xdr:cNvPicPr/></xdr:nvPicPr>'
            . '<xdr:blipFill><a:blip r:embed="rId1"/>'
            . '<a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            . '</xdr:pic><xdr:clientData/></xdr:oneCellAnchor>'
            . '</xdr:wsDr>';

        $drawingRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            . ' Target="../media/qr-site.png"/>'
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
                . '<sheets><sheet name="Bölgeler" sheetId="1" r:id="rId1"/></sheets>'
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
            'xl/media/qr-site.png' => $qrPng,
        ];

        return Xlsx::zipDeposu($parcalar);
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

    /** Metin hücresi (inlineStr); $kalin ise başlık stili (s="1") */
    private static function metinHucre(string $ref, string $deger, bool $kalin = false): string
    {
        return '<c r="' . $ref . '" t="inlineStr"' . ($kalin ? ' s="1"' : '')
            . '><is><t xml:space="preserve">' . Xlsx::kacir($deger) . '</t></is></c>';
    }
}
