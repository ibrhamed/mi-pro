<?php
declare(strict_types=1);

namespace MiPro;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Pure-PHP XLSX & CSV Reader/Writer (zero external dependencies).
 * Uses PHP's built-in ZipArchive and SimpleXML extensions.
 */
final class SimpleXlsx
{
    /**
     * Reads rows from an .xlsx or .csv file.
     *
     * @return array<int, array<int, string>>
     */
    public static function readFile(string $filePath, string $extension): array
    {
        $ext = strtolower(ltrim($extension, '.'));
        if ($ext === 'csv') {
            return self::readCsv($filePath);
        }
        if ($ext === 'xlsx') {
            return self::readXlsx($filePath);
        }

        throw new RuntimeException('صيغة الملف غير مدعومة للقراءة. الصيغ المدعومة: XLSX و CSV.');
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readCsv(string $filePath): array
    {
        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new RuntimeException('تعذر قراءة ملف CSV.');
        }

        // Strip UTF-8 BOM if present
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        // Detect delimiter (comma vs semicolon vs tab)
        $firstLine = strtok($raw, "\r\n") ?: '';
        $delimiter = ',';
        $counts = [
            ','  => substr_count($firstLine, ','),
            ';'  => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        $topDelim = array_key_first($counts);
        if ($topDelim !== null && $counts[$topDelim] > 0) {
            $delimiter = $topDelim;
        }

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('تعذر فتح دفق قراءة CSV.');
        }

        fwrite($handle, $raw);
        rewind($handle);

        while (($cols = fgetcsv($handle, 0, $delimiter)) !== false) {
            if ($cols === [null] || $cols === []) {
                continue;
            }
            $rows[] = array_map(static fn($v): string => trim((string)$v), $cols);
        }

        fclose($handle);
        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private static function readXlsx(string $filePath): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('امتداد ZipArchive غير مفعل في PHP.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('تعذر فتح ملف Excel (.xlsx). تأكد من سلامة الملف.');
        }

        try {
            $sharedStrings = [];
            $ssXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($ssXml !== false) {
                $ss = @simplexml_load_string($ssXml);
                if ($ss instanceof SimpleXMLElement) {
                    foreach ($ss->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string)$si->t;
                        } else {
                            $text = '';
                            foreach ($si->r as $run) {
                                $text .= (string)$run->t;
                            }
                            $sharedStrings[] = $text;
                        }
                    }
                }
            }

