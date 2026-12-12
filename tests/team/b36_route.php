<?php
declare(strict_types=1);

/**
 * MI PRO — batch 36 (coordinator 2026-12-11, option b), the employee's one click on a «راجع» surface through the real
 * route POST /orders/{id}/trench/surface-choice (a private test server on this worktree's code; DB = MIPRO_DB_NAME, a
 * mipro_test_* clone). The drawing = 262008615 page 9 as tests/team/b36_choice.php reads it (the key's marks, the printed
 * cells; the package file is checked there).
 *
 *  R1 the quantities tab shows the two numbers with «خد مجموع علامات الرسم (70)» and «خد الجدول (72.5)»; V-62 blocks (error)
 *  R2 no CSRF → refused; a role without orders.edit (finance) → 403; an approved order → refused with the lock message and
 *     no button — nothing written in any of them (0 decisions, the rows as they were)
 *  R3 «خد مجموع علامات الرسم (70)» (preview, then confirm): a wo_decisions row «V62:<doc>:9:AS:M» by the user (who / when),
 *     the old asphalt row archived (its reason = the note), 6 segment rows with «الموظف اختار مجموع علامات الرسم (70) بدل
 *     الجدول (72.5)» → 9 questions, Σ asphalt 70; V-62 gone; the audit row data.trench_surface_choice; no button left;
 *     the same click again → refused (nothing to choose); the rows answered as the package + «احسب» → 301010107 = 70
 *  R4 one asphalt segment drawn without its length: only «خد الجدول (72.5)» on the page; a posted marks choice → refused,
 *     nothing written; «خد الجدول (72.5)» → the row stays 72.5 with «الموظف اختار الجدول (72.5) — فيه مقطع على الرسم من
 *     غير طول مكتوب» (the marks' partial sum is no number to quote; no «راجع»), V-62 gone, no row archived
 *  R5 (review M1) no trench row of the drawing: a posted choice is refused, nothing written
 *  R6 (review M2) the asphalt row's length typed 70: «الجدول (72.5)» refused, nothing written
 *  R7 (review M3) the employee's soil on the row is on every segment after «العلامات», the street class still asked
 *  R8 (review M5) /decisions/add with a «V62:» code is refused
 * Usage: MIPRO_DB_NAME=mipro_test_b36 php tests/team/b36_route.php
 */

$root = dirname(__DIR__, 2);
$dbName = (string)getenv('MIPRO_DB_NAME');
if ($dbName !== 'mipro_test' && !str_starts_with($dbName, 'mipro_test_')) { // mipro_test = the full run's clone
    fwrite(STDERR, "ABORT: MIPRO_DB_NAME must be a mipro_test_* database, not '" . ($dbName !== '' ? $dbName : '?') . "'.\n");
    exit(2);
}
require_once $root . '/src/bootstrap.php';

use MiPro\Auth;
use MiPro\BoqRepository;
use MiPro\CatalogRepository;
use MiPro\Database;
use MiPro\OcrService;
use MiPro\RulesEngine;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$config = require (is_file($root . '/config/config.php') ? $root . '/config/config.php' : $root . '/config/config.example.php');
$pdo = Database::connect($config['db']);
if ((string)$pdo->query('SELECT DATABASE()')->fetchColumn() !== $dbName) {
    fwrite(STDERR, "ABORT: connected to another database.\n");
    exit(2);
}
$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$msg}\n";
    if (!$ok) {
        $fails++;
    }
};

