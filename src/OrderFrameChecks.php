<?php
declare(strict_types=1);

namespace MiPro;

use PDO;

/**
 * RN-061 §5: the five automatic review markers shown ON the official output frames (المقايسة / موازنة المواد /
 * الحفريات) — one service for the order screen, the printout and the approval gate (review of track-ui H2 / M1 / M2:
 * no calculation in a template, no hard-coded thresholds or codes in a template).
 *
 * A marker = ['tone' => red|amber|blue, 'code' => RN061-n, 'text', 'scope' => boq|materials|excavation, 'key' => the
 * cell's item_code / material code (always a STRING — numeric codes must never become int array keys, review H1),
 * 'value' => the number shown, 'needs_decision' (amber), 'decision' (the recorded wo_decisions row or null),
 * 'stale_decision' (amber: an earlier decision on this marker whose bound value no longer holds, else null)].
 *   red   = blocks the approval;
 *   amber = a suggestion that needs a recorded decision (POST /orders/{id}/frame-decisions → wo_decisions) — an amber
 *           marker without a decision blocks the approval too. Only a decision recorded THROUGH that route counts (review
 *           of batch 2, H-1: its audit event frame.decision_recorded names the wo_decisions id), and it is bound to the
 *           marker's key and value (M-2): if the value moves more than DECISION_VALUE_TOLERANCE_PCT the marker opens
 *           again;
 *   blue  = needs review (never blocks).
 * A check without its source does not run and says so (`not_run`) — nothing is guessed (CLAUDE.md «لا تخمين»).
 *
 * The service only reads (orders, BOQ lines, trench rows, decisions). Money is never recomputed here: the excavation
 * comparison takes the rows that count (TrenchCalcEngine::calcRows) per voltage on the engine's own linear items (§9-2), line values are the stored line totals.
 */
final class OrderFrameChecks
{
    /** RN-061 §5 check 1: Σ excavation length vs Σ linear excavation BOQ lines — more than 2 % apart → blue. */
    public const EXCAVATION_TOLERANCE_PCT = 2.0;

    /** RN-061 §5 check 2: executed cable (reader EXEC) ≠ the BOQ cable line → blue («≠»: only a rounding margin, metres). */
    public const CABLE_TOLERANCE_M = 0.01;

    /** RN-061 §5 check 3: implied milling / asphalt width (area ÷ asphalt excavation length) above this (m) → amber. */
    public const MAX_IMPLIED_WIDTH_M = 3.0;

    /**
     * The code groups of the five checks — ONE definition (RN-061 §5).
     *  - excavation_lv / excavation_mv: the linear excavation items the engine bills per metre (TrenchCalcEngine::accumulate
     *    §9-2: LV 301010101–108, MV 301010201–216); excavation_asphalt = the asphalt-surface ones of them (§9-2 surface
     *    group «asphalt»), the length the milling / re-asphalt area is spread over (check 3).
     *  - milling: RN-061 §5 check 3 «306010004 / 306010001» — exactly these two (review M2: never the other two milling codes of the 3060100xx family).
     *  - cable_material / cable_boq: RN-061 §5 check 2 «EXEC 8114004 vs 304010202» (= SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP).
     */
    public const CODE_GROUPS = [
        'excavation_lv'      => ['301010101', '301010102', '301010103', '301010104', '301010107', '301010108'],
        'excavation_mv'      => ['301010201', '301010202', '301010203', '301010204', '301010205', '301010206', '301010207', '301010208',
                                 '301010213', '301010214', '301010215', '301010216'],
        'excavation_asphalt' => ['301010107', '301010108', '301010213', '301010214', '301010215', '301010216'],
        'milling'            => ['306010004', '306010001'],
        'cable_material'     => '8114004',
    ];

    /** Earth street layer (TrenchCalcEngine::STREET_LAYERS) — check 3 «كل صفوف الحفر ترابي». */
    public const EARTH_LAYER = 'ترابي';

    /** Codes of the markers (wo_decisions.rule_code of an amber decision; never a rules-registry code). */
    public const CODE_EXCAVATION = 'RN061-1';
    /** Check 1 per voltage (owner 2026-12-07, §9-2: a shared LV+MV trench = an LV item AND an MV item). */
    public const CODE_EXCAVATION_LV = 'RN061-1-LV';
    public const CODE_EXCAVATION_MV = 'RN061-1-MV';
    public const CODE_CABLE = 'RN061-2';
    public const CODE_MILLING_BASIS = 'RN061-3';
    public const CODE_MILLING_WIDTH = 'RN061-3W';
    public const CODE_READY_EMPTY = 'RN061-4';
    public const CODE_HORUS_DIFF = 'RN061-5';