            // Locate first worksheet (xl/worksheets/sheet1.xml or via workbook.xml)
            $sheetPath = 'xl/worksheets/sheet1.xml';
            if ($zip->locateName($sheetPath) === false) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string)$zip->getNameIndex($i);
                    if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                        $sheetPath = $name;
                        break;
                    }
                }
            }

            $sheetXml = $zip->getFromName($sheetPath);
            if ($sheetXml === false) {
                throw new RuntimeException('لم يتم العثور على ورقة عمل داخل ملف Excel.');
            }

            $sheet = @simplexml_load_string($sheetXml);
            if (!$sheet instanceof SimpleXMLElement || !isset($sheet->sheetData)) {
                throw new RuntimeException('بنية ورقة Excel غير صالحة.');
            }

            $rows = [];
            foreach ($sheet->sheetData->row as $row) {
                $rowCells = [];
                $maxCol = -1;

                foreach ($row->c as $cell) {
                    $ref = (string)$cell['r'];
                    $colIdx = self::colRefToIndex($ref);
                    if ($colIdx < 0) {
                        $colIdx = $maxCol + 1;
                    }
                    if ($colIdx > $maxCol) {
                        $maxCol = $colIdx;
                    }

                    $type = (string)$cell['t'];
                    $value = '';

                    if ($type === 's') {
                        $idx = (int)$cell->v;
                        $value = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        if (isset($cell->is->t)) {
                            $value = (string)$cell->is->t;
                        } else {
                            foreach ($cell->is->r as $run) {
                                $value .= (string)$run->t;
                            }
                        }
                    } elseif ($type === 'b') {
                        $value = ((string)$cell->v === '1') ? '1' : '0';
                    } else {
                        $value = isset($cell->v) ? (string)$cell->v : '';
                    }

                    $rowCells[$colIdx] = trim($value);
                }

                if ($maxCol >= 0) {
                    $normalized = [];
                    $hasNonEmpty = false;
                    for ($c = 0; $c <= $maxCol; $c++) {
                        $val = $rowCells[$c] ?? '';
                        if ($val !== '') {
                            $hasNonEmpty = true;
                        }
                        $normalized[] = $val;
                    }
                    if ($hasNonEmpty) {
                        $rows[] = $normalized;
                    }
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function colRefToIndex(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
            return -1;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return $index - 1;
    }

    private static function indexToColLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $rem = ($num - 1) % 26;
            $letters = chr(ord('A') + $rem) . $letters;
            $num = intdiv($num - 1, 26);
        }
        return $letters;
    }

    /**
     * Generates a valid RTL .xlsx binary string from an array of sheets.
     *
     * @param array<int, array{name:string,rows:array<int, array<int, mixed>>,header_rows?:array<int,int>,widths?:array<int,float>}> $sheets
     */
    public static function buildWorkbook(array $sheets): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('امتداد ZipArchive غير مفعل في PHP.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'mipro_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('تعذر إنشاء ملف مؤقت لتصدير Excel.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('تعذر تهيئة أرشيف Excel.');
        }

        $sheetOverrides = '';
        $workbookSheets = '';
        $workbookRels = '';

        foreach ($sheets as $idx => $sheet) {
            $sheetNum = $idx + 1;
            $safeName = self::sanitizeSheetName($sheet['name'], $sheetNum);

            $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $sheetNum . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheets .= '<sheet name="' . self::xmlEsc($safeName) . '" sheetId="' . $sheetNum . '" r:id="rId' . $sheetNum . '"/>';
            $workbookRels .= '<Relationship Id="rId' . $sheetNum . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $sheetNum . '.xml"/>';

            $headerRows = $sheet['header_rows'] ?? [1];
            $widths = $sheet['widths'] ?? [];
            $zip->addFromString('xl/worksheets/sheet' . $sheetNum . '.xml', self::buildSheetXml($sheet['rows'], $headerRows, $widths));
        }

        $stylesRelId = count($sheets) + 1;
        $workbookRels .= '<Relationship Id="rId' . $stylesRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheetOverrides
            . '</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $workbookSheets . '</sheets>'
            . '</workbook>';

        $workbookRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $workbookRels
            . '</Relationships>';

        // Style 0 = normal, Style 1 = bold navy header, Style 2 = title banner, Style 3 = numeric 2-decimal, Style 4 = bold totals row
        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Arial"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Arial"/></font>'
            . '<font><b/><sz val="12"/><color rgb="FF0F4C81"/><name val="Arial"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F4C81"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE6F0FA"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '<xf numFmtId="4" fontId="2" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            . '</cellXfs>'
            . '</styleSheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRelsXml);
        $zip->addFromString('xl/styles.xml', $stylesXml);
        $zip->close();

        $binary = (string)file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $binary;
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     * @param array<int, int> $headerRows 1-based row numbers styled as headers
     * @param array<int, float> $widths
     */
    private static function buildSheetXml(array $rows, array $headerRows, array $widths): string
    {
        $colsXml = '';
        if ($widths !== []) {
            $colsXml = '<cols>';
            foreach ($widths as $colIdx => $width) {
                $colNum = $colIdx + 1;
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . sprintf('%.2f', $width) . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $headerSet = array_flip($headerRows);
        $rowsXml = '';

        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $isHeader = isset($headerSet[$rowNum]);
            $rowsXml .= '<row r="' . $rowNum . '">';

            foreach (array_values($row) as $cIdx => $val) {
                $cellRef = self::indexToColLetters($cIdx) . $rowNum;

                if (is_array($val) && array_key_exists('v', $val)) {
                    $styleId = (int)($val['s'] ?? 0);
                    $rawVal = $val['v'];
                } else {
                    $rawVal = $val;
                    $styleId = $isHeader ? 1 : ((is_int($rawVal) || is_float($rawVal)) ? 3 : 0);
                }

                if (is_int($rawVal) || is_float($rawVal)) {
                    $rowsXml .= '<c r="' . $cellRef . '" s="' . $styleId . '"><v>' . $rawVal . '</v></c>';
                } else {
                    $str = (string)($rawVal ?? '');
                    $rowsXml .= '<c r="' . $cellRef . '" t="inlineStr" s="' . $styleId . '"><is><t>' . self::xmlEsc($str) . '</t></is></c>';
                }
            }

            $rowsXml .= '</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . '</worksheet>';
    }

    private static function sanitizeSheetName(string $name, int $index): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', trim($name)) ?: ('Sheet' . $index);
        $clean = trim($clean);
        if ($clean === '') {
            $clean = 'Sheet' . $index;
        }
        return Helpers::strSub($clean, 0, 31);
    }

    private static function xmlEsc(string $value): string
    {
        // Strip invalid XML 1.0 control characters
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