// the private test server on this worktree (never :8085)
$port = (int)(getenv('MIPRO_B36_PORT') ?: 8236);
$php = PHP_BINARY;
$uploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mipro_b36_uploads';
@mkdir($uploads, 0777, true);
$env = array_merge(getenv(), ['MIPRO_DB_NAME' => $dbName, 'MIPRO_UPLOADS_DIR' => $uploads, 'MIPRO_ENV' => 'development']);
$server = proc_open([$php, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/public/index.php'], [1 => ['file', sys_get_temp_dir() . '/mipro_b36_srv.log', 'a'], 2 => ['file', sys_get_temp_dir() . '/mipro_b36_srv.log', 'a']], $pipes, $root, $env);
$base = 'http://127.0.0.1:' . $port;
$req = static function (string $url, string $cookie, ?array $post = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie, CURLOPT_TIMEOUT => 60]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['code' => $code, 'body' => substr($raw, $hs)];
};
for ($i = 0; $i < 50 && $req($base . '/login', tempnam(sys_get_temp_dir(), 'b36'))['code'] === 0; $i++) {
    usleep(100000);
}
$csrf = static fn(string $body): string => preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $body, $m) === 1 ? $m[1] : '';
$login = static function (string $user, string $pass) use ($req, $base, $csrf): string {
    $ck = tempnam(sys_get_temp_dir(), 'b36ck');
    $req($base . '/login', $ck, ['_csrf_token' => $csrf($req($base . '/login', $ck)['body']), 'username' => $user, 'password' => $pass]);
    return $ck;
};
// preview then confirm (the guard's one-time token), as tests/EngineeringTestSuite.php hReqConfirm
$confirm = static function (string $url, string $ck, array $post) use ($req, $csrf): array {
    $r = $req($url, $ck, $post);
    if ($r['code'] === 200 && preg_match('/name="_confirm_token" value="([0-9a-f]+)"/', $r['body'], $t) === 1) {
        return $req($url, $ck, ['_csrf_token' => $csrf($r['body']) ?: (string)$post['_csrf_token'], '_confirm_token' => $t[1], '_ack_big' => '1', '_ack_human' => '1']);
    }
    return $r;
};

$H = OcrService::SCANNED_TABLE_HEADER;
$marks = "8.0AS\n40.0AS\n9.5AS\n2.5AS\n1.0T\n2.5AS\n1.5T\n7.5AS\n3.9T";
$page = static fn(string $m): string => "--- PAGE 9 (OCR:winrt-ar+tesseract) ---\n300 SQMM 185 SQMM 70 SQMM\n{$m}\n{$H}\n"
    . "ABEXC|pull||blank\nABEXC|slab||blank\nABEXC|ceramic||blank\nABEXC|col3||blank\nABEXC|col2|6.4|unassigned\nABEXC|asphalt|72.5|ok\n"
    . "ABEXT|300|4|65|69|ok\nABEXT|185|14.6|78.4|93|ok\n";
// the key's counts / street classes of 262008615 (the package answers, tests/team/b36_choice.php C1 reads the key)
$keyAs = ['8.0' => [3, 'إسفلتي مصان', 4], '40.0' => [2, 'إسفلتي مصان', 4], '9.5' => [1, 'إسفلتي مصان', 4], '7.5' => [1, 'إسفلتي رئيسي / فرعي', 0]];