    /** Amber codes that can carry a decision (POST /orders/{id}/frame-decisions). */
    public const DECISION_CODES = [self::CODE_MILLING_BASIS, self::CODE_MILLING_WIDTH];

    /** Prefix of every marker code: the generic POST /orders/{id}/decisions/add refuses it (review of batch 2, H-1). */
    public const CODE_PREFIX = 'RN061-';

    /** The audit event of a frame decision (written only by POST /orders/{id}/frame-decisions): names the decision id. */
    public const DECISION_AUDIT_EVENT = 'frame.decision_recorded';

    /** Review M-2: a decision holds while the marker's value stays within this % of the value it was taken on. */
    public const DECISION_VALUE_TOLERANCE_PCT = 1.0;

    public const SOURCE_SCHEMA = 'horus-asbuilt-review/1';

    /** Short note of a marker inside its frame cell (the full sentence is the frame banner). */
    public const CELL_NOTES = [
        self::CODE_EXCAVATION_LV => 'فرق حفر LV',
        self::CODE_EXCAVATION_MV => 'فرق حفر MV',
        self::CODE_CABLE         => 'المنفّذ ≠ المقايسة',
        self::CODE_MILLING_BASIS => 'كشط/سفلتة من غير أساس حفر',
        self::CODE_MILLING_WIDTH => 'العرض الضمني كبير',
        self::CODE_HORUS_DIFF    => 'فرق مع ملف المراجعة',
    ];

    /** When two markers share one cell, the cell takes the strongest tone. */
    private const TONE_RANK = ['blue' => 1, 'amber' => 2, 'red' => 3];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** The BOQ cable line of check 2 (from the one material → BOQ map). */
    public static function cableBoqCode(): string
    {
        return (string)SmartSuggestionEngine::MATERIAL_TO_BOQ_MAP[self::CODE_GROUPS['cable_material']]['boq_code'];
    }

    /** @return list<string> every linear excavation item code (LV + MV). */
    public static function linearExcavationCodes(): array
    {
        return array_merge(self::CODE_GROUPS['excavation_lv'], self::CODE_GROUPS['excavation_mv']);
    }

    /**
     * Evaluates the five checks of order `$woId`.
     *
     * `$sources` (optional — what is not given and not stored does not run):
     *   'reader_exec' => [material code => executed quantity] — the drawing reader's EXEC (horus-asbuilt-review/1),
     *                    never the SAP net quantity (review H3);
     *   'horus_items' => [item code => quantity | ['qty' => q, 'value' => v]] — the order's lines in HORUS
     *                    (the imported review file / stored HORUS data).
     * No such source is stored in MI PRO today (the review importer keeps the segments only), so checks 2 and 5 report
     * «not run» unless the caller passes them.
     *
     * @param array{reader_exec?: array<string|int, float|int|string>|null, horus_items?: array<string|int, mixed>|null} $sources
     * @return array{markers: list<array<string, mixed>>, not_run: list<array{code:string, text:string}>,
     *               counts: array{red:int, amber:int, amber_open:int, blue:int}, blockers: int, approvable: bool}
     */
    public function evaluate(int $woId, array $sources = []): array
    {
        $out = ['markers' => [], 'not_run' => [], 'counts' => ['red' => 0, 'amber' => 0, 'amber_open' => 0, 'blue' => 0], 'blockers' => 0, 'approvable' => true];
        $o = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $o->execute([':id' => $woId]);
        $order = $o->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) {
            return $out;
        }
        // decision D4 (review M5): a line out of the totals (panel 13a) is in none of the frame checks
        $b = $this->pdo->prepare('SELECT id, item_code, quantity, contractor_line_total FROM wo_boq_items WHERE work_order_id = :id'
            . ((new BoqRepository($this->pdo))->hasExcludedColumn() ? ' AND ' . CalculationEngine::countedSql() : '') . ' ORDER BY id');
        $b->execute([':id' => $woId]);
        $boq = $b->fetchAll(PDO::FETCH_ASSOC);
        $t = $this->pdo->prepare('SELECT * FROM wo_trench_rows WHERE work_order_id = :id ORDER BY id');
        $t->execute([':id' => $woId]);
        $trench = TrenchCalcEngine::calcRows($t->fetchAll(PDO::FETCH_ASSOC)); // migration 015: excluded rows never count
        $decisions = $this->frameDecisions($woId);

