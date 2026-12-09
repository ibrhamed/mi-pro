<?php
declare(strict_types=1);

/**
 * HORUS port P1 (docs/horus_asbuilt_port_spec_2026-12-09.md §4): the copied HORUS reader (tools/drawing_reader/horus_extract.py
 * over tools/drawing_reader/xc) runs on order 172's (262089911) as-built drawing, finds segments, and its JSON has the keys
 * DrawingReader / DrawingCompare read. CLI only: no database, no server, nothing written but one temp file (removed).
 *
 * Usage: php tests/team/horus_reader.php
 * The drawing is found by its sha-256 in storage/uploads/wo_172 of this checkout, else of the main checkout a worktree
 * under _workspace/ belongs to, else MIPRO_HORUS_TEST_PDF.
 */

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use MiPro\DrawingCompare;
use MiPro\DrawingReader;

const DRAWING_172_SHA = '6a48b1eafe630e249cfbc7f5790ccda0cb353fe446fb73cdfe80f0da8d9e1708';

$failures = 0;
$check = static function (bool $ok, string $msg) use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $msg . "\n";
    if (!$ok) {
        $failures++;
    }
};

$root = dirname(__DIR__, 2);
$pdf = null;
$candidates = array_filter([(string)getenv('MIPRO_HORUS_TEST_PDF')]);
foreach ([$root, dirname($root, 2)] as $base) {
    foreach (glob($base . '/storage/uploads/wo_172/*.pdf') ?: [] as $file) {
        $candidates[] = $file;
    }
}
foreach ($candidates as $file) {
    if (is_file($file) && hash_file('sha256', $file) === DRAWING_172_SHA) {
        $pdf = $file;
        break;
    }
}
$check($pdf !== null, 'order 172 as-built drawing found (sha ' . substr(DRAWING_172_SHA, 0, 12) . ')');
$python = DrawingReader::pythonPath();
$check($python !== null, 'a Python with pymupdf is configured (DrawingReader::pythonPath)');
if ($pdf === null || $python === null) {
    exit(1);
}

$out = tempnam(sys_get_temp_dir(), 'mipro_horus_');
$started = microtime(true);
$process = proc_open([$python, '-I', '-B', $root . '/tools/drawing_reader/horus_extract.py', $pdf, '--out', $out],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
fclose($pipes[0]);
$stderr = stream_get_contents($pipes[2]);
stream_get_contents($pipes[1]);
fclose($pipes[1]);
fclose($pipes[2]);
$exit = proc_close($process);
$seconds = round(microtime(true) - $started, 1);
$data = json_decode((string)file_get_contents($out), true);
@unlink($out);
$check($exit === 0 && is_array($data), 'horus_extract.py exits 0 with JSON (' . $seconds . ' s)' . ($exit !== 0 ? ' — ' . substr((string)$stderr, -300) : ''));
if (!is_array($data)) {
    exit(1);
}

// the shape DrawingReader::latestHorus and DrawingCompare::readersSideBySide read
$check(($data['schema'] ?? '') === DrawingReader::HORUS_SCHEMA && ($data['status'] ?? '') === 'done', 'schema horus-xc-extract/1, status done');
$missing = array_diff(['schema', 'status', 'reader', 'source_sha', 'extraction', 'accessory_insert', 'equipment_inventory', 'cable_ends'], array_keys($data));
$check($missing === [], 'top-level keys present' . ($missing === [] ? '' : ' (missing: ' . implode(', ', $missing) . ')'));
$ex = is_array($data['extraction'] ?? null) ? $data['extraction'] : [];
$missing = array_diff(['observations', 'metadata_readings', 'accessory_summaries', 'pages', 'detected_work_orders', 'methods', 'limitations'], array_keys($ex));
$check($missing === [], 'extraction keys are the HORUS asbuilt.extract shape' . ($missing === [] ? '' : ' (missing: ' . implode(', ', $missing) . ')'));
$check(($data['source_sha'] ?? '') === DRAWING_172_SHA, 'source_sha is the drawing read');

$obs = (array)($ex['observations'] ?? []);
$segments = array_values(array_filter($obs, static fn($r): bool => ($r['kind'] ?? '') === 'segment'));
$check(count($segments) > 0, 'segments > 0 (' . count($segments) . ')');
$keys = ['page', 'bbox', 'raw_text', 'kind', 'length', 'surface', 'method', 'proposal', 'state', 'source_id'];
$bad = array_filter($segments, static fn(array $r): bool => array_diff($keys, array_keys($r)) !== [] || count((array)$r['bbox']) !== 4 || $r['state'] !== 'pending');
$check($bad === [], 'every segment has ' . implode('/', $keys) . ', a 4-number bbox and state pending (' . count($bad) . ' bad)');
$check(in_array('262089911', (array)($ex['detected_work_orders'] ?? []), true), 'the drawing names work order 262089911');

// show only: every accessory and inventory row is a proposal, never an installed quantity
$acc = array_filter($obs, static fn($r): bool => in_array($r['kind'] ?? '', ['joint', 'termination', 'pipe'], true) && isset($r['proposal']['authority']));
$check(array_filter($acc, static fn(array $r): bool => $r['proposal']['authority'] !== 'proposal_only') === [], 'joints / terminations carry authority proposal_only');
$inv = (array)$data['equipment_inventory'];
$check($inv !== [] && array_filter($inv, static fn($r): bool => ($r['action'] ?? '') !== 'unknown' || !array_key_exists('installed_quantity', $r) || $r['installed_quantity'] !== null) === [],
    'equipment inventory found (' . count($inv) . ') and every row is action unknown, installed_quantity null');
$ends = (array)$data['cable_ends'];
$check($ends !== [] && array_filter($ends, static fn($p): bool => !isset($p['page'], $p['total'], $p['by_symbol'])) === [], 'cable_ends per page: page / total / by_symbol');

// the screen rows: HORUS side filled, current side «not read» without a current result
$rows = DrawingCompare::readersSideBySide(['wo_number' => '262089911'], null, ['status' => 'done', 'started_at' => '', 'error' => '', 'data' => $data]);
$byKey = array_column($rows, null, 'key');
$check(($byKey['segments']['horus'] ?? null) === (float)count($segments) && array_key_exists('current', $byKey['segments'] ?? []) && $byKey['segments']['current'] === null,
    'readersSideBySide: HORUS segments = ' . count($segments) . ', current not read');
$check(array_diff(['segments', 'total_length', 'pipes', 'joints', 'cabinets', 'stations', 'unknown_ends'], array_keys($byKey)) === [],
    'readersSideBySide rows: segments, total_length, pipes, joints, cabinets, stations, unknown_ends');
$running = DrawingCompare::readersSideBySide(['wo_number' => '262089911'], null, ['status' => 'running', 'started_at' => '2026-12-09 10:00:00', 'error' => '', 'data' => null]);
$check(array_filter($running, static fn(array $r): bool => $r['horus'] !== null || !str_contains($r['horus_note'], 'لسه بيقرا')) === [],
    'a HORUS read still running shows no number, only «لسه بيقرا»');

echo ($failures === 0 ? 'ALL PASS' : $failures . ' FAILED') . "\n";
exit($failures === 0 ? 0 : 1);
