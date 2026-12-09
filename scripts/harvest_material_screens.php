<?php
declare(strict_types=1);

/**
 * MI PRO — UDS materials (owner 2026-12-09): attach each work order's two official screenshots from this machine — the
 * UDS «عرض موازنة المواد YSMS0H9» and the warehouse statement («بيان المستودع») — so the materials tab fills itself
 * (MaterialScreenFill: PLANNED ← «الكمية الفعلية», ISSUED ← «المستخدم بالموقع») on the next «إعداد المقايسة».
 *
 * Where it looks (docs/prep_boq_attachments_inventory_2026-12-09.md, sources): the OneDrive folders «موازنة مواد UDS» and
 * «بيانات المستودع» under «مساحة العمل HORUS\صور وملفات لاعداد المقايسات», plus the inventory's evidence index (category
 * «materials», found by name, not derived) when it is there (--evidence=<path>, default the inventory scratchpad).
 * Match: MaterialScreenHarvester::match — the WO number in the file name (else, with --apply, a PDF's own text); two
 * numbers in one name = skipped; two orders with the number = the WO type in the name decides. Same content twice
 * (same SHA-256) = once; a file the order already has (same SHA-256) = not attached again.
 * Never opened: key / secret / credential / token / recovery files, and OneDrive files that are in the cloud only.
 * --dry-run (default): lists only, writes nothing. --apply: copies the file into the order's documents through
 * DocumentRepository::storeUpload (a copy; the source is never moved or edited), then runs OcrService::processDocument.
 * A file whose name says neither UDS / YSMS0H9 nor warehouse is listed, not attached, unless --include-unknown.
 * --file=<ysms|warehouse>:<path> (repeatable): one more file whose kind its name does not say (e.g. «لتجهيز المعاملات\
 * 252065378\252065378.jpeg» = the warehouse statement of order 74), the kind given after a visual check of the image;
 * matched to its order like every other file (number in the name).
 * Usage: php scripts/harvest_material_screens.php [--dry-run|--apply] [--include-unknown] [--evidence=<evidence.json>] [--wo=<wo_number>] [--file=<kind>:<path>]
 */

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/bootstrap.php';

use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\MaterialScreenHarvester as H;
use MiPro\OcrService;

$config = require $rootDir . '/config/config.php';
$pdo = Database::connect($config['db']);
$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$includeUnknown = in_array('--include-unknown', $args, true);
$evidence = 'C:\\Users\\ibrha\\AppData\\Local\\Temp\\claude\\s\\163539922086\\scratchpad\\inv\\evidence.json';
$onlyWo = null;
$forcedKind = []; // path => kind (--file=)
foreach ($args as $a) {
    if (str_starts_with($a, '--evidence=')) {
        $evidence = substr($a, 11);
    } elseif (str_starts_with($a, '--wo=')) {
        $onlyWo = substr($a, 5);
    } elseif (preg_match('/^--file=(ysms|warehouse):(.+)$/u', $a, $fm) === 1) {
        $forcedKind[$fm[2]] = $fm[1];
    }
}
$horus = 'C:\\Users\\ibrha\\OneDrive\\Alsahly\\مساحة العمل HORUS\\صور وملفات لاعداد المقايسات';
$dirs = [$horus . '\\موازنة مواد UDS', $horus . '\\بيانات المستودع'];

$candidates = array_values(array_unique(array_merge(H::listFiles($dirs), H::evidenceFiles($evidence), array_keys($forcedKind))));
$kindOf = static fn(string $p): string => $forcedKind[$p] ?? H::kindOf($p);
$secret = array_values(array_filter($candidates, [H::class, 'isSecretName']));
$candidates = array_values(array_diff($candidates, $secret));
$attrs = H::fileAttributes($candidates);
$lookup = H::orderLookup($pdo);
$docRepo = new DocumentRepository($pdo, $rootDir);
$ocr = new OcrService($pdo);
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn();