        $markers = array_merge(
            self::checkExcavation($order, $boq, $trench, $out['not_run']),
            self::checkCable($boq, $sources['reader_exec'] ?? null, $out['not_run']),
            self::checkMilling($boq, $trench),
            self::checkReadyEmpty($order, $boq),
            self::checkHorusLines($boq, $sources['horus_items'] ?? null, $out['not_run'])
        );
        foreach ($markers as $mk) {
            $mk['needs_decision'] = $mk['tone'] === 'amber';
            $mk['decision'] = null;
            $mk['stale_decision'] = null;
            if ($mk['needs_decision']) {
                // the latest frame decision on this marker (same code AND same key); it holds only on the value it was taken on
                $dec = $decisions[strtoupper($mk['code'])][(string)$mk['key']] ?? null;
                if ($dec !== null && self::valueHolds($dec['bound_value'], $mk['value']) && self::valueHolds($dec['bound_amount'], $mk['amount'])) {
                    $mk['decision'] = $dec;
                } elseif ($dec !== null) {
                    $mk['stale_decision'] = $dec;
                }
            }
            $out['counts'][$mk['tone']]++;
            if ($mk['tone'] === 'red') {
                $out['blockers']++;
            } elseif ($mk['tone'] === 'amber' && $mk['decision'] === null) {
                $out['counts']['amber_open']++;
                $out['blockers']++;
            }
            $out['markers'][] = $mk;
        }
        $out['approvable'] = $out['blockers'] === 0;
        return $out;
    }

    /**
     * The frame decisions of the order that count: wo_decisions rows of a DECISION_CODES code whose audit event
     * frame.decision_recorded (written only by POST /orders/{id}/frame-decisions) names the row id — a row added any
     * other way (the generic decisions/add, a script) is ignored (review H-1). Latest per code and marker key, with the
     * key / value the decision was bound to (review M-2).
     *
     * @return array<string, array<string, array<string, mixed>>> code => key => decision row + bound_key / bound_value
     */
    private function frameDecisions(int $woId): array
    {
        $a = $this->pdo->prepare('SELECT after_json FROM audit_events WHERE work_order_id = :id AND event_type = :ev ORDER BY id');
        $a->execute([':id' => $woId, ':ev' => self::DECISION_AUDIT_EVENT]);
        $bound = [];
        foreach ($a->fetchAll(PDO::FETCH_COLUMN) as $j) {
            $p = json_decode((string)$j, true);
            if (is_array($p) && (int)($p['decision_id'] ?? 0) > 0 && isset($p['code'], $p['key'])) {
                $bound[(int)$p['decision_id']] = $p;
            }
        }
        if ($bound === []) {
            return [];
        }
        $d = $this->pdo->prepare('SELECT d.id, d.rule_code, d.decision_note, d.created_at, u.name AS user_name FROM wo_decisions d LEFT JOIN users u ON u.id = d.user_id WHERE d.work_order_id = :id ORDER BY d.id DESC');
        $d->execute([':id' => $woId]);
        $out = [];
        foreach ($d->fetchAll(PDO::FETCH_ASSOC) as $dr) {
            $code = strtoupper(trim((string)$dr['rule_code']));
            $p = $bound[(int)$dr['id']] ?? null;
            if ($p === null || !in_array($code, self::DECISION_CODES, true) || strtoupper((string)$p['code']) !== $code) {
                continue;
            }
            $key = (string)$p['key'];
            $out[$code][$key] ??= $dr + ['bound_key' => $key, 'bound_value' => isset($p['value']) && $p['value'] !== null ? (float)$p['value'] : null,
                'bound_amount' => isset($p['amount']) && $p['amount'] !== null ? (float)$p['amount'] : null];
        }
        return $out;
    }

    /** Review M-2: the marker value still within DECISION_VALUE_TOLERANCE_PCT of the value the decision was taken on. */
    public static function valueHolds(?float $bound, mixed $current): bool
    {
        if ($bound === null || $current === null) {
            return $bound === null && $current === null;
        }
        $cur = (float)$current;
        if (abs($bound) < 0.000001) {
            return abs($cur) < 0.000001;
        }
        return abs($cur - $bound) <= abs($bound) * self::DECISION_VALUE_TOLERANCE_PCT / 100.0;
    }

    /**
     * The audit payload of a frame decision (POST /orders/{id}/frame-decisions → frame.decision_recorded after_json):
     * the wo_decisions id + the marker's code / key / value it is bound to.
     *
     * @param array<string, mixed> $marker
     * @return array<string, mixed>
     */
    public static function decisionPayload(int $decisionId, array $marker, string $decision, string $reason): array
    {
        return ['decision_id' => $decisionId, 'code' => (string)$marker['code'], 'key' => (string)$marker['key'],
            'value' => $marker['value'] === null ? null : (float)$marker['value'],
            'amount' => ($marker['amount'] ?? null) === null ? null : (float)$marker['amount'], 'tolerance_pct' => self::DECISION_VALUE_TOLERANCE_PCT,
            'decision' => $decision, 'reason' => $reason];
    }

    /**
     * Approval gate (H2): blocked while any red marker or any amber marker without a recorded decision remains.
     *
     * @return array{blocked: bool, message: string, markers: list<array<string, mixed>>}
     */
    public function approvalGate(int $woId): array
    {
        $ev = $this->evaluate($woId);
        $open = array_values(array_filter($ev['markers'], static fn(array $m): bool => $m['tone'] === 'red' || ($m['tone'] === 'amber' && $m['decision'] === null)));
        if ($open === []) {
            return ['blocked' => false, 'message' => '', 'markers' => []];
        }
        $lines = array_map(static fn(array $m): string => ($m['tone'] === 'red' ? '⛔ ' : '⚠ قرار مطلوب: ') . $m['code'] . ' — ' . $m['text'], $open);
        return [
            'blocked'  => true,
            'message'  => 'مُنع الاعتماد: علامات المراجعة على الفريمات (RN-061 §5) لسه مفتوحة — ' . implode(' | ', $lines),
            'markers'  => $open,
        ];
    }

    /**
     * Maps an evaluate() result to the shape the frame templates read as $rn061Markers (order screen + printout) — the
     * templates only show it. A decided amber marker still shows but no longer locks «اعتمد»: has_amber is true only
     * while an amber marker has no holding decision, so has_red || has_amber = approvalGate() blocked.
     * Cells are looked up by the code string (PHP stores a numeric code as an int array key; the lookup is the same).
     *
     * @param array<string, mixed> $evaluation
     * @return array{banners: list<array{tone:string, code:string, text:string}>, boq_cells: array<array-key, array{tone:string, text:string}>,
     *               mat_cells: array<array-key, array{tone:string, text:string}>, has_red: bool, has_amber: bool}
     */
    public static function templateMarkers(array $evaluation): array
    {
        $out = ['banners' => [], 'boq_cells' => [], 'mat_cells' => [], 'has_red' => false, 'has_amber' => false];
        foreach ($evaluation['markers'] ?? [] as $mk) {
            $tone = (string)$mk['tone'];
            $code = (string)$mk['code'];
            $text = (string)$mk['text'];
            $note = self::CELL_NOTES[$code] ?? $code;
            if ($tone === 'red') {
                $out['has_red'] = true;
            } elseif ($tone === 'amber') {
                if (($mk['decision'] ?? null) === null) {
                    $out['has_amber'] = true;
                    $note .= ' — محتاج قرار';
                } else {
                    $text .= ' (القرار مسجّل)';
                    $note .= ' — القرار مسجّل';
                }
            }
            $out['banners'][] = ['tone' => $tone, 'code' => $code, 'text' => $text];

            $key = (string)($mk['key'] ?? '');
            if ($key === '') {
                continue;
            }
            if (($mk['scope'] ?? '') === 'materials') {
                self::addCell($out['mat_cells'], $key, $tone, $note);
                if ($code === self::CODE_CABLE) {
                    self::addCell($out['boq_cells'], self::cableBoqCode(), $tone, $note);
                }
            } else {
                self::addCell($out['boq_cells'], $key, $tone, $note); // boq + excavation markers are keyed on a BOQ code
            }
        }
        return $out;
    }

    /** @param array<array-key, array{tone:string, text:string}> $cells */
    private static function addCell(array &$cells, string $key, string $tone, string $note): void
    {
        if (!isset($cells[$key])) {
            $cells[$key] = ['tone' => $tone, 'text' => $note];
            return;
        }
        if ((self::TONE_RANK[$tone] ?? 0) > (self::TONE_RANK[$cells[$key]['tone']] ?? 0)) {
            $cells[$key]['tone'] = $tone;
        }
        $cells[$key]['text'] .= ' · ' . $note;
    }

    /** Σ quantity of the BOQ lines whose code is in `$codes` (codes compared as strings). */
    private static function sumCodes(array $boq, array $codes): float
    {
        $set = array_flip(array_map('strval', $codes));
        $sum = 0.0;
        foreach ($boq as $r) {
            if (isset($set[trim((string)$r['item_code'])])) {
                $sum += (float)$r['quantity'];
            }
        }
        return round($sum, 3);
    }

    /** @return array<string, array{qty: float, value: float}> code (string) => Σ qty / Σ stored line total */
    private static function byCode(array $boq): array
    {
        $by = [];
        foreach ($boq as $r) {
            $code = trim((string)$r['item_code']);
            if ($code === '' || CalculationEngine::isExcludedFromTotal($r)) {
                continue; // decision D4 (review M5): a line out of the totals is not in the order's quantities
            }
            $by[$code] ??= ['qty' => 0.0, 'value' => 0.0];
            $by[$code]['qty'] = round($by[$code]['qty'] + (float)$r['quantity'], 3);
            $by[$code]['value'] = round($by[$code]['value'] + (float)($r['contractor_line_total'] ?? 0), 2);
        }
        return $by;
    }

    private static function marker(string $tone, string $code, string $text, string $scope, string $key, ?float $value, ?float $amount = null): array
    {
        return ['tone' => $tone, 'code' => $code, 'text' => $text, 'scope' => $scope, 'key' => $key, 'value' => $value, 'amount' => $amount];
    }

    /**
     * Check 1, per voltage (owner 2026-12-07; §9-2: a shared LV+MV trench is billed on an LV item AND an MV item, so one
     * Σ over both would flag every shared trench):
     *   LV: Σ length of the rows that count with LV cables (lv_cables > 0) vs Σ the LV linear excavation lines
     *       (excavation_lv = the codes TrenchCalcEngine::accumulate bills LV on);
     *   MV: the same with mv_cables > 0 vs the MV linear excavation lines (excavation_mv).
     * A manual-excavation row («يدوية») is billed by volume (R-09), not on a linear line, so it is left out of both sides'
     * frame figure — the same rule as the engine. Each side more than EXCAVATION_TOLERANCE_PCT apart → its own blue marker.
     */
    private static function checkExcavation(array $order, array $boq, array $trench, array &$notRun): array
    {
        if ($trench === []) {
            $notRun[] = ['code' => self::CODE_EXCAVATION, 'text' => 'فحص طول الحفريات ما اشتغلش: مفيش صفوف حفر داخلة في الحساب في نموذج الحفريات (القارئ / نموذج الكميات) — لم يُقرأ.'];
            return [];
        }
        $byCode = self::byCode($boq);
        $out = [];
        foreach (self::excavationSides($boq, $trench) as $side => $v) {
            if ($v['base'] <= 0) {
                continue;
            }
            if ($v['pct'] <= self::EXCAVATION_TOLERANCE_PCT) {
                continue;
            }
            $codes = $side === 'LV' ? self::CODE_GROUPS['excavation_lv'] : self::CODE_GROUPS['excavation_mv'];
            $key = '';
            foreach ($codes as $c) {
                if (isset($byCode[$c]) && ($key === '' || $byCode[$c]['qty'] > $byCode[$key]['qty'])) {
                    $key = $c;
                }
            }
            $out[] = self::marker('blue', $side === 'LV' ? self::CODE_EXCAVATION_LV : self::CODE_EXCAVATION_MV, sprintf(
                'حفر %s: Σ أطوال صفوف الحفر اللي فيها كابلات %s = %s م ≠ Σ بنود حفر %s الطولية في المقايسة = %s م — فرق %s%% (> %s%%).',
                $side, $side, number_format($v['frame'], 2), $side, number_format($v['boq'], 2), number_format($v['pct'], 1), self::EXCAVATION_TOLERANCE_PCT
            ), 'excavation', $key !== '' ? $key : $codes[0], round($v['frame'] - $v['boq'], 3));
        }
        return $out;
    }

    /**
     * The two sides of check 1 (also for reports): per voltage the frame length, the BOQ length and the gap in %.
     *
     * @return array{LV: array{frame: float, boq: float, base: float, pct: float}, MV: array{frame: float, boq: float, base: float, pct: float}}
     */
    public static function excavationSides(array $boq, array $trench): array
    {
        $len = ['LV' => 0.0, 'MV' => 0.0];
        foreach ($trench as $r) {
            $l = (float)($r['length_m'] ?? 0);
            if ($l <= 0 || trim((string)($r['soil_type'] ?? '')) === 'يدوية') {
                continue;
            }
            if ((int)($r['lv_cables'] ?? 0) > 0) {
                $len['LV'] += $l;
            }
            if ((int)($r['mv_cables'] ?? 0) > 0) {
                $len['MV'] += $l;
            }
        }
        $out = [];
        foreach (['LV' => self::CODE_GROUPS['excavation_lv'], 'MV' => self::CODE_GROUPS['excavation_mv']] as $side => $codes) {
            $frame = round($len[$side], 3);
            $boqSum = round(self::sumCodes($boq, $codes), 3);
            $base = $boqSum > 0 ? $boqSum : $frame;
            $out[$side] = ['frame' => $frame, 'boq' => $boqSum, 'base' => $base, 'pct' => $base > 0 ? abs($frame - $boqSum) / $base * 100 : 0.0];
        }
        return $out;
    }

    /** Check 2: EXEC of the cable material from the READER only vs the BOQ cable line. */
    private static function checkCable(array $boq, ?array $readerExec, array &$notRun): array
    {
        $mat = self::CODE_GROUPS['cable_material'];
        $boqCode = self::cableBoqCode();
        $exec = null;
        foreach ($readerExec ?? [] as $code => $qty) {
            if (ltrim(trim((string)$code), '0') === $mat && is_numeric($qty)) {
                $exec = round((float)$qty, 3);
            }
        }
        if ($exec === null) {
            $notRun[] = ['code' => self::CODE_CABLE, 'text' => "فحص الكابل المنفّذ ما اشتغلش: كمية {$mat} المنفّذة (EXEC) من القارئ — لم يُقرأ (صافي SAP مش منفّذ)."];
            return [];
        }
        $boqQty = self::sumCodes($boq, [$boqCode]);
        if (abs($exec - $boqQty) <= self::CABLE_TOLERANCE_M) {
            return [];
        }
        return [self::marker('blue', self::CODE_CABLE, sprintf(
            'الكابل المنفّذ %s (القارئ) = %s م ≠ بند %s في المقايسة = %s م (فرق %s م).',
            $mat, number_format($exec, 2), $boqCode, number_format($boqQty, 2), number_format($exec - $boqQty, 2)
        ), 'materials', $mat, round($exec - $boqQty, 3))];
    }

    /**
     * Check 3: 306010004 / 306010001 in the BOQ while every excavation row is «ترابي» and no row uses the paver → amber
     * (decision). Implied width = area ÷ asphalt excavation length (else every linear excavation line) > 3 m → amber.
     */
    private static function checkMilling(array $boq, array $trench): array
    {
        $byCode = self::byCode($boq);
        $present = array_values(array_filter(self::CODE_GROUPS['milling'], static fn(string $c): bool => ($byCode[$c]['qty'] ?? 0.0) > 0));
        if ($present === []) {
            return [];
        }
        $out = [];
        $allEarth = true;
        $paver = false;
        foreach ($trench as $r) {
            if (trim((string)$r['street_layer']) !== self::EARTH_LAYER) {
                $allEarth = false;
            }
            if ((int)($r['use_paver'] ?? 0) === 1) {
                $paver = true;
            }
        }
        if ($allEarth && !$paver) {
            $first = $present[0];
            // the decision covers the money of BOTH milling lines (review of batch 2, MEDIUM 1)
            $money = round(array_sum(array_map(static fn(string $c): float => $byCode[$c]['value'], $present)), 2);
            $areas = implode('، ', array_map(static fn(string $c): string => $c . ': ' . number_format($byCode[$c]['qty'], 2) . ' م²', $present));
            // review M-1: with no excavation rows at all the check still fires (RN-061 §7 expects it on 252042997) —
            // the absence of any excavation basis for a milling line IS the finding, said plainly
            $out[] = self::marker('amber', self::CODE_MILLING_BASIS, $trench === []
                ? sprintf('مفيش صفوف حفر خالص تثبت كشط/سفلتة (%s) بقيمة %s ر.س — محتاج قرار.', $areas, number_format($money, 2))
                : sprintf('بنود الكشط/السفلتة (%s) بقيمة %s ر.س ونموذج الحفريات كل صفوفه «%s» و«استخدام الفرادة» فاضي — الكشط/الأسفلت ملوش أساس: قرار مطلوب.',
                    $areas, number_format($money, 2), self::EARTH_LAYER),
                'boq', $first, $money);
        }
        $len = self::sumCodes($boq, self::CODE_GROUPS['excavation_asphalt']);
        $lenLabel = 'طول حفر الأسفلت';
        if ($len <= 0) {
            $len = self::sumCodes($boq, self::linearExcavationCodes());
            $lenLabel = 'طول الحفر الطولي';
        }
        if ($len > 0) {
            foreach ($present as $c) {
                $w = $byCode[$c]['qty'] / $len;
                if ($w > self::MAX_IMPLIED_WIDTH_M) {
                    $out[] = self::marker('amber', self::CODE_MILLING_WIDTH, sprintf(
                        'العرض الضمني لبند %s = %s م² ÷ %s %s م = %s م (> %s م) — القيمة %s: قرار مطلوب.',
                        $c, number_format($byCode[$c]['qty'], 2), $lenLabel, number_format($len, 2), number_format($w, 1), number_format(self::MAX_IMPLIED_WIDTH_M, 1), number_format($byCode[$c]['value'], 2)
                    ), 'boq', $c, round($w, 2), $byCode[$c]['value']);
                }
            }
        }
        return $out;
    }

    /** Check 4: an order «جاهز للاعتماد» (ready) with zero BOQ lines → red. */
    private static function checkReadyEmpty(array $order, array $boq): array
    {
        if ((string)$order['status'] !== 'ready' || $boq !== []) {
            return [];
        }
        return [self::marker('red', self::CODE_READY_EMPTY, 'الأمر «جاهز للاعتماد» وعدد بنود المقايسة صفر — لا يُعتمد أمر من غير بنود.', 'boq', '', 0.0)];
    }

    /** Check 5: a line in HORUS and not on the site, or the reverse → blue (one marker per code). */
    private static function checkHorusLines(array $boq, ?array $horusItems, array &$notRun): array
    {
        if ($horusItems === null) {
            $notRun[] = ['code' => self::CODE_HORUS_DIFF, 'text' => 'فحص بنود ملف المراجعة مقابل الموقع ما اشتغلش: مفيش ملف مراجعة (' . self::SOURCE_SCHEMA . ') ولا بيانات مراجعة مخزنة لبنود الأمر.'];
            return [];
        }
        $horus = [];
        foreach ($horusItems as $code => $v) {
            $code = trim((string)$code);
            $qty = is_array($v) ? (float)($v['qty'] ?? 0) : (float)$v;
            if ($code !== '' && $qty > 0) {
                $horus[$code] = ['qty' => $qty, 'value' => is_array($v) && isset($v['value']) ? (float)$v['value'] : null];
            }
        }
        $site = array_filter(self::byCode($boq), static fn(array $x): bool => $x['qty'] > 0);
        $out = [];
        foreach ($horus as $code => $h) {
            $code = (string)$code;
            if (!isset($site[$code])) {
                $out[] = self::marker('blue', self::CODE_HORUS_DIFF, "بند {$code} موجود في ملف المراجعة (" . number_format($h['qty'], 3)
                    . ($h['value'] !== null ? ' بقيمة ' . number_format($h['value'], 2) : '') . ') ومش موجود في مقايسة الموقع.', 'boq', $code, $h['value'] ?? $h['qty']);
            }
        }
        foreach ($site as $code => $s) {
            $code = (string)$code;
            if (!isset($horus[$code])) {
                $out[] = self::marker('blue', self::CODE_HORUS_DIFF, "بند {$code} موجود في مقايسة الموقع (" . number_format($s['qty'], 3) . ' بقيمة ' . number_format($s['value'], 2) . ') ومش موجود في ملف المراجعة.', 'boq', $code, $s['value']);
            }
        }
        return $out;
    }
}
