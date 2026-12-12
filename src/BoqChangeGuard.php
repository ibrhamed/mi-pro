<?php
declare(strict_types=1);

namespace MiPro;

use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Preview before every button that changes the BOQ (docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md, owner
 * «موافق انجز» 2026-12-09: ق-1 .. ق-4). Incidents 19:22 / 19:07 / 22:04 (docs/RECON_172_2026-12-08.md) changed the BOQ
 * from one click with no view of the result.
 *
 * SHADOW RUN (§3-1): the very code the button runs is executed inside ONE transaction on the request's PDO, the order
 * is snapshotted before and after, then everything is ROLLED BACK — the preview is the execution itself, no per-engine
 * dry-run copy. The engines respect a caller's transaction (`$ownTx = !inTransaction()`); a run that ends the guard's
 * transaction (an unconditional commit inside) is detected and reported, and after the rollback the order state is
 * re-read and compared with the state before (a write that escaped the transaction is never silently accepted).
 *
 * What a preview does NOT roll back (review docs/codex_C_spec_review.md §2): the preview entry kept in the PHP session
 * (this class), burnt AUTO_INCREMENT numbers, the PHP error log, and — on the upload routes only — the files and the
 * document reading done before the guard (spec §3-6: uploads are inputs, they never touch the BOQ). No business row
 * changes; a refusal of the confirmation (state changed / result differs / locked line) is audited on purpose AFTER
 * the rollback.
 *
 * TOKEN (§3-4): one-time, 15 min (TTL, ق-4), bound to the user, the session, the action, the route, the order and the
 * posted inputs (stored: the confirmation runs with the STORED inputs, the second POST is not read), the hash of the
 * order state before and the hash of the previewed change. At the confirmation the run is repeated inside a real
 * transaction: state changed since the preview, a different result, an approved order or a touched approved_locked
 * line → ROLLBACK and refusal.
 *
 * BIG (ق-3): |Δ contractor total| ≥ 10 % of the total before OR ≥ 50,000 SAR → red banner + mandatory «راجعت الفرق».
 * HUMAN: a line a person decided (TrenchCalcEngine::isHumanDecidedBoqRow) would be archived / changed → orange banner +
 * mandatory acknowledgement.
 */
final class BoqChangeGuard
{
    public const TTL = 900; // ق-4: 15 minutes
    public const MAX_TOKENS = 20;
    public const BIG_PCT = 0.10; // ق-3
    public const BIG_ABS = 50000.0; // ق-3 (SAR)
    public const SESSION_KEY = 'boq_change_previews';
    public const TOKEN_FIELD = '_confirm_token';
    public const ACK_BIG = '_ack_big';
    public const ACK_HUMAN = '_ack_human';
    /** posted fields that are not inputs of the action (never stored, never hashed) */
    public const CONTROL_FIELDS = ['_csrf_token', self::TOKEN_FIELD, self::ACK_BIG, self::ACK_HUMAN];

    public const EVENT_CONFIRMED = 'boq.change_confirmed';
    public const EVENT_REFUSED = 'boq.change_refused';
    public const EVENT_VIOLATION = 'boq.guard_violation';

    public const MSG_EXPIRED = 'المعاينة انتهت أو اتستخدمت. اعمل معاينة جديدة.';
    public const MSG_MISMATCH = 'التأكيد مش لنفس الأمر/الإجراء. اعمل معاينة جديدة.';
    public const MSG_STATE_CHANGED = 'المقايسة اتغيرت بعد المعاينة. ما اتنفذش حاجة — اعمل معاينة جديدة.';
    public const MSG_RESULT_DIFFERS = 'نتيجة التنفيذ طلعت مختلفة عن المعاينة. ما اتنفذش حاجة — اعمل معاينة جديدة.';
    public const MSG_LOCKED_LINE = 'مرفوض: التنفيذ كان هيغيّر سطر مقفول بالاعتماد (approved_locked). ما اتنفذش حاجة.';
    public const MSG_NEED_ACK = 'علّم إنك راجعت الفرق قبل التأكيد.';
    public const MSG_MISSING = 'أمر العمل مش موجود.';

