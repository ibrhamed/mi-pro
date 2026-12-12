<?php
declare(strict_types=1);

/**
 * MI PRO — batch 35 (coordinator after L-41; migration 090): L-41 says WHICH streets allow paver; it adds none by itself.
 * On a «رئيسي / فرعي» row 306010003 is billed only when wo_trench_rows.paver_source is 'drawing' / 'template' / 'user'
 * (TrenchCalcEngine::paverSourced — the column only); 'reader' (OcrService::surfaceTrenchFields' automatic mark) or NULL
 * bills nothing. «مصان» keeps its behaviour from before batch 35. The notes are never read nor written for it.
 *  G1 a main / sub row, paver = 1, w 1.2, paver_source reader / NULL → no 306010003 (whatever the notes say, the old note
 *     mark included); a database before 090 (no key): a readers' row → none
 *  G2 the same row with paver_source user / template / drawing → 306010003 = 2.0; before 090 a non-reader row → 2.0
 *  G3 «مصان» with the reader's paver mark (reader / NULL) → 306010003 = 2.0 (unchanged)
 *  G4 paverUnsourced / the frame: the reader-only paver on main / sub is shown with «مش محسوبة…» and a confirm form that
 *     posts use_paver = 1 (was 0) to /trench/save (the same preview — BoqChangeGuard::TRENCH_FIELDS has paver_source, so a
 *     confirm on a stored 1 is a change, not «مفيش خانة اتغيرت»); the readers strip the old note mark
 *     (stripPaverMark, OcrService rows via addExtractedRows, HorusReviewImporter) and tag their rows 'reader'
 *  G5 (DB, only with MIPRO_B35_G5=1 and MIPRO_DB_NAME = mipro_test* that has migration 090; rolled back) editTrenchRows:
 *     a reader row with 290-char notes — «نعم» saves (no «Data too long»), paver_source = user + who + when, notes
 *     byte-for-byte unchanged, 2.0 billed; «—» clears the three columns; a reader row keeps 'reader' through a layer change
 * Usage: php tests/team/b35_paver_guard.php   (G5: MIPRO_B35_G5=1 MIPRO_DB_NAME=mipro_test_<x> php tests/team/b35_paver_guard.php)
 */

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

use MiPro\BoqRepository;
use MiPro\CatalogRepository;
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
$row = static fn(string $layer, ?string $src, array $extra = []): array => $extra + ['id' => 1, 'street_layer' => $layer, 'soil_type' => 'عاديه',
    'lv_cables' => 0, 'mv_cables' => 4, 'length_m' => 10.0, 'protected_width' => $layer === $P ? 2.0 : 0.0, 'use_paver' => 1,
    'tile_width' => 0.0, 'tile_type' => '', 'notes' => '', 'paver_source' => $src];
$q = static fn(array $r): ?float => isset(($a = T::accumulate([$r], 2026))['306010003']) ? round((float)$a['306010003']['qty'], 3) : null;
$oldMark = ['notes' => T::AUTO_NOTE_PREFIX . ' (AS) ' . T::LEGACY_PAVER_NOTE_MARK];

$check(T::mvWidth(4) === 1.2 && $q($row($M, 'reader')) === null && $q($row($M, null)) === null && $q($row($M, 'reader', $oldMark)) === null
    && $q(array_diff_key($row($M, null, $oldMark), ['paver_source' => 1])) === null
    && $q(array_diff_key($row($M, null, ['source_ref' => 'horus:x:1']), ['paver_source' => 1])) === null,
    'G1 main / sub, paver 1, w 1.2: paver_source reader / NULL → no 306010003; no column (before 090) + a readers\' row → none (the notes mark is not read)');

$check($q($row($M, 'user')) === 2.0 && $q($row($M, 'template')) === 2.0 && $q($row($M, 'drawing')) === 2.0
    && $q(array_diff_key($row($M, null, ['source_ref' => 'owner_doc:x p1']), ['paver_source' => 1])) === 2.0,
    'G2 main / sub with paver_source user / template / drawing, w 1.2 → 306010003 = 2.0; no column (before 090) + a non-reader row → 2.0 (nothing moves before the migration)');

$check($q($row($P, 'reader')) === 2.0 && $q($row($P, null)) === 2.0 && $q(array_diff_key($row($P, null), ['paver_source' => 1])) === 2.0,
    'G3 «مصان» with the reader paver mark / no source → 306010003 = 2.0 (unchanged)');

