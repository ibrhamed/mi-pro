<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 (coordinator after L-41): L-41 says WHICH streets allow paver; it adds none by itself. On a
 * «رئيسي / فرعي» row 306010003 is billed only when use_paver = 1 has a source — a drawing / template «فرادة = نعم» cell
 * (any non-reader row) or the employee (TrenchCalcEngine::PAVER_USER_MARK). The reader's automatic mark (OcrService::
 * surfaceTrenchFields, asphalt width ≥ 2) alone never bills it. «مصان» keeps its behaviour from before batch 35.
 *  G1 a main / sub reader row (OcrService note / HORUS segment review source_ref), paver = 1, w 1.2 → no 306010003
 *  G2 the same row with the employee's mark → 306010003 = 2.0; a non-reader row (owner_doc / golden package) → 2.0
 *  G3 a «مصان» reader row with the reader's paver mark → 306010003 = 2.0 (unchanged)
 *  G4 paverUnsourced / the frame: the reader-only paver on main / sub is shown with «مش محسوبة…» and a confirm form that
 *     posts use_paver = 1 (was 0) to /trench/save (the same preview)
 *  G5 (DB, only with MIPRO_B35_G5=1 and MIPRO_DB_NAME = mipro_test*, rolled back; Suite B35 runs the pure part) editTrenchRows: «نعم» chosen on a reader row = the mark
 *     (even when it equals the stored 1), «—» takes it away; a non-reader row gets no mark
 * Usage: php tests/team/b35_paver_guard.php   (G5: MIPRO_B35_G5=1 MIPRO_DB_NAME=mipro_test_<x> php tests/team/b35_paver_guard.php)
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\HorusReviewImporter;
use MiPro\TrenchCalcEngine as T;

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};
$M = 'إسفلتي رئيسي / فرعي';
$P = 'إسفلتي مصان';
$row = static fn(string $layer, array $extra = []): array => $extra + ['id' => 1, 'street_layer' => $layer, 'soil_type' => 'عاديه',
    'lv_cables' => 0, 'mv_cables' => 4, 'length_m' => 10.0, 'protected_width' => $layer === $P ? 2.0 : 0.0, 'use_paver' => 1,
    'tile_width' => 0.0, 'tile_type' => '', 'notes' => ''];
$q = static fn(array $r): ?float => isset(($a = T::accumulate([$r], 2026))['306010003']) ? round((float)$a['306010003']['qty'], 3) : null;
$ocr = ['notes' => T::AUTO_NOTE_PREFIX . ' (AS) — يرجى المراجعة البشرية'];
$horus = ['notes' => 'مراجعة مقاطع الكروكي', 'source_ref' => HorusReviewImporter::SOURCE_PREFIX . ':rev3:S12'];

$check(T::mvWidth(4) === 1.2 && $q($row($M, $ocr)) === null && $q($row($M, $horus)) === null
    && T::isReaderRow($row($M, $ocr)) && T::isReaderRow($row($M, $horus)) && !T::paverSourced($row($M, $ocr)),
    'G1 main / sub reader row (OcrService / HORUS review), reader paver mark, w 1.2 → no 306010003');

$userOcr = ['notes' => $ocr['notes'] . ' ' . T::PAVER_USER_MARK];
$check($q($row($M, $userOcr)) === 2.0 && $q($row($M, ['notes' => 'صف #4 من جدول المقاطع', 'source_ref' => 'owner_doc:x'])) === 2.0
    && $q($row($M, ['notes' => 'golden exam (rolled back)'])) === 2.0 && $q($row($M)) === 2.0,
    'G2 employee-set paver (mark) on the reader row → 306010003 = 2.0; owner_doc / golden / added rows → 2.0');

$check($q($row($P, $ocr)) === 2.0 && $q($row($P, $horus)) === 2.0 && $q($row($P)) === 2.0,
    'G3 «مصان» with the reader paver mark → 306010003 = 2.0 (unchanged)');

$tpl = (string)file_get_contents($root . '/templates/orders/partials/trench_frame_edit.php');
$check(T::paverUnsourced($row($M, $ocr)) && !T::paverUnsourced($row($M, $userOcr)) && !T::paverUnsourced($row($P, $ocr))
    && !T::paverUnsourced($row($M, $ocr + ['use_paver' => 0]))
    && T::PAVER_UNSOURCED_NOTE === 'مش محسوبة في المقايسة لحد ما تأكدها.'
    && str_contains($tpl, 'TrenchCalcEngine::paverUnsourced($tfById[(int)$id])') && str_contains($tpl, 'TrenchCalcEngine::PAVER_UNSOURCED_NOTE')
    && str_contains($tpl, '[use_paver]" value="1"><input type="hidden" name="rows[p<?= (int)$tfPid ?>][was_use_paver]" value="0">')
    && str_contains($tpl, "'/trench/save'"),
    'G4 reader-only paver on main / sub: shown «مش محسوبة…» with a confirm form (use_paver 1, was 0 → /trench/save)');

$db = (string)getenv('MIPRO_DB_NAME');
if (getenv('MIPRO_B35_G5') === '1' && preg_match('/\Amipro_test[a-z0-9_]*\z/', $db) === 1) {
    $pdo = new PDO('mysql:host=127.0.0.1;dbname=' . $db . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $eng = new T($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
    $wo = (int)$pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND status <> 'approved' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->beginTransaction();
    try {
        $rid = $eng->addTrenchRow($wo, ['street_layer' => $P, 'soil_type' => 'عاديه', 'mv_cables' => 4, 'length_m' => '10', 'protected_width' => '2.5',
            'use_paver' => 1, 'notes' => T::AUTO_NOTE_PREFIX . ' (AS) — b35 guard test']);
        $eng->editTrenchRows($wo, [$rid], ['street_layer' => $M]);
        $n0 = (string)$pdo->query("SELECT notes FROM wo_trench_rows WHERE id = {$rid}")->fetchColumn();
        $r0 = $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$rid}")->fetch();
        $e1 = $eng->editTrenchRows($wo, [$rid], ['use_paver' => '1']); // equal to the stored 1: still the employee's choice
        $r1 = $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$rid}")->fetch();
        $eng->editTrenchRows($wo, [$rid], ['use_paver' => '0']);
        $r2 = $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$rid}")->fetch();
        $nid = $eng->addTrenchRow($wo, ['street_layer' => $M, 'soil_type' => 'عاديه', 'mv_cables' => 4, 'length_m' => '10', 'use_paver' => 0, 'notes' => 'b35 added row']);
        $eng->editTrenchRows($wo, [$nid], ['use_paver' => '1']);
        $r3 = $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$nid}")->fetch();
    } finally {
        $pdo->rollBack();
    }
    $check(!str_contains($n0, T::PAVER_USER_MARK) && $q($r0) === null && isset($e1['after'][$rid]['use_paver'])
        && str_contains((string)$r1['notes'], T::PAVER_USER_MARK) && (int)$r1['use_paver'] === 1 && $q($r1) === 2.0
        && !str_contains((string)$r2['notes'], T::PAVER_USER_MARK) && (int)$r2['use_paver'] === 0
        && !str_contains((string)$r3['notes'], T::PAVER_USER_MARK) && $q($r3) === 2.0,
        "G5 on {$db} (rolled back): layer change keeps the reader mark unbilled; «نعم» chosen = the mark → 2.0; «—» removes it; an added row needs no mark");
} else {
    echo "SKIP: G5 needs MIPRO_B35_G5=1 and MIPRO_DB_NAME = mipro_test*\n";
}

echo $fails === 0 ? "ALL B35 PAVER GUARD CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