    /** the button names shown on the preview page (spec §2) */
    public const ACTION_LABELS = [
        'trench.calculate'         => 'احسب المقايسة بقواعد العقد',
        'trench.save'              => 'حفظ تعديلات فريم الحفريات',
        'trench.include'           => 'إدخال / إخراج مقطع من الحساب',
        'trench.surface-choice'    => 'اختيار علامات الرسم أو الجدول لسطح «راجع»',
        'trench.box'               => 'إضافة / تعديل / أرشفة مربع لحام',
        'drawing-counts.save'      => 'حفظ أعداد الكروكي وتطبيق قواعد D-02..D-07',
        'auto-prepare'             => 'التجهيز التلقائي للمقايسة',
        'suggestions.apply'        => 'تطبيق المقترحات الذكية',
        'scenario.apply'           => 'بناء المقايسة بقالب السيناريو',
        'quantities.sync-boq'      => 'ترحيل نموذج حساب الكميات إلى بيان الأعمال',
        'boq.reprice'              => 'إعادة تسعير المقايسة',
        'meta.update'              => 'تحديث بيانات الأمر (وإعادة التسعير لو العقد أو السنة اتغيروا)',
        'site-questions.accept'    => 'قبول الإجابات المقترحة لأسئلة الموقع',
        'site-questions.bulk-no'   => 'تسجيل «لا» لأسئلة الموقع',
        'site-questions.answer'    => 'إجابة سؤال موقع',
        'ocr-to-trench'            => 'نقل أطوال الكروكي إلى جدول الحفريات',
        'boq.add'                  => 'إضافة بند',
        'boq.update'               => 'تعديل بند',
        'boq.delete'               => 'حذف (أرشفة) بند',
        'boq.quick-review'         => 'تأكيد سريع بكمية جديدة',
        'discrepancies.apply-calc' => 'اعتماد كمية الحصر',
        'drawing.propose'          => 'إضافة مقترح من قارئ الرسم',
        'extras.save'              => 'إضافة بنود التمديد / الحفر الأفقي',
        'lab-tests.save'           => 'إضافة بنود شهادة المختبر',
        'boq.count-again'          => 'رجوع سطر للإجمالي (+)',
    ];

    // consultant_name (migration 034): a save that changes only «الاستشاري» is a change, not «مفيش أي حقل اتغير»
    private const HEADER_FIELDS = ['wo_number', 'wo_type', 'contract_no', 'price_year', 'price_list_ref', 'location', 'project_name', 'consultant_name', 'station_no',
        'region', 'office_name', 'delivery_date', 'department', 'status', 'version_no', 'contractor_total', 'consultant_total', 'vat_rate',
        'deduction_amount', 'lv_allowance_m', 'deleted_at'];
    private const HEADER_MONEY = ['contractor_total', 'consultant_total', 'deduction_amount'];
    /** compared fields of a BOQ line — ids, timestamps, derived_from, verified_* and rule_version are left out (spec §3-2) */
    private const ROW_FIELDS = ['contract_item_id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price',
        'contractor_line_total', 'consultant_line_total', 'source', 'price_source', 'confidence_tier', 'verification_state', 'source_ref', 'notes',
        'excluded_from_total']; // migration 072 (decision D4): a line taken out of / counted back in the totals is a change
    private const ROW_QTY = ['quantity'];
    private const ROW_MONEY = ['contractor_unit_price', 'consultant_unit_price', 'contractor_line_total', 'consultant_line_total'];
    private const TRENCH_FIELDS = ['street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'protected_width', 'use_paver', 'tile_width',
        'tile_type', 'notes', 'source_ref', 'confidence_tier', 'mv_size', 'lv_size', 'calc_excluded', 'from_ref', 'to_ref', 'curbs',
        'paver_source']; // batch 35 (migration 090): the employee's «فرادة = نعم» on a row whose paver is already 1 changes only this
    private const TRENCH_NUM = ['length_m', 'protected_width', 'tile_width'];
    /** per-order row counts of the input tables an engine can also write (codex review §2-7: wider than the BOQ) */
    private const OTHER_TABLES = ['wo_materials', 'wo_qty_calc_rows'];