$tpl = (string)file_get_contents($root . '/templates/orders/partials/trench_frame_edit.php');
$eng = (string)file_get_contents($root . '/src/TrenchCalcEngine.php');
$imp = (string)file_get_contents($root . '/src/HorusReviewImporter.php');
$check(T::paverUnsourced($row($M, 'reader')) && T::paverUnsourced($row($M, null)) && !T::paverUnsourced($row($M, 'user')) && !T::paverUnsourced($row($P, 'reader'))
    && !T::paverUnsourced($row($M, 'reader', ['use_paver' => 0]))
    && T::PAVER_UNSOURCED_NOTE === 'مش محسوبة في المقايسة لحد ما تأكدها.'
    && str_contains($tpl, '[use_paver]" value="1"><input type="hidden" name="rows[p<?= (int)$tfPid ?>][was_use_paver]" value="0">')
    && T::stripPaverMark('صف ' . T::LEGACY_PAVER_NOTE_MARK . ' من الرسم') === 'صف من الرسم' && T::stripPaverMark('صف عادي') === 'صف عادي'
    && str_contains($eng, "\$note = self::stripPaverMark(\$note);") && str_contains($eng, "\$this->addTrenchRow(\$workOrderId, \$row, !empty(\$row['calc_excluded']) ? ['calc_excluded' => 1] : [], ['source' => 'reader']);")
    && preg_match("/TRENCH_FIELDS = \\[[^\\]]*'paver_source'\\]/", (string)file_get_contents($root . '/src/BoqChangeGuard.php')) === 1
    && str_contains($imp, 'TrenchCalcEngine::stripPaverMark($notes)') && substr_count($imp, "['source' => 'reader']") === 2
    && !preg_match('/notes[^;\n]*LEGACY_PAVER_NOTE_MARK|LEGACY_PAVER_NOTE_MARK[^;\n]*notes/', substr($eng, (int)strpos($eng, 'public function editTrenchRows'), 6000)),
    'G4 unsourced paver shown «مش محسوبة…» + confirm form (the preview guard sees a paver_source change, so «نعم» on a stored 1 is no «nothing changed»); readers strip the old mark and tag rows reader; editTrenchRows never writes notes for it');

$db = (string)getenv('MIPRO_DB_NAME');
if (getenv('MIPRO_B35_G5') === '1' && preg_match('/\Amipro_test[a-z0-9_]*\z/', $db) === 1) {
    $pdo = new PDO('mysql:host=127.0.0.1;dbname=' . $db . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $e = new T($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
    if (!$e->hasPaverSourceColumns()) {
        echo "FAIL: G5 {$db} has no migration 090 columns\n";
        $fails++;
    } else {
        $wo = (int)$pdo->query("SELECT id FROM work_orders WHERE deleted_at IS NULL AND status <> 'approved' ORDER BY id LIMIT 1")->fetchColumn();
        $uid = (int)$pdo->query("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
        $long = T::AUTO_NOTE_PREFIX . ' (AS) — ' . str_repeat('م', 290 - mb_strlen(T::AUTO_NOTE_PREFIX . ' (AS) — ') - 24) . ' — يرجى المراجعة البشرية';
        $get = static fn(int $id): array => $pdo->query("SELECT * FROM wo_trench_rows WHERE id = {$id}")->fetch();
        $pdo->beginTransaction();
        $err = '';
        try {
            $rid = $e->addTrenchRow($wo, ['street_layer' => $P, 'soil_type' => 'عاديه', 'mv_cables' => 4, 'length_m' => '10', 'protected_width' => '2.5',
                'use_paver' => 1, 'notes' => $long], [], ['source' => 'reader']);
            $r0 = $get($rid);
            $e->editTrenchRows($wo, [$rid], ['street_layer' => $M], $uid);
            $r1 = $get($rid);
            $e1 = $e->editTrenchRows($wo, [$rid], ['use_paver' => '1'], $uid); // equal to the stored 1: still his choice
            $r2 = $get($rid);
            $e->editTrenchRows($wo, [$rid], ['use_paver' => '0'], $uid);
            $r3 = $get($rid);
            $nid = $e->addTrenchRow($wo, ['street_layer' => $M, 'soil_type' => 'عاديه', 'mv_cables' => 4, 'length_m' => '10', 'use_paver' => 1, 'notes' => 'b35 added'],
                [], ['source' => 'user', 'by' => $uid, 'at' => date('Y-m-d H:i:s')]);
            $r4 = $get($nid);
        } catch (Throwable $t) {
            $err = $t->getMessage();
        } finally {
            $pdo->rollBack();
        }
        $check($err === '' && mb_strlen($long) === 290 && $r0['notes'] === $long && $r0['paver_source'] === 'reader'
            && $r1['paver_source'] === 'reader' && $q($r1) === null
            && isset($e1['after'][$rid]['use_paver']) && $r2['paver_source'] === 'user' && (int)$r2['paver_confirmed_by'] === $uid && $r2['paver_confirmed_at'] !== null
            && $r2['notes'] === $long && $q($r2) === 2.0
            && $r3['paver_source'] === null && $r3['paver_confirmed_by'] === null && $r3['paver_confirmed_at'] === null && (int)$r3['use_paver'] === 0 && $r3['notes'] === $long
            && $r4['paver_source'] === 'user' && $q($r4) === 2.0,
            "G5 on {$db} (rolled back): 290-char reader notes — layer change keeps 'reader' (no paver); «نعم» saves, user + who + when, notes unchanged, 2.0; «—» clears; error: '{$err}'");
    }
} else {
    echo "SKIP: G5 needs MIPRO_B35_G5=1 and MIPRO_DB_NAME = mipro_test* (with migration 090)\n";
}

echo $fails === 0 ? "ALL B35 PAVER GUARD CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
