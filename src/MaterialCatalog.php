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

    /**
     * AG-5: the ONE unit of a material row — every screen, printout and rule reads it here (the two materials tables of
     * an order showed M and EA for the same cable).
     *  1. the unit the SAP document itself carries: a row imported from an uploaded SAP / UDS sheet (document_id set) or a
     *     central SAP movement (sap_movements row), when the sheet had a unit (the importers write «عدد» when it had none);
     *  2. else the owner's materials catalog by code (screenshot / manual rows: YSMS0H9 and the warehouse report have no
     *     unit column — their stored «EA» was a placeholder);
     *  3. else the stored unit as it is.
     *
     * @param array<string, mixed> $row a wo_materials or sap_movements row (material_code, unit, document_id …)
     */
    public static function unitOf(array $row): string
    {
        $stored = trim((string)($row['unit'] ?? ''));
        $fromSapDocument = !empty($row['document_id']) || array_key_exists('movement_date', $row);
        if ($fromSapDocument && $stored !== '' && !in_array($stored, self::PLACEHOLDER_UNITS, true)) {
            return $stored;
        }
        $cat = self::lookup((string)($row['material_code'] ?? ''));
        if ($cat !== null && $cat['unit'] !== '') {
            return $cat['unit'];
        }
        return $stored !== '' ? $stored : '—';
    }

    /**
     * The ONE description of a material row (owner 2026-12-09: «وصف المادة او كود المجموعة بيجي من الكتالوج مش بيتكتب»):
     * the owner's materials catalog by code (references/materials_catalog.csv «المواد المجمعة»), on every screen and
     * printout. A code that is not in the catalog shows the description its own source document carries (an uploaded SAP /
     * UDS sheet); a text the system wrote itself (the old «مادة مستخرجة من …» placeholders) is never shown as a
     * description — «—» and «كود مش في الكتالوج» instead.
     *
     * @param array<string, mixed> $row a wo_materials or sap_movements row (material_code, description …)
     */
    public static function descriptionOf(array $row): string
    {
        $cat = self::lookup((string)($row['material_code'] ?? ''));
        if ($cat !== null && $cat['material_desc'] !== '') {
            return $cat['material_desc'];
        }
        $stored = trim((string)($row['description'] ?? ''));
        if ($stored === '' || self::isPlaceholderDescription($stored)) {
            return '— (' . self::NOT_FOUND_NOTE . ')';
        }
        return $stored;
    }

    /** The catalog description of a code for a writer (screens / reports that carry no description): '' when not found. */
    public static function catalogDescription(string $code): string
    {
        $cat = self::lookup($code);
        return $cat !== null ? $cat['material_desc'] : '';
    }

    /** A description the system itself wrote for a screenshot / warehouse-report row (never an official text). */
    public static function isPlaceholderDescription(string $description): bool
    {
        return str_starts_with(trim($description), 'مادة مستخرجة من');
    }

    /** The default the importers store when the source has no unit (wo_materials.unit DEFAULT / addManualMaterial). */
    private const PLACEHOLDER_UNITS = ['عدد'];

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