    public function __construct(private readonly PDO $pdo, private readonly AuditLogger $audit)
    {
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Snapshot / hash / diff
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * The order as the preview compares it: header, active BOQ lines (by id), trench rows (by id), drawing counts, site
     * answers and the row counts of the input tables. Read only.
     *
     * @return array{header: ?array<string, ?string>, rows: array<int, array<string, ?string>>, trench: array<int, array<string, ?string>>, counts: ?array<string, ?string>, answers: array<string, array<string, ?string>>, other: array<string, int>}
     */
    public function snapshot(int $woId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id LIMIT 1');
        $st->execute([':id' => $woId]);
        $h = $st->fetch(PDO::FETCH_ASSOC);
        $header = null;
        if (is_array($h)) {
            $header = [];
            foreach (self::HEADER_FIELDS as $f) {
                if (array_key_exists($f, $h)) {
                    $header[$f] = in_array($f, self::HEADER_MONEY, true) ? self::num($h[$f], 2) : self::str($h[$f]);
                }
            }
        }

        $rows = [];
        $st = $this->pdo->prepare('SELECT * FROM wo_boq_items WHERE work_order_id = :id ORDER BY id');
        $st->execute([':id' => $woId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['id']] = self::normRow($r);
        }

        $trench = [];
        $st = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id');
        $st->execute([':id' => $woId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $t = [];
            foreach (self::TRENCH_FIELDS as $f) {
                if (array_key_exists($f, $r)) {
                    $t[$f] = in_array($f, self::TRENCH_NUM, true) ? self::num($r[$f], 3) : self::str($r[$f]);
                }
            }
            $trench[(int)$r['id']] = $t;
        }

        $st = $this->pdo->prepare('SELECT * FROM wo_drawing_counts WHERE work_order_id = :id LIMIT 1');
        $st->execute([':id' => $woId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        $counts = null;
        if (is_array($c)) {
            unset($c['id'], $c['work_order_id'], $c['updated_at']);
            $counts = array_map(static fn($v): ?string => self::str($v), $c);
            ksort($counts);
        }

        $answers = [];
        $st = $this->pdo->prepare('SELECT question_key, item_code, answer, quantity FROM wo_site_answers WHERE work_order_id = :id ORDER BY question_key');
        $st->execute([':id' => $woId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $answers[(string)$a['question_key']] = ['item_code' => self::str($a['item_code']), 'answer' => self::str($a['answer']), 'quantity' => self::num($a['quantity'], 3)];
        }

        $other = [];
        foreach (self::OTHER_TABLES as $t) {
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM {$t} WHERE work_order_id = :id");
            $st->execute([':id' => $woId]);
            $other[$t] = (int)$st->fetchColumn();
        }

        // b21: the joint boxes «مربع اللحام» (wo_trench_boxes, migration 074) are an input of the trench engine — a box
        // added / edited / archived from the frame is a change even when no BOQ line moves (none before 074: [])
        $boxes = [];
        try {
            $st = $this->pdo->prepare('SELECT * FROM wo_trench_boxes WHERE work_order_id = :id ORDER BY id');
            $st->execute([':id' => $woId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $boxes[(int)$b['id']] = [
                    'street_layer' => self::str($b['street_layer'] ?? null), 'soil_type' => self::str($b['soil_type'] ?? null), 'box_type' => self::str($b['box_type'] ?? null),
                    'width_m' => self::num($b['width_m'] ?? null, 2), 'length_m' => self::num($b['length_m'] ?? null, 2),
                    'paved_width' => self::num($b['paved_width'] ?? null, 2), 'paved_length' => self::num($b['paved_length'] ?? null, 2),
                    'source_ref' => self::str($b['source_ref'] ?? null), 'notes' => self::str($b['notes'] ?? null),
                ];
            }
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1146) { // table does not exist (before migration 074)
                throw $e;
            }
        }

        return ['header' => $header, 'rows' => $rows, 'trench' => $trench, 'counts' => $counts, 'answers' => $answers, 'other' => $other, 'boxes' => $boxes];
    }

    /** sha256 of the order header + its BOQ lines (no timestamps) — «the state the preview was made on» */
    public static function stateHash(array $snap): string
    {
        return hash('sha256', (string)json_encode(['header' => $snap['header'], 'rows' => $snap['rows']], JSON_UNESCAPED_UNICODE));
    }

    /**
     * The change between two snapshots: lines added / archived / changed, grouped by item code, totals before → after,
     * the other changes (trench rows, drawing counts, site answers, header fields, input tables) and the flags.
     *
     * @return array<string, mixed>
     */
    public static function diff(array $before, array $after): array
    {
        $bRows = $before['rows'];
        $aRows = $after['rows'];
        $removed = [];
        $added = [];
        $changed = [];
        foreach ($bRows as $id => $r) {
            if (!isset($aRows[$id])) {
                $removed[$id] = $r;
            } elseif ($aRows[$id] !== $r) {
                $changed[$id] = ['before' => $r, 'after' => $aRows[$id]];
            }
        }
        foreach ($aRows as $id => $r) {
            if (!isset($bRows[$id])) {
                $added[$id] = $r;
            }
        }

        // grouped by code (an archived line + a new line of the same code = «the quantity changes», 2,604 → 10,588)
        $touched = [];
        foreach ([$removed, $added] as $set) {
            foreach ($set as $r) {
                $touched[self::codeKey($r)] = true;
            }
        }
        foreach ($changed as $c) {
            $touched[self::codeKey($c['before'])] = true;
            $touched[self::codeKey($c['after'])] = true;
        }
        $byCode = [];
        $human = false;
        $locked = false;
        $regenerated = 0;
        foreach (array_keys($touched) as $code) {
            $code = (string)$code; // a numeric code is an int array key
            $bOf = array_filter($bRows, static fn(array $r): bool => self::codeKey($r) === $code);
            $aOf = array_filter($aRows, static fn(array $r): bool => self::codeKey($r) === $code);
            $bSig = self::contentSet($bOf);
            $aSig = self::contentSet($aOf);
            $codeHuman = false;
            $codeLocked = false;
            $inPlace = false; // a line edited in place (same id) is always a change — engines regenerate with new ids
            foreach ($bOf as $id => $r) {
                if (isset($changed[$id])) {
                    $inPlace = true;
                }
            }
            foreach ($bOf as $id => $r) {
                $gone = isset($removed[$id]);
                $edited = isset($changed[$id]);
                if (!$gone && !$edited) {
                    continue;
                }
                if (($r['verification_state'] ?? '') === 'approved_locked') {
                    $codeLocked = true;
                }
                if (TrenchCalcEngine::isHumanDecidedBoqRow($r)) {
                    $codeHuman = true;
                }
            }
            if ($bSig === $aSig && !$codeLocked && !$inPlace) {
                $regenerated++; // archived and written again with the same content (new ids): no effective change
                continue;
            }
            $codeHuman = $codeHuman && ($bSig !== $aSig || $inPlace);
            $human = $human || $codeHuman;
            $locked = $locked || $codeLocked;
            $bQty = self::sum($bOf, 'quantity');
            $aQty = self::sum($aOf, 'quantity');
            $bTot = self::sum($bOf, 'contractor_line_total');
            $aTot = self::sum($aOf, 'contractor_line_total');
            $bPrice = self::onePrice($bOf);
            $aPrice = self::onePrice($aOf);
            $kind = $bOf === [] ? 'add' : ($aOf === [] ? 'archive' : (abs($bQty - $aQty) >= 0.0005 ? 'qty' : ($bPrice !== $aPrice ? 'price' : 'other')));
            $sample = $aOf !== [] ? reset($aOf) : reset($bOf);
            $byCode[] = [
                'item_code'    => (string)($sample['item_code'] ?? $code),
                'description'  => (string)($sample['description'] ?? ''),
                'unit'         => (string)($sample['unit'] ?? ''),
                'kind'         => $kind,
                'qty_before'   => $bQty,
                'qty_after'    => $aQty,
                'price_before' => $bPrice,
                'price_after'  => $aPrice,
                'total_before' => $bTot,
                'total_after'  => $aTot,
                'rows_before'  => count($bOf),
                'rows_after'   => count($aOf),
                'sources'      => implode('، ', array_values(array_unique(array_filter(array_map(static fn(array $r): string => (string)($r['source'] ?? ''), $aOf !== [] ? $aOf : $bOf))))),
                'human'        => $codeHuman,
                'locked'       => $codeLocked,
            ];
        }
        usort($byCode, static fn(array $x, array $y): int => [abs($y['total_after'] - $y['total_before']), $x['item_code']] <=> [abs($x['total_after'] - $x['total_before']), $y['item_code']]);

        $bh = $before['header'] ?? [];
        $ah = $after['header'] ?? [];
        $totals = [];
        foreach (['contractor_total', 'consultant_total'] as $f) {
            $b = (float)($bh[$f] ?? 0);
            $a = (float)($ah[$f] ?? 0);
            $totals[$f] = ['before' => $b, 'after' => $a, 'delta' => round($a - $b, 2), 'pct' => abs($b) >= 0.005 ? round(($a - $b) / $b * 100, 2) : null];
        }
        $dC = abs($totals['contractor_total']['delta']);
        // owner 2026-12-09: an order with no BOQ total yet (before = 0, its first build) gets no red banner — the
        // preview and the confirmation stay; any order that already has a total keeps the ق-3 thresholds
        $big = abs($totals['contractor_total']['before']) >= 0.005 && $dC >= 0.005
            && ($dC >= self::BIG_ABS || $dC >= self::BIG_PCT * abs($totals['contractor_total']['before']));

        $headerChanges = [];
        foreach ($ah + $bh as $f => $_) {
            if (in_array($f, ['contractor_total', 'consultant_total'], true)) {
                continue;
            }
            if (($bh[$f] ?? null) !== ($ah[$f] ?? null)) {
                $headerChanges[$f] = ['before' => $bh[$f] ?? null, 'after' => $ah[$f] ?? null];
            }
        }

        $trench = self::trenchDiff($before['trench'], $after['trench']);
        $counts = [];
        foreach ((array)($after['counts'] ?? []) + (array)($before['counts'] ?? []) as $f => $_) {
            $b = $before['counts'][$f] ?? null;
            $a = $after['counts'][$f] ?? null;
            if ($b !== $a) {
                $counts[$f] = ['before' => $b, 'after' => $a];
            }
        }
        $answers = [];
        foreach ($after['answers'] + $before['answers'] as $k => $_) {
            $b = $before['answers'][$k] ?? null;
            $a = $after['answers'][$k] ?? null;
            if ($b !== $a) {
                $answers[$k] = ['before' => $b, 'after' => $a];
            }
        }
        $other = [];
        foreach ($after['other'] + $before['other'] as $t => $_) {
            if (($before['other'][$t] ?? 0) !== ($after['other'][$t] ?? 0)) {
                $other[$t] = ['before' => $before['other'][$t] ?? 0, 'after' => $after['other'][$t] ?? 0];
            }
        }
        // b21: the joint boxes (count before → after when any box changed)
        $bBoxes = (array)($before['boxes'] ?? []);
        $aBoxes = (array)($after['boxes'] ?? []);
        $boxes = $bBoxes !== $aBoxes ? ['before' => count($bBoxes), 'after' => count($aBoxes)] : [];
        $sideChanged = $trench['changed_any'] || $counts !== [] || $answers !== [] || $headerChanges !== [] || $other !== [] || $boxes !== [];
        $boqChanged = $byCode !== [] || abs($totals['contractor_total']['delta']) >= 0.005 || abs($totals['consultant_total']['delta']) >= 0.005;

        return [
            'by_code'     => $byCode,
            'regenerated' => $regenerated,
            'removed'     => array_keys($removed),
            'added'       => array_values($added),
            'changed'     => $changed,
            'totals'      => $totals,
            'header'      => $headerChanges,
            'trench'      => $trench,
            'counts'      => $counts,
            'answers'     => $answers,
            'other'       => $other,
            'boxes'       => $boxes,
            'big'         => $big,
            'human'       => $human,
            'locked'      => $locked,
            'boq_changed' => $boqChanged,
            'noop'        => !$boqChanged && !$sideChanged,
        ];
    }

    /**
     * sha256 of the canonical change: archived lines by id, new lines WITHOUT id (code, quantity 3 dp, prices 2 dp,
     * source, source_ref, verification_state …), changed lines by id, the totals after and the other changes. Ids of
     * new rows (AUTO_INCREMENT, burnt by every preview) never enter it.
     */
    public static function diffHash(array $diff): string
    {
        $removed = $diff['removed'];
        sort($removed);
        $added = array_map(static fn(array $r): string => (string)json_encode($r, JSON_UNESCAPED_UNICODE), $diff['added']);
        sort($added);
        $changed = array_map(static fn(array $c): array => $c['after'], $diff['changed']);
        ksort($changed);
        $canon = [
            'removed' => $removed,
            'added'   => $added,
            'changed' => $changed,
            'totals'  => [$diff['totals']['contractor_total']['after'], $diff['totals']['consultant_total']['after']],
            'header'  => $diff['header'],
            'trench'  => $diff['trench']['canon'],
            'counts'  => $diff['counts'],
            'answers' => $diff['answers'],
            'other'   => $diff['other'],
            'boxes'   => $diff['boxes'] ?? [],
        ];
        return hash('sha256', (string)json_encode($canon, JSON_UNESCAPED_UNICODE));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Preview / confirm
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * The inputs of an action as posted (control fields removed).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function paramsOf(array $post): array
    {
        foreach (self::CONTROL_FIELDS as $f) {
            unset($post[$f]);
        }
        return $post;
    }

    /**
     * Shadow run (spec §3-2 preview). Exceptions of $run propagate (after the rollback) so the route keeps its own
     * messages. Returns status 'refused' (approved / deleted / missing order, or a run that would touch an
     * approved_locked line), 'noop' (nothing would change: no token) or 'ready' (token stored).
     *
     * @param array<string, mixed> $params the posted inputs (paramsOf)
     * @param callable():mixed $run the very code of the button
     * @param (callable():mixed)|null $projection display only, run after $run inside the same shadow (A15)
     * @return array{status: string, message?: string, diff?: array<string, mixed>, token?: string, projection?: ?array<string, mixed>, result?: mixed}
     */
    public function preview(int $woId, string $actionKey, string $route, array $params, callable $run, int $userId, string $role,
        string $back, ?callable $projection = null, string $lockMessage = TrenchCalcEngine::APPROVED_LOCK_MESSAGE): array
    {
        if ($this->pdo->inTransaction()) {
            throw new BoqGuardException('BoqChangeGuard::preview must be the outermost transaction.');
        }
        $this->pdo->beginTransaction();
        $result = null;
        $projSnap = null;
        try {
            $refusal = $this->lockOrder($woId, $lockMessage);
            if ($refusal !== null) {
                $this->pdo->rollBack();
                return ['status' => 'refused', 'message' => $refusal];
            }
            $before = $this->snapshot($woId);
            $result = $run();
            $this->assertStillInShadow($actionKey);
            $after = $this->snapshot($woId);
            if ($projection !== null) {
                try {
                    $projection();
                    $this->assertStillInShadow($actionKey);
                    $projSnap = $this->snapshot($woId);
                } catch (Throwable $e) {
                    // reviewer M1 (2026-12-09): only a broken guard (the shadow transaction ended from inside) stops the
                    // preview; any other failure of the display-only projection (e.g. V-35 InvalidArgumentException,
                    // a LogicException subclass) is simply not shown
                    if (!$this->pdo->inTransaction()) {
                        throw $e;
                    }
                    error_log('MI PRO guard projection ' . $actionKey . ' #' . $woId . ' (not shown): ' . $e::class . ': ' . $e->getMessage());
                    $projSnap = null;
                }
            }
            $this->pdo->rollBack();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        // the rollback must have restored the order exactly (a write outside the transaction is never accepted)
        if (self::stateHash($this->snapshot($woId)) !== self::stateHash($before)) {
            error_log('MI PRO BoqChangeGuard: order ' . $woId . ' changed by the preview of ' . $actionKey . ' after the rollback');
            throw new BoqGuardException('المعاينة لقت تغيير ما اترجعش مع التراجع. ما تأكدش، وبلّغ مسؤول النظام (التفاصيل في سجل الأخطاء).');
        }

        $diff = self::diff($before, $after);
        $proj = $projSnap !== null ? self::diff($before, $projSnap) : null;
        if ($diff['locked']) {
            $this->audit->log($woId, self::EVENT_VIOLATION, $userId, $role, ['state_hash' => self::stateHash($before)],
                ['action_key' => $actionKey, 'codes' => array_column(array_filter($diff['by_code'], static fn(array $c): bool => $c['locked']), 'item_code'), 'stage' => 'preview'],
                self::MSG_LOCKED_LINE);
            return ['status' => 'refused', 'message' => self::MSG_LOCKED_LINE, 'diff' => $diff];
        }
        if ($diff['noop']) {
            return ['status' => 'noop', 'diff' => $diff, 'projection' => $proj, 'result' => $result];
        }

        $token = bin2hex(random_bytes(16));
        $store = $this->purged();
        $store[$token] = [
            'user_id'     => $userId,
            'session_id'  => session_id(),
            'action_key'  => $actionKey,
            'route'       => $route,
            'scope'       => $woId,
            'params'      => $params,
            'params_hash' => self::paramsHash($params),
            'before_hash' => self::stateHash($before),
            'diff_hash'   => self::diffHash($diff),
            'diff'        => $diff,
            'projection'  => $proj,
            'back'        => $back,
            'created_at'  => time(),
        ];
        while (count($store) > self::MAX_TOKENS) {
            array_shift($store); // the oldest preview goes
        }
        $_SESSION[self::SESSION_KEY] = $store;
        return ['status' => 'ready', 'diff' => $diff, 'token' => $token, 'projection' => $proj, 'result' => $result];
    }

    /**
     * The stored preview of $token when it is usable by this user / session on this route (else null). Read only.
     *
     * @return array<string, mixed>|null
     */
    public function entry(string $token, string $route, int $userId): ?array
    {
        $e = $this->purged()[$token] ?? null;
        if (!is_array($e) || (int)$e['user_id'] !== $userId || (string)$e['session_id'] !== session_id() || (string)$e['route'] !== $route) {
            return null;
        }
        return $e;
    }

    /**
     * The confirmation POST runs with the inputs STORED at preview time (spec §3-3): called once before routing, it
     * returns $post with the stored inputs (+ the control fields as posted) when $post carries a usable token for this
     * route, else $post unchanged (the confirmation then refuses).
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function confirmInput(string $route, int $userId, array $post): array
    {
        $token = (string)($post[self::TOKEN_FIELD] ?? '');
        $e = $token !== '' ? $this->entry($token, $route, $userId) : null;
        if ($e === null) {
            return $post;
        }
        $control = array_intersect_key($post, array_flip(self::CONTROL_FIELDS));
        return $control + $e['params'];
    }

    /**
     * The real run (spec §3-2 confirm). Returns status 'ok' (committed, result of $run), 'needs_ack' (a banner was not
     * acknowledged: token kept, the preview is shown again) or 'refused' (nothing written, audited). Exceptions of $run
     * propagate after the rollback.
     *
     * @param array<string, mixed> $post the request's POST (acknowledgements, inputs)
     * @return array{status: string, message?: string, result?: mixed, diff?: array<string, mixed>, entry?: array<string, mixed>, token?: string}
     */
    public function confirm(string $token, int $woId, string $actionKey, string $route, callable $run, int $userId, string $role, array $post,
        string $lockMessage = TrenchCalcEngine::APPROVED_LOCK_MESSAGE): array
    {
        $store = $this->purged();
        $e = $store[$token] ?? null;
        if (!is_array($e)) {
            return $this->refuse($woId, $userId, $role, $actionKey, self::MSG_EXPIRED, 'token');
        }
        if ((int)$e['user_id'] !== $userId || (string)$e['session_id'] !== session_id() || (string)$e['action_key'] !== $actionKey
            || (string)$e['route'] !== $route || (int)$e['scope'] !== $woId || !hash_equals((string)$e['params_hash'], self::paramsHash(self::paramsOf($post)))) {
            unset($store[$token]);
            $_SESSION[self::SESSION_KEY] = $store;
            return $this->refuse($woId, $userId, $role, $actionKey, self::MSG_MISMATCH, 'binding');
        }
        if ((!empty($e['diff']['big']) && (string)($post[self::ACK_BIG] ?? '') !== '1')
            || (!empty($e['diff']['human']) && (string)($post[self::ACK_HUMAN] ?? '') !== '1')) {
            return ['status' => 'needs_ack', 'message' => self::MSG_NEED_ACK, 'entry' => $e, 'token' => $token];
        }
        unset($store[$token]); // one use: gone as soon as the attempt starts, whatever its outcome
        $_SESSION[self::SESSION_KEY] = $store;

        if ($this->pdo->inTransaction()) {
            throw new BoqGuardException('BoqChangeGuard::confirm must be the outermost transaction.');
        }
        $this->pdo->beginTransaction();
        try {
            $refusal = $this->lockOrder($woId, $lockMessage);
            if ($refusal !== null) {
                $this->pdo->rollBack();
                return $this->refuse($woId, $userId, $role, $actionKey, $refusal, 'locked');
            }
            $before = $this->snapshot($woId);
            if (!hash_equals((string)$e['before_hash'], self::stateHash($before))) {
                $this->pdo->rollBack();
                return $this->refuse($woId, $userId, $role, $actionKey, self::MSG_STATE_CHANGED, 'state');
            }
            $result = $run();
            $this->assertStillInShadow($actionKey);
            $after = $this->snapshot($woId);
            $diff = self::diff($before, $after);
            if ($diff['locked']) {
                $this->pdo->rollBack();
                $this->audit->log($woId, self::EVENT_VIOLATION, $userId, $role, ['state_hash' => (string)$e['before_hash']],
                    ['action_key' => $actionKey, 'codes' => array_column(array_filter($diff['by_code'], static fn(array $c): bool => $c['locked']), 'item_code'), 'stage' => 'confirm'],
                    self::MSG_LOCKED_LINE);
                return ['status' => 'refused', 'message' => self::MSG_LOCKED_LINE];
            }
            if (!hash_equals((string)$e['diff_hash'], self::diffHash($diff))) {
                $this->pdo->rollBack();
                return $this->refuse($woId, $userId, $role, $actionKey, self::MSG_RESULT_DIFFERS, 'result');
            }
            $this->audit->log($woId, self::EVENT_CONFIRMED, $userId, $role,
                ['contractor_total' => $diff['totals']['contractor_total']['before'], 'consultant_total' => $diff['totals']['consultant_total']['before'], 'state_hash' => (string)$e['before_hash']],
                ['contractor_total' => $diff['totals']['contractor_total']['after'], 'consultant_total' => $diff['totals']['consultant_total']['after'],
                    'by_code' => array_map(static fn(array $c): array => [$c['item_code'], $c['kind'], $c['qty_before'], $c['qty_after']], array_slice($diff['by_code'], 0, 60)),
                    'action_key' => $actionKey, 'previewed_at' => date('Y-m-d H:i:s', (int)$e['created_at']), 'diff_hash' => (string)$e['diff_hash']],
                'تأكيد بعد معاينة: ' . (self::ACTION_LABELS[$actionKey] ?? $actionKey));
            $this->pdo->commit();
            return ['status' => 'ok', 'result' => $result, 'diff' => $diff];
        } catch (Throwable $ex) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $ex;
        }
    }

    /** the Arabic one-line summary of a change (flash after a confirmation, the JSON preview of a quick review) */
    public static function summaryLine(array $diff): string
    {
        $t = $diff['totals']['contractor_total'];
        $s = $diff['totals']['consultant_total'];
        return 'إجمالي المقاول ' . number_format($t['before'], 2) . ' ← ' . number_format($t['after'], 2)
            . ' (' . ($t['delta'] >= 0 ? '+' : '') . number_format($t['delta'], 2) . ')، والاستشاري ' . number_format($s['before'], 2) . ' ← ' . number_format($s['after'], 2)
            . '، و' . count($diff['by_code']) . ' بند متغير.';
    }

    // ---------------------------------------------------------------------------------------------------------------
    // internals
    // ---------------------------------------------------------------------------------------------------------------

    /** inside the guard's transaction: order row FOR UPDATE; refusal text when missing / approved / deleted */
    private function lockOrder(int $woId, string $lockMessage): ?string
    {
        $st = $this->pdo->prepare('SELECT status, deleted_at FROM work_orders WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $woId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($o)) {
            return self::MSG_MISSING;
        }
        if ((string)$o['status'] === 'approved' || $o['deleted_at'] !== null) {
            return $lockMessage;
        }
        return null;
    }

    private function assertStillInShadow(string $actionKey): void
    {
        if (!$this->pdo->inTransaction()) {
            error_log('MI PRO BoqChangeGuard: the run of ' . $actionKey . ' ended the guard transaction (an inner commit / rollback)');
            throw new BoqGuardException('التنفيذ قفل معاملة الحماية من جوه، فالمعاينة مش مضمونة. بلّغ مسؤول النظام (التفاصيل في سجل الأخطاء).');
        }
    }

    /** @return array{status: string, message: string} */
    private function refuse(int $woId, int $userId, string $role, string $actionKey, string $message, string $why): array
    {
        // after the rollback, on purpose: a refused confirmation is part of the audit trail (codex review §2-4)
        $this->audit->log($woId > 0 ? $woId : null, self::EVENT_REFUSED, $userId, $role, null, ['action_key' => $actionKey, 'why' => $why], $message);
        return ['status' => 'refused', 'message' => $message];
    }

    /** @return array<string, array<string, mixed>> the session store without expired previews */
    private function purged(): array
    {
        $store = isset($_SESSION[self::SESSION_KEY]) && is_array($_SESSION[self::SESSION_KEY]) ? $_SESSION[self::SESSION_KEY] : [];
        $now = time();
        foreach ($store as $k => $e) {
            if (!is_array($e) || $now - (int)($e['created_at'] ?? 0) > self::TTL) {
                unset($store[$k]);
            }
        }
        return $store;
    }

    private static function paramsHash(array $params): string
    {
        return hash('sha256', (string)json_encode(self::ksortDeep($params), JSON_UNESCAPED_UNICODE));
    }

    private static function ksortDeep(array $a): array
    {
        ksort($a);
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = self::ksortDeep($v);
            }
        }
        return $a;
    }

    /** @return array<string, ?string> */
    private static function normRow(array $r): array
    {
        $o = [];
        foreach (self::ROW_FIELDS as $f) {
            if (!array_key_exists($f, $r)) {
                continue;
            }
            $o[$f] = in_array($f, self::ROW_QTY, true) ? self::num($r[$f], 3) : (in_array($f, self::ROW_MONEY, true) ? self::num($r[$f], 2) : self::str($r[$f]));
        }
        return $o;
    }

    private static function num(mixed $v, int $dp): ?string
    {
        return $v === null ? null : number_format((float)$v, $dp, '.', '');
    }

    private static function str(mixed $v): ?string
    {
        return $v === null ? null : (string)$v;
    }

    private static function codeKey(array $r): string
    {
        return BoqRepository::normCode((string)($r['item_code'] ?? ''));
    }

    /**
     * content of a set of lines without ids (sorted) — equal sets = no effective change for lines the engine archived
     * and wrote again. The review-inheritance marker («[المراجعة منقولة من الصف #3355 …]», BoqRepository::carryReview)
     * and the calculation text of generated ('rules') lines are left out. A line edited in place (same id) is always a
     * change (see diff()).
     */
    private static function contentSet(array $rows): array
    {
        $o = array_map(static function (array $r): string {
            if (($r['source'] ?? '') === 'rules') {
                unset($r['notes']); // the engine's calculation text (shortened to fit the review marker); its inputs are compared as trench rows
            } elseif (isset($r['notes'])) {
                $r['notes'] = trim((string)preg_replace('/\s*\[المراجعة منقولة من الصف #\d+[^\]]*\]/u', '', (string)$r['notes']));
            }
            return (string)json_encode($r, JSON_UNESCAPED_UNICODE);
        }, array_values($rows));
        sort($o);
        return $o;
    }

    private static function sum(array $rows, string $f): float
    {
        return round(array_sum(array_map(static fn(array $r): float => (float)($r[$f] ?? 0), $rows)), 3);
    }

    /** the contractor unit price of a set of lines (null when none, «mixed» when they differ) */
    private static function onePrice(array $rows): ?string
    {
        $p = array_values(array_unique(array_map(static fn(array $r): string => (string)($r['contractor_unit_price'] ?? ''), $rows)));
        return $p === [] ? null : (count($p) === 1 ? $p[0] : 'mixed');
    }

    /** @return array<string, mixed> */
    private static function trenchDiff(array $before, array $after): array
    {
        $removed = array_values(array_diff(array_keys($before), array_keys($after)));
        $addedRows = array_values(array_diff_key($after, $before));
        $changedIds = [];
        foreach ($before as $id => $r) {
            if (isset($after[$id]) && $after[$id] !== $r) {
                $changedIds[$id] = $after[$id];
            }
        }
        $layers = static function (array $rows): array {
            $o = [];
            foreach ($rows as $r) {
                $k = (string)($r['street_layer'] ?? '') . ((string)($r['calc_excluded'] ?? '0') === '1' ? ' (برّه الحساب)' : '');
                $o[$k] = ['count' => ($o[$k]['count'] ?? 0) + 1, 'length' => round(($o[$k]['length'] ?? 0.0) + (float)($r['length_m'] ?? 0), 3)];
            }
            ksort($o);
            return $o;
        };
        $lb = $layers($before);
        $la = $layers($after);
        $byLayer = [];
        foreach ($la + $lb as $k => $_) {
            if (($lb[$k] ?? null) !== ($la[$k] ?? null)) {
                $byLayer[$k] = ['before' => $lb[$k] ?? ['count' => 0, 'length' => 0.0], 'after' => $la[$k] ?? ['count' => 0, 'length' => 0.0]];
            }
        }
        $addedSig = array_map(static fn(array $r): string => (string)json_encode($r, JSON_UNESCAPED_UNICODE), $addedRows);
        sort($addedSig);
        ksort($changedIds);
        sort($removed);
        return [
            'added'       => count($addedRows),
            'removed'     => count($removed),
            'changed'     => count($changedIds),
            'by_layer'    => $byLayer,
            'changed_any' => $addedRows !== [] || $removed !== [] || $changedIds !== [],
            'canon'       => ['removed' => $removed, 'added' => $addedSig, 'changed' => $changedIds],
        ];
    }
}