$woc = new WorkOrderRepository($pdo);
$trench = new TrenchCalcEngine($pdo, new CatalogRepository($pdo), new BoqRepository($pdo));
$admin = (int)$pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
$nums = ['2026555761', '2026555762', '2026555763', '2026555764', '2026555765'];
$clean = static function () use ($pdo, $nums): void {
    $ids = array_map('intval', $pdo->query("SELECT id FROM work_orders WHERE wo_number IN ('" . implode("','", $nums) . "')")->fetchAll(PDO::FETCH_COLUMN));
    if ($ids !== []) {
        $in = implode(',', $ids);
        foreach (['wo_boq_items', 'wo_boq_items_archive', 'wo_trench_rows', 'wo_trench_rows_archive', 'wo_ocr_results', 'wo_documents', 'wo_warnings', 'wo_decisions', 'wo_versions', 'wo_financial_lifecycle', 'audit_events', 'boq_change_tokens'] as $t) {
            try {
                $pdo->exec("DELETE FROM {$t} WHERE work_order_id IN ({$in})");
            } catch (Throwable) {
            }
        }
        $pdo->exec("DELETE FROM work_orders WHERE id IN ({$in})");
    }
    $pdo->exec("DELETE FROM users WHERE username = 'b36_fin'");
};
$make = static function (string $num, string $text, bool $move = true) use ($pdo, $woc, $trench, $admin): array {
    $wo = $woc->create(['wo_number' => $num, 'wo_type' => '802', 'contract_no' => '4400023690', 'location' => 'اختبار B36 اختيار السطح'], $admin);
    $pdo->prepare("INSERT INTO wo_documents (work_order_id, doc_type, original_name, stored_name, mime_type, file_size, parse_status, uploaded_by) VALUES (:wo, 'sketch', 'L.T-262008615.pdf', 'b36.pdf', 'application/pdf', 1, 'ocr_done', :u)")
        ->execute([':wo' => $wo, ':u' => $admin]);
    $doc = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO wo_ocr_results (work_order_id, document_id, engine, extracted_text, extracted_items_json, confidence) VALUES (:wo, :d, 'test', :t, '[]', 80)")
        ->execute([':wo' => $wo, ':d' => $doc, ':t' => $text]);
    $rows = OcrService::trenchRowsFromOcr(['extracted_text' => $text, 'original_name' => 'L.T-262008615.pdf'], '802', 0, null, true)['rows'];
    if ($move) {
        $trench->addExtractedRows($wo, $rows, $doc);
    }
    return [$wo, $doc];
};
$asOf = static fn(array $rows): array => array_values(array_filter($rows, static fn(array $r): bool => str_contains((string)$r['notes'], '(AS)')));
$v62 = static fn(int $wo): array => array_values(array_filter((array)((new RulesEngine($pdo))->evaluate($wo)['items'] ?? []), static fn($x): bool => is_array($x) && ($x['rule_code'] ?? '') === 'V-62'));
$decs = static function (int $wo) use ($pdo): array {
    $st = $pdo->prepare('SELECT rule_code, user_id, created_at FROM wo_decisions WHERE work_order_id = :wo AND rule_code LIKE :p');
    $st->execute([':wo' => $wo, ':p' => 'V62:%']);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$btnM = 'خد مجموع علامات الرسم (70)';
$btnT = 'خد الجدول (72.5)';
$noteM = 'الموظف اختار مجموع علامات الرسم (70) بدل الجدول (72.5)';
$noteT = 'الموظف اختار الجدول (72.5) بدل مجموع علامات الرسم (70)';

$clean();
$res = [];
try {
    [$wo, $doc] = $make($nums[0], $page($marks));
    $url = $base . '/orders/' . $wo . '/trench/surface-choice';
    $post = static fn(string $tok, string $choice) => ['_csrf_token' => $tok, 'doc_id' => (string)$doc, 'page' => '9', 'surface' => 'AS', 'choice' => $choice];
    $ck = $login('admin', 'admin123');
    $pg = $req($base . '/orders/' . $wo . '?tab=quantities', $ck);
    $tok = $csrf($pg['body']);
    $v0 = $v62($wo);
    $res['R1'] = [$pg['code'], str_contains($pg['body'], $btnM), str_contains($pg['body'], $btnT), str_contains($pg['body'], 'علامات الرسم 70 م · الجدول 72.5 م'),
        count($v0), $v0[0]['severity'] ?? null, str_contains($pg['body'], 'V-62 ·')];
    // R2
    $rowsBefore = $trench->listTrenchRows($wo);
    $noCsrf = $req($url, $ck, ['doc_id' => (string)$doc, 'page' => '9', 'surface' => 'AS', 'choice' => 'M']);
    Auth::createUser($pdo, 'مالية اختبار B36', 'b36_fin', 'B36Fin#2026x', 'finance');
    $fck = $login('b36_fin', 'B36Fin#2026x');
    $fin = $req($url, $fck, $post($csrf($req($base . '/orders/' . $wo . '?tab=quantities', $fck)['body']), 'M'));
    $finPage = $req($base . '/orders/' . $wo . '?tab=quantities', $fck)['body'];
    $pdo->prepare("UPDATE work_orders SET status = 'approved' WHERE id = :id")->execute([':id' => $wo]);
    $lockPage = $req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body'];
    $locked = $confirm($url, $ck, $post($tok, 'M'));
    $lockFlash = $req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body'];
    $pdo->prepare("UPDATE work_orders SET status = 'review' WHERE id = :id")->execute([':id' => $wo]);
    $res['R2'] = [$noCsrf['code'] !== 200 || !str_contains($noCsrf['body'], '_confirm_token'), $fin['code'], str_contains($finPage, $btnM), str_contains($lockPage, $btnM),
        str_contains($lockFlash, TrenchCalcEngine::APPROVED_LOCK_MESSAGE), count($decs($wo)), $trench->listTrenchRows($wo) == $rowsBefore];
    // R3
    $before = microtime(true);
    $done = $confirm($url, $ck, $post($tok, 'M'));
    $flash = $req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body'];
    $rows = $trench->listTrenchRows($wo);
    $as = $asOf($rows);
    $d = $decs($wo);
    $arch = $pdo->prepare('SELECT COUNT(*) FROM wo_trench_rows_archive WHERE work_order_id = :wo');
    $arch->execute([':wo' => $wo]);
    $aud = $pdo->prepare("SELECT COUNT(*) FROM audit_events WHERE work_order_id = :wo AND event_type = 'data.trench_surface_choice'");
    $aud->execute([':wo' => $wo]);
    $again = $confirm($url, $ck, $post($tok, 'M'));
    $againFlash = $req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body'];
    $res['R3'] = [$done['code'], array_column($d, 'rule_code'), (int)($d[0]['user_id'] ?? 0) === $admin, (int)$arch->fetchColumn(), count($as),
        round(array_sum(array_column($as, 'length_m')), 3), count(array_filter($as, static fn(array $r): bool => str_contains((string)$r['notes'], $noteM))),
        count(array_filter($rows, [TrenchCalcEngine::class, 'cableQuestionOpen'])), count($v62($wo)), (int)$aud->fetchColumn(),
        str_contains($flash, $noteM), str_contains($flash, $btnM), str_contains($againFlash, 'مش «راجع» دلوقتي'), count($decs($wo))];
    // the rows answered as the package (the key's counts; tiles 1 / 1.5 / 3.9 → 3 / 2 / 1; the two 2.5 m asphalt 3 / 2) + «احسب»
    $tileCount = ['1.0' => 3, '1.5' => 2, '3.9' => 1];
    $twoFive = [3, 2];
    foreach ($rows as $r) {
        $len = number_format((float)$r['length_m'], 1, '.', '');
        $ch = null;
        if (str_contains((string)$r['notes'], '(AS)')) {
            $ch = isset($keyAs[$len]) ? ['lv_cables' => (string)$keyAs[$len][0], 'street_layer' => $keyAs[$len][1], 'protected_width' => (string)$keyAs[$len][2]]
                : ['lv_cables' => (string)array_shift($twoFive), 'street_layer' => 'إسفلتي رئيسي / فرعي'];
        } elseif (str_contains((string)$r['notes'], '(T)') && isset($tileCount[$len])) {
            $ch = ['lv_cables' => (string)$tileCount[$len]];
        } elseif (TrenchCalcEngine::cableQuestionOpen($r)) {
            $ch = ['lv_cables' => '3']; // column 2 (6.4 earth): the key's 301010101 = 6.4 of 1–3 LV cables
        }
        if ($ch !== null) {
            $trench->editTrenchRows($wo, [(int)$r['id']], $ch);
        }
    }
    $trench->calculateAndSyncBoq($wo, $admin);
    $q = $pdo->prepare("SELECT ROUND(SUM(quantity), 3) FROM wo_boq_items WHERE work_order_id = :wo AND item_code = '301010107'");
    $q->execute([':wo' => $wo]);
    $res['R3boq'] = (float)$q->fetchColumn();
    // R4 one segment without its length
    [$wo2, $doc2] = $make($nums[1], $page(str_replace("40.0AS", 'AS', $marks)));
    $url2 = $base . '/orders/' . $wo2 . '/trench/surface-choice';
    $pg2 = $req($base . '/orders/' . $wo2 . '?tab=quantities', $ck);
    $tok2 = $csrf($pg2['body']);
    $p2 = static fn(string $choice) => ['_csrf_token' => $tok2, 'doc_id' => (string)$doc2, 'page' => '9', 'surface' => 'AS', 'choice' => $choice];
    $mRef = $confirm($url2, $ck, $p2('M'));
    $mFlash = $req($base . '/orders/' . $wo2 . '?tab=quantities', $ck)['body'];
    $decM = count($decs($wo2));
    $tDone = $confirm($url2, $ck, $p2('T'));
    $as2 = $asOf($trench->listTrenchRows($wo2));
    $arch->execute([':wo' => $wo2]);
    $res['R4'] = [str_contains($pg2['body'], 'خد مجموع علامات الرسم'), str_contains($pg2['body'], $btnT), str_contains($mFlash, 'من غير طول مكتوب'), $decM,
        array_column($decs($wo2), 'rule_code') === ['V62:' . $doc2 . ':9:AS:T'], count($as2), (float)($as2[0]['length_m'] ?? 0),
        str_contains((string)($as2[0]['notes'] ?? ''), 'الموظف اختار الجدول (72.5) — فيه مقطع على الرسم من غير طول مكتوب'), str_contains((string)($as2[0]['notes'] ?? ''), OcrService::TABLE_REVIEW_MARK), count($v62($wo2)), (int)$arch->fetchColumn()];
    // R5 / R6 / R7 / R8 (independent review 2026-12-12)
    $open = static function (int $wo, int $doc) use ($req, $base, $ck, $csrf, $confirm): callable {
        $tok = $csrf($req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body']);
        return static function (string $choice) use ($req, $base, $ck, $confirm, $tok, $wo, $doc): string {
            $confirm($base . '/orders/' . $wo . '/trench/surface-choice', $ck, ['_csrf_token' => $tok, 'doc_id' => (string)$doc, 'page' => '9', 'surface' => 'AS', 'choice' => $choice]);
            return $req($base . '/orders/' . $wo . '?tab=quantities', $ck)['body'];
        };
    };
    [$wo3, $doc3] = $make($nums[2], $page($marks), false);
    $f5 = $open($wo3, $doc3)('M');
    $res['R5'] = [str_contains($f5, 'مش في جدول الحفر'), count($decs($wo3)), count($trench->listTrenchRows($wo3))];
    [$wo4, $doc4] = $make($nums[3], $page($marks));
    $asId = (int)($asOf($trench->listTrenchRows($wo4))[0]['id'] ?? 0);
    $logEdit = static function (array $cells) use ($pdo, $trench, $wo4, $asId, $admin): void {
        $trench->editTrenchRows($wo4, [$asId], $cells, $admin);
        (new \MiPro\AuditLogger($pdo))->log($wo4, TrenchCalcEngine::EDIT_AUDIT_EVENT, $admin, 'admin', null, ['rows' => [$asId => $cells]]);
    };
    $trench->editTrenchRows($wo4, [$asId], ['length_m' => '70'], $admin);
    $rows6 = $trench->listTrenchRows($wo4);
    $f6 = $open($wo4, $doc4)('T');
    $res['R6'] = [str_contains($f6, 'مجموعها 70 م'), count($decs($wo4)), $trench->listTrenchRows($wo4) == $rows6];
    $trench->editTrenchRows($wo4, [$asId], ['length_m' => '72.5'], $admin);
    $logEdit(['soil_type' => 'صخرية']);
    $open($wo4, $doc4)('M');
    $as4 = $asOf($trench->listTrenchRows($wo4));
    $res['R7'] = [count($as4), count(array_filter($as4, static fn(array $r): bool => (string)$r['soil_type'] === 'صخرية')),
        count(array_filter($as4, static fn(array $r): bool => str_contains((string)$r['notes'], TrenchCalcEngine::STREET_CLASS_PENDING)))];
    $tok8 = $csrf($req($base . '/orders/' . $wo3 . '?tab=quantities', $ck)['body']);
    $req($base . '/orders/' . $wo3 . '/decisions/add', $ck, ['_csrf_token' => $tok8, 'rule_code' => 'V62:' . $doc3 . ':9:AS:T', 'decision_note' => 'x']);
    $res['R8'] = [count($decs($wo3))];
    // R9 (second review H2): two sheets, each with its table — the rows carry both, «الجدول» of page 9 is taken
    [$wo5, $doc5] = $make($nums[4], $page($marks) . "--- PAGE 10 (OCR:winrt-ar+tesseract) ---\n300 SQMM\n30.0AS\n{$H}\nABEXC|asphalt|30|ok\n");
    $sum9 = static fn(): float => round(array_sum(array_column($asOf($trench->listTrenchRows($wo5)), 'length_m')), 3);
    $s0 = $sum9();
    $f9 = $open($wo5, $doc5)('T');
    $res['R9'] = [$s0, $sum9(), array_column($decs($wo5), 'rule_code') === ['V62:' . $doc5 . ':9:AS:T'], count($v62($wo5))];
} catch (Throwable $e) {
    $res['error'] = $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine();
    echo 'ERROR: ' . $res['error'] . "\n";
}
$clean();
proc_terminate($server);
proc_close($server);

$j = static fn(mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE);
$check(!isset($res['error']) && ($res['R1'] ?? null) === [200, true, true, true, 1, 'error', true],
    'R1 the quantities tab: both numbers with «' . $btnM . '» and «' . $btnT . '» (the rule code behind «تفاصيل فنية» for the owner); V-62 blocks (error) (' . $j($res['R1'] ?? $res) . ')');
$check(($res['R2'] ?? null) === [true, 403, false, false, true, 0, true],
    'R2 no CSRF → refused; finance (no orders.edit) → 403 and no button; approved → no button, the lock message; nothing written (' . $j($res['R2'] ?? null) . ')');
$check(($res['R3'] ?? null) === [302, ['V62:' . ($doc ?? 0) . ':9:AS:M'], true, 1, 6, 70.0, 6, 9, 0, 1, true, false, true, 1] && ($res['R3boq'] ?? null) === 70.0,
    'R3 «' . $btnM . '»: the decision by the user, the old asphalt row archived, 6 segment rows «' . $noteM . '» → 9 questions, V-62 gone, audited, no button left, a second click refused; answered as the package → 301010107 = 70 (' . $j([$res['R3'] ?? null, $res['R3boq'] ?? null]) . ')');
$check(($res['R4'] ?? null) === [false, true, true, 0, true, 1, 72.5, true, false, 0, 0],
    'R4 one segment without its length: only «' . $btnT . '»; a posted marks choice refused (nothing written); the table → 72.5 «الموظف اختار الجدول (72.5) — فيه مقطع على الرسم من غير طول مكتوب», no «راجع», V-62 gone, nothing archived (' . $j($res['R4'] ?? null) . ')');

$check(($res['R5'] ?? null) === [true, 0, 0], 'R5 no trench row of the drawing: the choice is refused, nothing written (' . $j($res['R5'] ?? null) . ')');
$check(($res['R6'] ?? null) === [true, 0, true], 'R6 the asphalt row typed 70: «الجدول (72.5)» refused, nothing written (' . $j($res['R6'] ?? null) . ')');
$check(($res['R7'] ?? null) === [6, 6, 6], 'R7 the typed soil is on the 6 segments, each still asking its street class (' . $j($res['R7'] ?? null) . ')');
$check(($res['R8'] ?? null) === [0], 'R8 /decisions/add refuses a «V62:» code (' . $j($res['R8'] ?? null) . ')');

$check(($res['R9'] ?? null) === [102.5, 102.5, true, 0], 'R9 two sheets with their tables: «خد الجدول» of page 9 taken, 102.5 m stays, V-62 gone (' . $j($res['R9'] ?? null) . ')');

echo $fails === 0 ? "ALL B36 ROUTE CHECKS PASSED\n" : "{$fails} FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
