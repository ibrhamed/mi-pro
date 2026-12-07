<?php
declare(strict_types=1);

namespace MiPro;

/**
 * The owner's grouped materials catalog (sheet «المواد المجمعة») read once from references/materials_catalog.csv:
 * material code → group code + unit. Display only — nothing is read from or written to the database.
 * A code that is not in the file returns null (the screen shows «—», nothing is guessed from the description).
 */
final class MaterialCatalog
{
    /** @var array<string, array{group_code:string, unit:string, material_desc:string, group_desc:string}>|null */
    private static ?array $rows = null;

    public const NOT_FOUND_NOTE = 'كود مش في الكتالوج';

    public static function file(): string
    {
        return dirname(__DIR__) . '/references/materials_catalog.csv';
    }

    /** @return array{group_code:string, unit:string, material_desc:string, group_desc:string}|null */
    public static function lookup(string $code): ?array
    {
        self::$rows ??= self::load();
        $key = self::key($code);
        return $key === '' ? null : (self::$rows[$key] ?? null);
    }

    /** SAP prints the same code with or without leading zeros (08114004 = 8114004). */
    private static function key(string $code): string
    {
        return ltrim(trim($code), '0');
    }

    /** @return array<string, array{group_code:string, unit:string, material_desc:string, group_desc:string}> */
    private static function load(): array
    {
        $h = is_file(self::file()) ? fopen(self::file(), 'rb') : false;
        if ($h === false) {
            error_log('MaterialCatalog: missing ' . self::file());
            return [];
        }
        $rows = [];
        fgetcsv($h, null, ',', '"', ''); // header: material_code, group_code, material_desc, group_desc, unit
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
            if (count($r) < 5 || self::key((string)$r[0]) === '') {
                continue;
            }
            $unit = trim((string)$r[4]);
            // «متر (M)» → M, «قطعة (EA)» → EA, «طقم (KIT)» → KIT
            if (preg_match('/\(([A-Za-z0-9]+)\)\s*$/u', $unit, $m) === 1) {
                $unit = $m[1];
            }
            $rows[self::key((string)$r[0])] = ['group_code' => trim((string)$r[1]), 'unit' => $unit,
                'material_desc' => trim((string)$r[2]), 'group_desc' => trim((string)$r[3])];
        }
        fclose($h);
        return $rows;
    }
}