$rows = [];        // wo_number => [order_id, files...]
$skipped = [];     // [path, why]
$seenHash = [];    // sha256 => first path
$orderHashes = []; // order id => [sha256 => true]
foreach ($candidates as $path) {
    $attr = $attrs[$path] ?? null;
    if ($attr === null || !is_file($path)) {
        $skipped[] = [$path, 'مش موجود / مش مقروء على الجهاز'];
        continue;
    }
    if (H::isCloudOnly($attr)) {
        $skipped[] = [$path, 'OneDrive سحابي بس (مش متنزّل) — ما اتفتحش'];
        continue;
    }
    $text = null;
    $m = H::match($path, $lookup);
    if ($m['status'] === 'no_number' && $apply && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'pdf') {
        $peek = $ocr->peekPdfEntities($path);
        $m = H::match($path, $lookup, (string)($peek['wo_number'] ?? ''));
    }
    if ($onlyWo !== null && $m['wo_number'] !== $onlyWo) {
        continue;
    }
    if ($m['status'] !== 'matched') {
        $skipped[] = [$path, $m['why']];
        continue;
    }
    $size = (int)filesize($path);
    if ($size <= 0 || $size > DocumentRepository::MAX_FILE_SIZE) {
        $skipped[] = [$path, 'الحجم ' . $size . ' بايت (الحد 20 ميجا)'];
        continue;
    }
    $hash = (string)hash_file('sha256', $path);
    if (isset($seenHash[$hash])) {
        $skipped[] = [$path, 'نفس محتوى ' . $seenHash[$hash]];
        continue;
    }
    $seenHash[$hash] = $path;
    $oid = (int)$m['order_id'];
    if (!isset($orderHashes[$oid])) {
        $orderHashes[$oid] = [];
        foreach ($docRepo->listByOrder($oid) as $d) {
            if (($h = $docRepo->contentHash($d)) !== null) {
                $orderHashes[$oid][$h] = (int)$d['id'];
            }
            // the stored file not on this disk: the same name + size counts as the same file
            $orderHashes[$oid]['name:' . mb_strtolower((string)$d['original_name']) . '|' . (int)$d['file_size']] = (int)$d['id'];
        }
    }
    if ($kindOf($path) === 'unknown' && !$includeUnknown) {
        // the name says neither UDS / YSMS0H9 nor warehouse (e.g. a map in the same folder): listed, not attached
        $rows[$m['wo_number']]['order_id'] = $oid;
        $rows[$m['wo_number']]['files'][] = ['unknown', $path, 'ما اترفقش: نوعه مش واضح من الاسم (--include-unknown بعد المراجعة)'];
        continue;
    }
    $have = $orderHashes[$oid][$hash] ?? $orderHashes[$oid]['name:' . mb_strtolower(basename($path)) . '|' . $size] ?? null;
    $status = $have !== null ? 'موجود بالفعل (مستند #' . $have . ')' : ($apply ? 'apply' : 'هيترفق');
    if ($status === 'apply') {
        try {
            $doc = $docRepo->storeUpload($oid, 'other', ['tmp_name' => $path, 'name' => basename($path), 'size' => $size, 'error' => UPLOAD_ERR_OK], $adminId);
            $res = $ocr->processDocument($oid, $doc, $docRepo->getFilePath($doc));
            $docRepo->updateParseStatus((int)$doc['id'], 'ocr_done', 'OCR (' . $res['engine'] . ') — مرفق من الجهاز (harvest_material_screens)');
            $orderHashes[$oid][$hash] = (int)$doc['id'];
            $status = 'اترفق + OCR (مستند #' . $doc['id'] . ')';
        } catch (Throwable $e) {
            $status = 'فشل: ' . $e->getMessage();
        }
    }
    $rows[$m['wo_number']]['order_id'] = $oid;
    $rows[$m['wo_number']]['files'][] = [$kindOf($path) . (isset($forcedKind[$path]) ? ' (--file)' : ''), $path, $status];
}

ksort($rows);
echo ($apply ? 'APPLY' : 'DRY-RUN (nothing written)') . ' harvest_material_screens on DB=' . $config['db']['name']
    . ': candidates=' . (count($candidates) + count($secret)) . ' matched_orders=' . count($rows)
    . ' files=' . array_sum(array_map(static fn(array $r): int => count($r['files']), $rows)) . ' skipped=' . (count($skipped) + count($secret)) . "\n\n";
echo "| الأمر | id | النوع | الملف | الحالة |\n|---|---:|---|---|---|\n";
foreach ($rows as $wo => $r) {
    foreach ($r['files'] as [$kind, $path, $st]) {
        echo "| {$wo} | {$r['order_id']} | {$kind} | `{$path}` | {$st} |\n";
    }
}
echo "\nمتسابة:\n";
foreach ($secret as $p) {
    echo "- `{$p}`: اسم ملف مفاتيح / بيانات دخول — ما اتفتحش\n";
}
foreach ($skipped as [$p, $why]) {
    echo "- `{$p}`: {$why}\n";
}
