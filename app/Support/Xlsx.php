<?php

namespace App\Support;

/** Écrit un fichier Excel (.xlsx) : un zip de fichiers XML, sans compression ni extension PHP particulière. */
final class Xlsx
{
    private const NS = 'http://schemas.openxmlformats.org/';

    private const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

    /**
     * Une feuille : titre, en-têtes, puis les lignes. Un nombre reste un nombre pour les calculs dans Excel.
     *
     * @param  list<array{name: string, title: string, head: list<string>, rows: list<list<string|int|float|null>>}>  $sheets
     */
    public static function build(array $sheets): string
    {
        $names = self::names(array_column($sheets, 'name'));
        $overrides = $tabs = $rels = '';
        $files = [];
        foreach ($sheets as $i => $sheet) {
            $n = $i + 1;
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $tabs .= '<sheet name="'.self::escape($names[$i]).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="'.self::NS.'officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
            $files["xl/worksheets/sheet$n.xml"] = self::sheet($sheet);
        }
        $rels .= '<Relationship Id="rId'.(count($sheets) + 1).'" Type="'.self::NS.'officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return self::zip([
            '[Content_Types].xml' => self::XML.'<Types xmlns="'.self::NS.'package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$overrides.'</Types>',
            '_rels/.rels' => self::XML.'<Relationships xmlns="'.self::NS.'package/2006/relationships"><Relationship Id="rId1" Type="'.self::NS.'officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => self::XML.'<workbook xmlns="'.self::NS.'spreadsheetml/2006/main" xmlns:r="'.self::NS.'officeDocument/2006/relationships"><sheets>'.$tabs.'</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => self::XML.'<Relationships xmlns="'.self::NS.'package/2006/relationships">'.$rels.'</Relationships>',
            // Styles : 0 normal, 1 titre, 2 en-tête, 3 nombre à deux décimales.
            'xl/styles.xml' => self::XML.'<styleSheet xmlns="'.self::NS.'spreadsheetml/2006/main"><fonts count="3"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF14305A"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
        ] + $files);
    }

    /** @param  array{title: string, head: list<string>, rows: list<list<string|int|float|null>>}  $sheet */
    private static function sheet(array $sheet): string
    {
        $widths = array_map(fn (string $h) => mb_strlen($h), $sheet['head']);
        $body = self::row(1, [$sheet['title']], 1).self::row(2, $sheet['head'], 2);
        foreach ($sheet['rows'] as $y => $row) {
            $body .= self::row($y + 3, $row);
            foreach ($row as $x => $value) {
                $widths[$x] = max($widths[$x] ?? 0, mb_strlen((string) $value));
            }
        }
        $cols = '';
        foreach ($widths as $x => $width) {
            $cols .= '<col min="'.($x + 1).'" max="'.($x + 1).'" width="'.min(45, $width + 3).'" customWidth="1"/>';
        }

        return self::XML.'<worksheet xmlns="'.self::NS.'spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="2" topLeftCell="A3" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .($cols === '' ? '' : "<cols>$cols</cols>").'<sheetData>'.$body.'</sheetData></worksheet>';
    }

    /** @param  list<string|int|float|null>  $cells */
    private static function row(int $y, array $cells, int $style = 0): string
    {
        $xml = '';
        foreach ($cells as $x => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $at = self::column($x).$y;
            $xml .= is_string($value)
                ? '<c r="'.$at.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.self::escape($value).'</t></is></c>'
                : '<c r="'.$at.'" s="'.(is_float($value) ? 3 : 0).'"><v>'.json_encode($value).'</v></c>';
        }

        return "<row r=\"$y\">$xml</row>";
    }

    /** 0 → A, 26 → AA. */
    private static function column(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26).$name;
        }

        return $name;
    }

    /**
     * Excel refuse certains signes, plus de 31 lettres et deux feuilles du même nom.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function names(array $names): array
    {
        $used = [];
        foreach ($names as $name) {
            $base = mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\', "'"], ' ', $name)), 0, 27) ?: 'Feuille';
            $final = $base;
            for ($i = 2; in_array(mb_strtolower($final), array_map(mb_strtolower(...), $used), true); $i++) {
                $final = "$base $i";
            }
            $used[] = $final;
        }

        return $used;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param  array<string, string>  $files */
    private static function zip(array $files): string
    {
        $body = $index = '';
        foreach ($files as $name => $content) {
            // Version, noms en UTF-8, sans compression, 1er janvier 2026, empreinte, tailles.
            $common = pack('vvvvvVVVvv', 20, 0x800, 0, 0, 0x5C21, crc32($content), strlen($content), strlen($content), strlen($name), 0);
            $index .= pack('Vv', 0x02014B50, 20).$common.pack('vvvVV', 0, 0, 0, 0, strlen($body)).$name;
            $body .= pack('V', 0x04034B50).$common.$name.$content;
        }

        return $body.$index.pack('VvvvvVVv', 0x06054B50, 0, 0, count($files), count($files), strlen($index), strlen($body), 0);
    }
}
