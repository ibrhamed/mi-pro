<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * UDS materials (owner 2026-12-09): finds the two official screenshots of each work order on this machine — the UDS
 * «عرض موازنة المواد YSMS0H9» and the warehouse statement («بيان المستودع») — and matches each file to a work order.
 * Used by scripts/harvest_material_screens.php (--dry-run lists, --apply attaches through DocumentRepository::storeUpload
 * — a copy, the source is never moved or edited — and reads it with OcrService). The matching is here so it is tested.
 *
 * Never opened: a file whose name says key / secret / credential / password / token / recovery (or a key-store type),
 * and a OneDrive file that is in the cloud only (opening it would download it).
 */
final class MaterialScreenHarvester
{
    public const EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];

    /** Names never opened (not even hashed). */
    private const SECRET_NAME = '/(?:secret|credential|password|passwd|token|recovery|private[ _-]?key|api[ _-]?key|(?<![a-z])keys?(?![a-z])|\.(?:pem|pfx|p12|kdbx|key|ppk)$|id_rsa)/iu';

    /** File attributes of a OneDrive file that is not on the disk (RECALL_ON_DATA_ACCESS, RECALL_ON_OPEN, OFFLINE). */
    public const CLOUD_ONLY_ATTRIBUTES = 0x400000 | 0x40000 | 0x1000;

    public static function isSecretName(string $path): bool
    {
        return preg_match(self::SECRET_NAME, basename(str_replace('\\', '/', $path))) === 1;
    }

    /**
     * The kind of screen a path is, from its folder / file name: 'ysms' (UDS material balance), 'warehouse' (warehouse
     * statement) or 'unknown' (the OCR decides after attaching).
     */
    public static function kindOf(string $path): string
    {
        // the file name and its two parent folders only (a drive / project path is not the screen's kind)
        $p = implode('/', array_slice(explode('/', str_replace('\\', '/', $path)), -3));
        if (preg_match('/YSMS|(?<![a-z])UDS(?![a-z])|موازنة\s*مواد|موازنة\s*المواد/iu', $p) === 1) {
            return 'ysms';
        }
        if (preg_match('/مستودع|المستودع|warehouse/iu', $p) === 1) {
            return 'warehouse';
        }
        return 'unknown';
    }

    /**
     * The distinct work-order numbers (9 digits starting with 2, e.g. 252113059) in a file name.
     *
     * @return list<string>
     */
    public static function woNumbersIn(string $name): array
    {
        preg_match_all('/(?<!\d)(2\d{8})(?!\d)/', $name, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * The 3-digit tokens of a name (a WO type such as 341 / 450 / 802 written next to the number).
     *
     * @return list<string>
     */
    public static function typeTokensIn(string $name): array
    {
        preg_match_all('/(?<!\d)(\d{3})(?!\d)/', $name, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Matches one file to a work order.
     *  - the number comes from the file name (else from the text given, e.g. a PDF's own text); two different numbers in
     *    the name = skipped (`two_numbers`);
     *  - no order with that number = `no_order`; two orders with it = the one whose WO type is written in the name, else
     *    `ambiguous_type`.
     *
     * @param callable(string): list<array{id:int|string,wo_number:string,wo_type:?string}> $ordersByNumber
     * @return array{status:string,wo_number:?string,order_id:?int,why:string}
     */
    public static function match(string $path, callable $ordersByNumber, ?string $text = null): array
    {
        $name = basename(str_replace('\\', '/', $path));
        $nums = self::woNumbersIn($name);
        $from = 'اسم الملف';
        if ($nums === [] && $text !== null) {
            $nums = self::woNumbersIn($text);
            $from = 'نص الملف';
        }
        if (count($nums) > 1) {
            return ['status' => 'two_numbers', 'wo_number' => null, 'order_id' => null, 'why' => 'أكتر من رقم أمر في ' . $from . ': ' . implode('، ', $nums)];
        }
        if ($nums === []) {
            return ['status' => 'no_number', 'wo_number' => null, 'order_id' => null, 'why' => 'مفيش رقم أمر في اسم الملف' . ($text !== null ? ' ولا نصه' : '')];
        }
        $orders = $ordersByNumber($nums[0]);
        if ($orders === []) {
            return ['status' => 'no_order', 'wo_number' => $nums[0], 'order_id' => null, 'why' => 'الأمر ' . $nums[0] . ' مش في النظام'];
        }
        if (count($orders) > 1) {
            $types = self::typeTokensIn($name);
            $pick = array_values(array_filter($orders, static fn(array $o): bool => in_array((string)($o['wo_type'] ?? ''), $types, true)));
            if (count($pick) !== 1) {
                return ['status' => 'ambiguous_type', 'wo_number' => $nums[0], 'order_id' => null,
                    'why' => 'الرقم ' . $nums[0] . ' على ' . count($orders) . ' أوامر والنوع في الاسم مش بيحدد واحد'];
            }
            $orders = $pick;
        }
        return ['status' => 'matched', 'wo_number' => $nums[0], 'order_id' => (int)$orders[0]['id'], 'why' => 'من ' . $from];
    }

    /** Order lookup on work_orders (not deleted) for match(). */
    public static function orderLookup(PDO $pdo): callable
    {
        $st = $pdo->prepare('SELECT id, wo_number, wo_type FROM work_orders WHERE wo_number = :n AND deleted_at IS NULL ORDER BY id');
        return static function (string $n) use ($st): array {
            $st->execute([':n' => $n]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        };
    }

    /**
     * Files under the given folders (recursively) with a screen extension.
     *
     * @param list<string> $dirs
     * @return list<string>
     */
    public static function listFiles(array $dirs): array
    {
        $out = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && in_array(strtolower($f->getExtension()), self::EXTENSIONS, true)) {
                    $out[] = $f->getPathname();
                }
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Screen files of the inventory's evidence index (scratchpad inv/evidence.json: wo => [[method, path, category,
     * derived, size], ...]): category «materials», found by name (not inside a zip, not a mention in another file's text),
     * not derived (a copy made by a system: backups, drafts), with a screen extension.
     *
     * @return list<string>
     */
    public static function evidenceFiles(string $evidenceJson): array
    {
        if (!is_file($evidenceJson)) {
            return [];
        }
        $out = [];
        foreach (json_decode((string)file_get_contents($evidenceJson), true) ?: [] as $entries) {
            foreach ((array)$entries as $e) {
                if (!is_array($e) || ($e[0] ?? '') !== 'name' || ($e[2] ?? '') !== 'materials' || !empty($e[3])) {
                    continue;
                }
                $p = str_replace('/', '\\', (string)$e[1]);
                if (in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                    $out[$p] = true;
                }
            }
        }
        $list = array_keys($out);
        sort($list);
        return $list;
    }

    /**
     * Windows file attributes of each path (one PowerShell call); a path missing from the answer = not readable.
     *
     * @param list<string> $paths
     * @return array<string, int>
     */
    public static function fileAttributes(array $paths): array
    {
        if ($paths === [] || PHP_OS_FAMILY !== 'Windows') {
            return [];
        }
        $list = tempnam(sys_get_temp_dir(), 'mpharv_');
        file_put_contents($list, "\u{FEFF}" . implode("\r\n", $paths));
        // Get-Item reads the attributes only (no content is read, a cloud-only file is not downloaded)
        $ps = "[Console]::OutputEncoding = [Text.Encoding]::UTF8; \$ErrorActionPreference = 'SilentlyContinue'; "
            . "Get-Content -LiteralPath '" . str_replace("'", "''", (string)$list) . "' -Encoding UTF8 | ForEach-Object { "
            . "\$i = Get-Item -LiteralPath \$_ -Force; if (\$i) { '{0}{1}{2}' -f [int]\$i.Attributes, [char]9, \$_ } }";
        $cmd = 'powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8')) . ' 2>NUL';
        $raw = (string)shell_exec($cmd);
        @unlink($list);
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $ln) {
            if (preg_match('/^(\d+)\t(.+)$/u', trim($ln, "\r\n"), $m) === 1) {
                $out[$m[2]] = (int)$m[1];
            }
        }
        return $out;
    }

    public static function isCloudOnly(?int $attributes): bool
    {
        return $attributes !== null && ($attributes & self::CLOUD_ONLY_ATTRIBUTES) !== 0;
    }
}
