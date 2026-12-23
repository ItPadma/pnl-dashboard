<?php

namespace App\Exports;

use App\Models\PajakMasukanDetail;
use App\Services\PajakMasukan\PembelianFilter;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * Excel export of the Pajak Masukan page, one sheet per tab.
 *
 * Written straight to XML instead of through Laravel Excel, which keeps every
 * cell in memory: one month is about 11.000 rows of 33 columns.
 */
class PajakMasukanExport
{
    private const ANGKA = ['qty_pcs', 'hargasatuan_sblm_ppn', 'hargatotal_sblm_ppn', 'disc', 'dpp', 'dpp_lain', 'ppn'];

    private const TANGGAL = ['tgl_faktur_pajak', 'tgl_po', 'tgl_terima'];

    // Positions in cellXfs of styles.xml
    private const GAYA_JUDUL = 1;

    private const GAYA_ANGKA = 2;

    private const GAYA_TANGGAL = 3;

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PAKET = 'http://schemas.openxmlformats.org/package/2006';

    /**
     * @param  array<int, string>  $kategori  Keys of PajakMasukanDetail::KATEGORI
     */
    public function __construct(private readonly PembelianFilter $filter, private readonly array $kategori) {}

    /**
     * Write the workbook to a temporary file.
     *
     * @return string Path; the caller has to delete the file
     */
    public function simpan(): string
    {
        $path = $this->fileSementara();
        $sheets = [];

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('File Excel tidak bisa dibuat.');
            }

            foreach ($this->kategori as $i => $kategori) {
                $sheets[] = $this->tulisSheet($kategori);
                $zip->addFile($sheets[$i], 'xl/worksheets/sheet'.($i + 1).'.xml');
            }
            foreach ($this->kerangka() as $nama => $isi) {
                $zip->addFromString($nama, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$isi);
            }

            // The sheets are only read when the archive is closed
            if (! $zip->close()) {
                throw new RuntimeException('File Excel tidak bisa ditulis.');
            }
        } finally {
            array_map(unlink(...), $sheets);
        }

        return $path;
    }

    private function tulisSheet(string $kategori): string
    {
        $path = $this->fileSementara();
        $xml = new XMLWriter;
        $xml->openUri($path);
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', self::NS);
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->writeRaw('<sheetFormatPr defaultRowHeight="15" defaultColWidth="18"/>');
        $xml->startElement('sheetData');

        $xml->startElement('row');
        foreach (PajakMasukanDetail::KOLOM as $judul) {
            $this->tulisTeks($xml, $judul, self::GAYA_JUDUL);
        }
        $xml->endElement();

        $kolom = array_keys(PajakMasukanDetail::KOLOM);
        $query = $this->filter->query($kategori)->orderBy('tgl_acuan')->orderBy('id');
        foreach ($query->cursor() as $n => $baris) {
            $xml->startElement('row');
            foreach ($kolom as $nama) {
                // Casting dates to Carbon takes most of the time on a large export
                $tanggal = in_array($nama, self::TANGGAL, true);
                $this->tulisSel($xml, $nama, $tanggal ? $baris->getRawOriginal($nama) : $baris->{$nama});
            }
            $xml->endElement();
            if ($n % 500 === 0) {
                $xml->flush();
            }
        }

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();

        return $path;
    }

    private function tulisSel(XMLWriter $xml, string $kolom, mixed $nilai): void
    {
        if ($nilai === null || $nilai === '') {
            $xml->writeRaw('<c/>');
        } elseif (in_array($kolom, self::ANGKA, true)) {
            $xml->writeRaw('<c s="'.self::GAYA_ANGKA.'"><v>'.json_encode((float) $nilai).'</v></c>');
        } elseif (in_array($kolom, self::TANGGAL, true)) {
            // Excel counts days from 30-12-1899, which is 25569 days before the Unix epoch
            $hari = intdiv(strtotime(substr($nilai, 0, 10).' UTC'), 86400) + 25569;
            $xml->writeRaw('<c s="'.self::GAYA_TANGGAL.'"><v>'.$hari.'</v></c>');
        } else {
            // Faktur numbers and NPWP must stay text: Excel rounds numbers to 15 digits
            $this->tulisTeks($xml, (string) $nilai);
        }
    }

    private function tulisTeks(XMLWriter $xml, string $teks, int $gaya = 0): void
    {
        $xml->startElement('c');
        $xml->writeAttribute('t', 'inlineStr');
        $xml->writeAttribute('s', (string) $gaya);
        $xml->startElement('is');
        // Control characters are not allowed in XML
        $xml->writeElement('t', (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $teks));
        $xml->endElement();
        $xml->endElement();
    }

    /**
     * Every part of the workbook except the sheets.
     *
     * @return array<string, string> Path in the archive => XML
     */
    private function kerangka(): array
    {
        $sheets = $relasi = $tipe = '';
        foreach ($this->kategori as $i => $kategori) {
            $n = $i + 1;
            $judul = htmlspecialchars(PajakMasukanDetail::KATEGORI[$kategori], ENT_XML1 | ENT_QUOTES);
            $sheets .= "<sheet name=\"{$judul}\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $relasi .= "<Relationship Id=\"rId{$n}\" Type=\"".self::NS_REL."/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
            $tipe .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }

        return [
            '[Content_Types].xml' => '<Types xmlns="'.self::NS_PAKET.'/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                ."{$tipe}</Types>",
            '_rels/.rels' => '<Relationships xmlns="'.self::NS_PAKET.'/relationships">'
                .'<Relationship Id="rId1" Type="'.self::NS_REL.'/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="'.self::NS.'" xmlns:r="'.self::NS_REL.'"><sheets>'.$sheets.'</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="'.self::NS_PAKET.'/relationships">'.$relasi
                .'<Relationship Id="rIdStyles" Type="'.self::NS_REL.'/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<styleSheet xmlns="'.self::NS.'">'
                .'<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></numFmts>'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
                .'</styleSheet>',
        ];
    }

    private function fileSementara(): string
    {
        return tempnam(sys_get_temp_dir(), 'pm_') ?: throw new RuntimeException('File sementara tidak bisa dibuat.');
    }
}
