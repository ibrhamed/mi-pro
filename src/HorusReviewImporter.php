<?php
declare(strict_types=1);

namespace MiPro;

use PDO;
use RuntimeException;
use Throwable;

/**
 * RN-023 / RN-031: imports a sketch-segment review file (schema «horus-asbuilt-review/1», exported per work order) into
 * the EXISTING trench table wo_trench_rows — one row per segment, no second segments table. Reads the JSON only (no code
 * of the source system).
 *
 * Per segment (entities[kind=segment].payload): length_m = length; layer / soil / protected width / paver / tile from the
 * surface symbol with the ONE sketch mapping (OcrService::surfaceTrenchFields, milling_width = street width);
 * mv_cables = cables when voltage = MV; lv_cables = lv_cables (+ cables when voltage = LV); mv_size / lv_size; from_ref /
 * to_ref = payload.from / payload.to verbatim (RN-038 network of ends, not classified here); numbers through
 * Helpers::parseUserNumber.
 * Tiers (RN-031): a Confirmed segment outside every `duplicates` group = A «جاهز» (counted); a segment of a duplicate
 * group, not Confirmed, or one the drawing reader doubts (payload.doubt = true) = B «بضغطة»: imported with
 * calc_excluded = 1 — it counts only after the user includes it. Endpoint types (from_kind / to_kind): the reader's own
 * payload.from_kind / to_kind when one of TrenchCalcEngine::END_KINDS, else endKind() (= the reader's classify_end_kind).
 * Source fields the trench table has no column for (pipes, depth, scraping, scrapingMode, asphalt_class, pipeLength,
 * quantity) are never dropped silently: a non-empty / non-zero value is a warning in the report.
 * A segment the USER archived earlier (wo_trench_rows_archive by ext_key: archived_by set, migration IS NULL) is
 * never imported back — reported «مستبعد بقرار المستخدم» (review of 6530b48, MEDIUM 1).
 *
 * Before the import the order's sketch rows extracted by the old aggregate reader (TrenchCalcEngine::isAutoExtracted)
 * are ARCHIVED (wo_trench_rows_archive, migration = SYSTEM_RUN always — also when a user runs it, archived_by = that user
 * — so the review inheritance treats it as a system archive), never deleted; rows entered by hand are never touched unless asked
 * (`archiveManual`) — otherwise the import is refused and they are listed. Then the BOQ follows through the one
 * recalculation (TrenchCalcEngine::calculateAndSyncBoq: archive-first, review inheritance RN-016.3 / derived_from) and
 * the rules are re-evaluated.
 *
 * Idempotent: the same revision again = 0 changes (nothing archived, inserted or updated, no recalculation, no audit
 * event). A new revision updates the rows by ext_key (same id); a segment gone from it is archived. The user's
 * include / exclude choice on a B row is kept while its tier does not change.
 * Needs migration 015 (source columns) and 011 (archive tables).
 */
final class HorusReviewImporter
{
    public const SCHEMA = 'horus-asbuilt-review/1';

    /** ext_key / source_ref prefix of an imported row. */
    public const SOURCE_PREFIX = 'horus';

    /** Suffix of source_ref when the file was not ready for the engineering review (ready_for_engineering_review=false). */
    public const NOT_READY_MARK = '#not-ready';

    public const AUDIT_EVENT = 'data.trench_imported_horus';

    /**
     * Archive «migration» id of every row this importer archives (with or without a user: archived_by = the user when
     * one runs it) — the review inheritance (TrenchCalcEngine::reviewInheritance) then reads it as a system archive; a
     * command-line run (no user) also recalculates under this id.
     */
    public const SYSTEM_RUN = 'import_horus';

    /** Endpoint text of a segment end with no equipment (drawing reader: engine/network.py NO_EQUIPMENT). */
    public const NO_EQUIPMENT = 'منتهٍ بلا معدة';

    /** Notes marker of a segment the drawing reader doubts (payload.doubt = true) → tier B. */
    public const DOUBT_NOTE = 'القارئ شاكك فيه (doubt)';

    /** Payload fields the trench table has no column for: a non-empty / non-zero value is a report warning. */
    public const UNUSED_FIELDS = ['pipes', 'depth', 'scraping', 'scrapingMode', 'asphalt_class', 'pipeLength', 'quantity'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TrenchCalcEngine $trench,
        private readonly string $rootDir
    ) {
    }

    /** Stable key of one source segment on an order (the entity id can be longer than the 64-char column). */
    public static function extKey(string $entityId): string
    {
        return self::SOURCE_PREFIX . ':' . sha1($entityId);
    }

    /**
     * Endpoint type from the file's endpoint text (RN-041 §4) — the same rule as the drawing reader's classify_end_kind
     * (track-reader tools/drawing_reader/read_drawing.py, RN-042 §2): «S/…», «S-…», «S/S…», «<4–6 digits>/S» = substation;
     * «RMU…» = rmu; «MP…» / «M.P…» = cabinet; «SP…» / «<n>SP…» / «<n>-SP…» = joint; «منتهٍ بلا معدة» and any other text =
     * unknown; empty = NULL (nothing known).
     */
    public static function endKind(mixed $ref): ?string
    {
        $t = is_scalar($ref) ? trim((string)$ref) : '';
        if ($t === '') {
            return null;
        }
        if ($t === self::NO_EQUIPMENT) {
            return 'unknown';
        }
        $tu = strtoupper($t);
        if (preg_match('/^(?:S[-\/]|S\/S|\d{4,6}\/S$)/', $tu) === 1) {
            return 'substation';
        }
        if (str_starts_with($tu, 'RMU')) {
            return 'rmu';
        }
        if (preg_match('/^M\.?P/', $tu) === 1) {
            return 'cabinet';
        }
        if (preg_match('/^(?:\d+-?)?SP/', $tu) === 1) {
            return 'joint';
        }
        return 'unknown';
    }

    /**
     * Endpoint type of one end of a segment: the reader's own payload.<end>_kind when it is one of the allowed types
     * (TrenchCalcEngine::END_KINDS), else endKind() of the endpoint text.
     *
     * @param array<string, mixed> $payload
     */
    public static function payloadEndKind(array $payload, string $end): ?string
    {
        $given = $payload[$end . '_kind'] ?? null;
        $kind = is_scalar($given) ? strtolower(trim((string)$given)) : '';
        if ($kind !== '' && in_array($kind, TrenchCalcEngine::END_KINDS, true)) {
            return $kind;
        }
        return self::endKind($payload[$end] ?? null);
    }

    /** Whether the drawing reader doubts the segment (payload.doubt = true) → tier B. */
    public static function isDoubted(array $payload): bool
    {
        return in_array($payload['doubt'] ?? null, [true, 1, '1', 'true'], true);
    }

    /** True when a source value carries something (not null / '' / 0 / an empty list). */
    public static function hasValue(mixed $v): bool
    {
        if ($v === null || $v === false || $v === [] ) {
            return false;
        }
        if (is_array($v)) {
            return true;
        }
        $t = trim((string)$v);
        return $t !== '' && !(is_numeric($t) && (float)$t == 0.0);
    }

    /**
     * Why a tier-B row is out of the calculation, from the markers its import wrote in the notes (duplicate group / not
     * Confirmed / doubted by the reader); several are joined. For the quantities page.
     */
    public static function excludedReason(array $row): string
    {
        $n = (string)($row['notes'] ?? '');
        if (TrenchCalcEngine::isPullRow($row)) { // batch 34: cable pulled in an existing duct — no excavation, no BOQ item
            return 'سحب في ماسورة موجودة من غير حفر (اكتب عدد كابلاته بس)';
        }
        $why = [];
        if (preg_match('/مكرر \(مجموعة (\d+)\)/u', $n, $m) === 1) {
            $why[] = "مقطع مكرر (مجموعة {$m[1]})";
        }
        if (preg_match('/حالته «([^»]*)»/u', $n, $m) === 1) {
            $why[] = "حالته في ملف المراجعة «{$m[1]}» مش Confirmed";
        }
        if (str_contains($n, self::DOUBT_NOTE)) {
            $why[] = 'قارئ الرسم شاكك فيه';
        }
        return $why === [] ? 'اتشال من الحساب' : implode(' + ', $why);
    }

    /** True when the trench row came from a segment-review import (ext_key set by this importer). */
    public static function isImportedRow(array $row): bool
    {
        return str_starts_with((string)($row['ext_key'] ?? ''), self::SOURCE_PREFIX . ':');
    }

    /** Revision recorded in an imported row's source_ref («horus:rev2455:<id>»), 0 when none. */
    public static function revisionOf(?string $sourceRef): int
    {
        return preg_match('/^' . self::SOURCE_PREFIX . ':rev(\d+):/', (string)$sourceRef, $m) === 1 ? (int)$m[1] : 0;
    }

    /** Whether the imported row's file was not ready for the engineering review (queryable: source_ref LIKE '%#not-ready'). */
    public static function isNotReady(?string $sourceRef): bool
    {
        return str_ends_with((string)$sourceRef, self::NOT_READY_MARK);
    }

    /** Arabic label of a trench row's source for the quantities page (no external product name on the page). */
    public static function sourceLabel(array $row): string
    {
        $ref = (string)($row['source_ref'] ?? '');
        if (self::isImportedRow($row) || str_starts_with($ref, self::SOURCE_PREFIX . ':')) {
            return 'مراجعة مقاطع الكروكي rev ' . self::revisionOf($ref) . (self::isNotReady($ref) ? ' (الملف مش معتمد للمراجعة الهندسية)' : '');
        }
        return TrenchCalcEngine::isAutoExtracted($row) ? 'مستخرج آلياً من الكروكي' : 'إدخال يدوي';
    }

    /**
     * Decodes and checks the file shape (schema, identity, revision, entities). Throws RuntimeException (Arabic message).
     *
     * @return array<string, mixed>
     */
    public static function decode(string $json): array
    {
        $d = json_decode($json, true);
        if (!is_array($d)) {
            throw new RuntimeException('الملف مش JSON صحيح.');
        }
        if (($d['schema'] ?? null) !== self::SCHEMA) {
            throw new RuntimeException('مخطط الملف «' . Helpers::strSub((string)json_encode($d['schema'] ?? null), 0, 60) . '» مش «' . self::SCHEMA . '» — ما اتعملش استيراد.');
        }
        if (!is_array($d['identity'] ?? null) || trim((string)($d['identity']['work_order'] ?? '')) === '') {
            throw new RuntimeException('الملف مفيهوش رقم أمر العمل (identity.work_order).');
        }
        if (!is_int($d['revision'] ?? null) || $d['revision'] <= 0) {
            throw new RuntimeException('رقم المراجعة (revision) في الملف مش صحيح.');
        }
        if (!is_array($d['entities'] ?? null)) {
            throw new RuntimeException('الملف مفيهوش entities.');
        }
        return $d;
    }

    /**
     * The trench rows the file asks for (pure, no database). `problems` = data that cannot be imported safely (a bad
     * number, an unknown surface or voltage) → the caller refuses the whole import; `skipped` = entities that are not
     * imported by design (another kind, deleted, CP = cable in an existing conduit); `warnings` = fields not used.
     *
     * @param array<string, mixed> $review decode()
     * @return array{rows: list<array{entity_id:string, label:string, tier:string, group:?int, data:array<string, mixed>, source:array<string, mixed>}>, skipped: list<string>, problems: list<string>, warnings: list<string>}
     */
    public static function planSegments(array $review): array
    {
        $rev = (int)$review['revision'];
        $ready = ($review['ready_for_engineering_review'] ?? false) === true;
        $dupGroup = [];
        foreach ((array)($review['duplicates'] ?? []) as $g => $ids) {
            foreach ((array)$ids as $id) {
                $dupGroup[(string)$id] = (int)$g + 1;
            }
        }
        $rows = [];
        $skipped = [];
        $problems = [];
        $warnings = [];
        $seen = [];
        foreach ($review['entities'] as $i => $e) {
            $id = trim((string)($e['id'] ?? ''));
            $p = is_array($e['payload'] ?? null) ? $e['payload'] : [];
            $label = trim((string)($p['label'] ?? '')) ?: ('#' . ($i + 1));
            $tag = "المقطع {$label}" . ($id !== '' ? ' [' . Helpers::strSub($id, 0, 18) . ']' : '');
            if ((string)($e['kind'] ?? '') !== 'segment') {
                $skipped[] = "{$tag}: نوعه «" . (string)($e['kind'] ?? '') . '» مش مقطع حفر';
                continue;
            }
            if (($e['deleted_at'] ?? null) !== null) {
                $skipped[] = "{$tag}: ممسوح في ملف المراجعة";
                continue;
            }
            if ($id === '') {
                $problems[] = "{$tag}: من غير id";
                continue;
            }
            if (isset($seen[$id])) {
                $problems[] = "{$tag}: الـ id متكرر في الملف";
                continue;
            }
            $seen[$id] = true;
            try {
                $len = Helpers::parseUserNumber($p['length'] ?? null, "طول {$tag}");
                $cables = (int)(Helpers::parseUserNumber($p['cables'] ?? null, "عدد كابلات {$tag}", false, true) ?? 0);
                $lvExtra = (int)(Helpers::parseUserNumber($p['lv_cables'] ?? null, "عدد كابلات المنخفض في {$tag}", false, true) ?? 0);
                $width = Helpers::parseUserNumber($p['milling_width'] ?? null, "عرض الكشط في {$tag}") ?? 0.0;
            } catch (\InvalidArgumentException $ex) {
                $problems[] = $ex->getMessage();
                continue;
            }
            if ($len === null || $len <= 0) {
                $problems[] = "{$tag}: من غير طول";
                continue;
            }
            $surface = strtoupper(trim((string)($p['surface'] ?? '')));
            $fields = OcrService::surfaceTrenchFields($surface, $width);
            if ($fields === null) {
                if ($surface === 'CP') {
                    $skipped[] = "{$tag}: CP = سحب كابل في ماسورة قائمة (مفيش حفر)";
                } else {
                    $problems[] = "{$tag}: سطح «{$surface}» مش معروف";
                }
                continue;
            }
            $voltage = strtoupper(trim((string)($p['voltage'] ?? '')));
            if ($cables > 0 && !in_array($voltage, ['MV', 'LV'], true)) {
                $problems[] = "{$tag}: جهد «{$voltage}» مش MV ولا LV";
                continue;
            }
            $mv = $voltage === 'MV' ? $cables : 0;
            $lv = $lvExtra + ($voltage === 'LV' ? $cables : 0);
            $size = trim((string)($p['size'] ?? ''));
            $lvSize = trim((string)($p['lv_size'] ?? ''));
            $mvSize = $voltage === 'MV' ? $size : '';
            if ($voltage === 'LV' && $lvSize === '') {
                $lvSize = $size;
            }
            $soil = strtolower(trim((string)($p['soil'] ?? '')));
            if ($soil !== '' && $soil !== 'normal') {
                $warnings[] = "{$tag}: نوع التربة «{$soil}» ما اتاخدش (التربة من رمز السطح)";
            }
            // fields the trench table has no column for: never dropped silently (review of 6530b48, MEDIUM 3)
            foreach (self::UNUSED_FIELDS as $uf) {
                if (self::hasValue($p[$uf] ?? null)) {
                    $warnings[] = "{$tag}: " . ($uf === 'pipes' ? 'مواسير' : "«{$uf}»") . ' = «' . Helpers::strSub(is_scalar($p[$uf]) ? trim((string)$p[$uf]) : (string)json_encode($p[$uf], JSON_UNESCAPED_UNICODE), 0, 40) . '» مش داخل في الاستيراد (مفيش له عمود في صفوف الحفر)';
                }
            }
            if (trim((string)($p['asphalt'] ?? '')) !== '' && $surface !== 'AS') {
                $warnings[] = "{$tag}: فيه أسفلت «" . trim((string)$p['asphalt']) . "» والسطح {$surface}";
            }
            $group = $dupGroup[$id] ?? null;
            $doubt = self::isDoubted($p);
            $tier = ((string)($e['status'] ?? '') === 'Confirmed' && $group === null && !$doubt) ? 'A' : 'B';
            $cableTxt = [];
            if ($mv > 0) {
                $cableTxt[] = "متوسط {$mv}" . ($mvSize !== '' ? "×{$mvSize}" : '');
            }
            if ($lv > 0) {
                $cableTxt[] = "منخفض {$lv}" . ($lvSize !== '' ? "×{$lvSize}" : '');
            }
            $from = trim((string)($p['from'] ?? ''));
            $to = trim((string)($p['to'] ?? ''));
            $notes = "مراجعة مقاطع الكروكي rev {$rev} — {$label}" . (isset($e['page']) ? ' — ص' . (int)$e['page'] : '')
                . ($cableTxt !== [] ? ' — ' . implode(' + ', $cableTxt) : ' — من غير كابلات')
                . ($from !== '' || $to !== '' ? " — {$from} ← {$to}" : '')
                . ($group !== null ? " — مكرر (مجموعة {$group})" : '')
                . ((string)($e['status'] ?? '') !== 'Confirmed' ? ' — حالته «' . (string)($e['status'] ?? '') . '»' : '')
                . ($doubt ? ' — ' . self::DOUBT_NOTE : '')
                . (!$ready ? ' — الملف مش معتمد للمراجعة الهندسية' : '');
            $rows[] = [
                'entity_id' => $id,
                'label'     => $label,
                'tier'      => $tier,
                'group'     => $group,
                'data'      => [
                    'street_layer'    => $fields['street_layer'],
                    'soil_type'       => $fields['soil_type'],
                    'lv_cables'       => $lv,
                    'mv_cables'       => $mv,
                    'length_m'        => round($len, 2),
                    'protected_width' => round($fields['protected_width'], 2),
                    'use_paver'       => $fields['use_paver'],
                    'tile_width'      => $fields['tile_width'],
                    'tile_type'       => $fields['tile_type'],
                    'notes'           => Helpers::strSub(TrenchCalcEngine::stripPaverMark($notes), 0, 300), // batch 35: no legacy paver mark from a file
                ],
                'source'    => [
                    'source_ref'      => self::SOURCE_PREFIX . ":rev{$rev}:{$id}" . ($ready ? '' : self::NOT_READY_MARK),
                    'confidence_tier' => $tier,
                    'ext_key'         => self::extKey($id),
                    'mv_size'         => $mvSize !== '' ? Helpers::strSub($mvSize, 0, 20) : null,
                    'lv_size'         => $lvSize !== '' ? Helpers::strSub($lvSize, 0, 20) : null,
                    // RN-038: the endpoints exactly as the file names them («S/45147», «منتهٍ بلا معدة», '') — the
                    // network of ends (terminations / joints / jumpers) is built from them later; no classification here
                    'from_ref'        => array_key_exists('from', $p) && is_scalar($p['from']) ? (string)$p['from'] : null,
                    'to_ref'          => array_key_exists('to', $p) && is_scalar($p['to']) ? (string)$p['to'] : null,
                    'from_kind'       => self::payloadEndKind($p, 'from'),
                    'to_kind'         => self::payloadEndKind($p, 'to'),
                ],
            ];
        }
        return ['rows' => $rows, 'skipped' => $skipped, 'problems' => $problems, 'warnings' => $warnings];
    }

    /**
     * Runs the import for one order: dry-run (default) applies everything inside a transaction, measures and rolls back;
     * `$apply` commits. Archive rows always carry SYSTEM_RUN (archived_by = `$userId`, NULL on a command-line run).
     * `$userId` null = command-line run (the recalculation also carries SYSTEM_RUN, the order's creator is the row author
     * as in the migrations). Throws RuntimeException when refused (nothing changed).
     *
     * @param array<string, mixed> $review decode()
     * @return array<string, mixed> report (see the keys below)
     */
    public function run(array $review, string $woNumber, bool $apply, bool $archiveManual = false, ?int $userId = null, string $fileSha256 = ''): array
    {
        $identity = (array)$review['identity'];
        $woNumber = trim($woNumber);
        if ($woNumber === '' || trim((string)$identity['work_order']) !== $woNumber) {
            throw new RuntimeException('رقم أمر العمل في الملف (' . (string)$identity['work_order'] . ") مش هو المطلوب ({$woNumber}) — ما اتعملش استيراد.");
        }
        if (!$this->trench->hasSourceColumns()) {
            throw new RuntimeException('أعمدة مصدر صف الحفر مش موجودة: طبّق migration 015 الأول.');
        }
        if (!(new RowArchive($this->pdo))->isReady('wo_trench_rows')) {
            throw new RuntimeException('جدول أرشيف صفوف الحفر مش موجود: طبّق migration 011 الأول.');
        }
        $orderId = (new WorkOrderRepository($this->pdo))->findIdByKey($woNumber, trim((string)($identity['type_code'] ?? '')), trim((string)($identity['contract'] ?? '')));
        if ($orderId === null) {
            throw new RuntimeException("مفيش أمر واحد بالرقم {$woNumber} والنوع «" . (string)($identity['type_code'] ?? '') . '» والعقد «' . (string)($identity['contract'] ?? '') . '» — ما اتعملش استيراد.');
        }
        $order = $this->loadOrder($orderId);
        if ((string)$order['status'] === 'approved') {
            throw new RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        }
        $plan = self::planSegments($review);
        if ($plan['problems'] !== []) {
            throw new RuntimeException("بيانات مقاطع مش صالحة للاستيراد (ما اتعملش أي تغيير):\n- " . implode("\n- ", $plan['problems']));
        }
        $rev = (int)$review['revision'];
        $ready = ($review['ready_for_engineering_review'] ?? false) === true;
        $docs = $this->checkDocuments($orderId, (array)($review['documents'] ?? []), (array)$review['entities']);

        // the importer's archive rows always carry SYSTEM_RUN (archived_by = the user when one runs it) → the review
        // inheritance reads them as a system archive; the recalculation keeps the user as actor when there is one
        $migration = $userId === null ? self::SYSTEM_RUN : null;
        $res = ['archived' => [], 'inserted_a' => 0, 'inserted_b' => 0, 'updated' => 0, 'unchanged' => 0, 'recalculated' => false, 'calc' => null, 'user_excluded' => [], 'user_edited' => []];
        $manualList = [];

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('الاستيراد لازم يبدأ من غير transaction مفتوحة.');
        }
        $this->pdo->beginTransaction();
        try {
            // the order row is locked FIRST, then its trench rows / archive are read (review of 6530b48, L4): nothing can
            // change them between the read and the writes
            $this->pdo->prepare('SELECT id FROM work_orders WHERE id = :id FOR UPDATE')->execute([':id' => $orderId]);
            $order = $this->loadOrder($orderId);
            if ((string)$order['status'] === 'approved') {
                throw new RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
            }
            $actorId = $userId ?? (int)$order['created_by'];
            // existing rows: imported (by ext_key) / sketch rows of the old aggregate reader / entered by hand
            $imported = [];
            $auto = [];
            $manual = [];
            $userEdited = $this->trench->userEditedFields($orderId);
            foreach ($this->trench->listTrenchRows($orderId) as $r) {
                if (self::isImportedRow($r)) {
                    $imported[(string)$r['ext_key']] = $r;
                } elseif (TrenchCalcEngine::isAutoExtracted($r) && !isset($userEdited[(int)$r['id']])) {
                    $auto[] = $r;
                } else {
                    $manual[] = $r;
                }
            }
            $manualList = array_map(static fn(array $r): string => '#' . $r['id'] . ' ' . $r['street_layer'] . ' ' . rtrim(rtrim((string)$r['length_m'], '0'), '.') . 'م (منخفض ' . (int)$r['lv_cables'] . ' / متوسط ' . (int)$r['mv_cables'] . ') — ' . Helpers::strSub((string)($r['notes'] ?? ''), 0, 50), $manual);
            if ($manual !== [] && !$archiveManual) {
                throw new RuntimeException("الأمر فيه صفوف حفر مدخلة يدوياً، والاستيراد ما بيلمسهاش من غير --archive-manual (ما اتعملش أي تغيير):\n- " . implode("\n- ", $manualList));
            }
            // segments the USER archived before (review of 6530b48, MEDIUM 1): never imported back
            $userArchived = $this->userArchivedSegments($orderId);
            $before = $this->snapshot($orderId);
            $calcChanged = false;
            $archive = function (array $r, string $reason) use ($orderId, $userId, &$res, &$calcChanged): void {
                if ($this->trench->archiveTrenchRow($orderId, (int)$r['id'], $reason, $userId, self::SYSTEM_RUN) !== null) {
                    $res['archived'][] = ['id' => (int)$r['id'], 'layer' => (string)$r['street_layer'], 'length_m' => (float)$r['length_m'], 'reason' => $reason];
                    $calcChanged = $calcChanged || !TrenchCalcEngine::isCalcExcluded($r);
                }
            };
            foreach ($auto as $r) {
                $archive($r, "RN-031: صف الكروكي المجمّع حسب السطح (MV افتراضي) اتأرشف — بدله مقاطع مراجعة الكروكي rev {$rev}");
            }
            foreach ($manual as $r) { // only with --archive-manual (refused above otherwise)
                $archive($r, "RN-031: صف يدوي اتأرشف بطلب صريح (--archive-manual) قبل استيراد مقاطع مراجعة الكروكي rev {$rev}");
            }
            $planned = [];
            foreach ($plan['rows'] as $p) {
                $planned[(string)$p['source']['ext_key']] = true;
            }
            foreach ($imported as $key => $r) {
                if (!isset($planned[$key])) {
                    if (isset($userEdited[(int)$r['id']])) {
                        $res['user_edited'][] = ['row_id' => (int)$r['id'], 'ext_key' => $key, 'archived' => true];
                    }
                    $archive($r, "RN-031: المقطع مش موجود في مراجعة الكروكي rev {$rev}" . (isset($userEdited[(int)$r['id']]) ? ' (كان عليه تعديل يدوي)' : ''));
                }
            }
            foreach ($plan['rows'] as $p) {
                $key = (string)$p['source']['ext_key'];
                $old = $imported[$key] ?? null;
                $defaultExcluded = $p['tier'] === 'B' ? 1 : 0;
                if ($old === null && isset($userArchived[$key])) {
                    $ua = $userArchived[$key];
                    $res['user_excluded'][] = ['label' => $p['label'], 'ext_key' => $key, 'length_m' => (float)$p['data']['length_m'], 'tier' => $p['tier'],
                        'archive_id' => (int)$ua['id'], 'original_id' => (int)$ua['original_id'], 'archived_by' => (int)$ua['archived_by'],
                        'archived_at' => (string)$ua['archived_at'], 'reason' => (string)$ua['reason']];
                    continue;
                }
                if ($old === null) {
                    $this->trench->addTrenchRow($orderId, $p['data'], $p['source'] + ['calc_excluded' => $defaultExcluded], ['source' => 'reader']); // migration 090
                    $res[$p['tier'] === 'A' ? 'inserted_a' : 'inserted_b']++;
                    $calcChanged = $calcChanged || $defaultExcluded === 0;
                    continue;
                }
                // the cells a user corrected on the frame keep the correction; the rest follows the source
                if (isset($userEdited[(int)$old['id']])) {
                    foreach (array_keys($userEdited[(int)$old['id']]) as $field) {
                        $p['data'][$field] = $old[$field] ?? ($p['data'][$field] ?? null);
                    }
                    $res['user_edited'][] = ['row_id' => (int)$old['id'], 'ext_key' => $key, 'archived' => false];
                }
                // same tier → the user's include / exclude choice stays; a changed tier → the new tier's default
                $excluded = (string)($old['confidence_tier'] ?? '') === $p['tier'] ? (int)TrenchCalcEngine::isCalcExcluded($old) : $defaultExcluded;
                $geomChanged = TrenchCalcEngine::rowFingerprint($old) !== TrenchCalcEngine::rowFingerprint($p['data']);
                $same = !$geomChanged && trim((string)($old['notes'] ?? '')) === trim((string)$p['data']['notes'])
                    && $excluded === (int)TrenchCalcEngine::isCalcExcluded($old);
                // compared as stored (same normalisation as the write: from_ref / to_ref cut at 64, kinds lower-cased …),
                // so a long endpoint text never reads as a change on every run (review of 6530b48, L5)
                foreach (TrenchCalcEngine::normalizeSourceValues($p['source']) as $col => $v) {
                    $same = $same && (string)($old[$col] ?? '') === (string)($v ?? '');
                }
                if ($same) {
                    $res['unchanged']++;
                    continue;
                }
                $this->trench->updateTrenchRow($orderId, (int)$old['id'], $p['data'], $p['source'] + ['calc_excluded' => $excluded], ['source' => 'reader']); // migration 090
                $res['updated']++;
                $calcChanged = $calcChanged || ($excluded !== (int)TrenchCalcEngine::isCalcExcluded($old)) || ($geomChanged && $excluded === 0);
            }

            if ($calcChanged) {
                $calc = $this->trench->calculateAndSyncBoq($orderId, $actorId, $migration);
                $res['recalculated'] = true;
                $res['calc'] = [
                    'generated'          => (int)$calc['generated'],
                    'boq_archived'       => count($calc['archived'] ?? []),
                    'review_carried'     => count($calc['review_carried'] ?? []),
                    'review_not_carried' => count($calc['review_not_carried'] ?? []),
                ];
                (new RulesEngine($this->pdo))->evaluate($orderId);
            }
            $changes = count($res['archived']) + $res['inserted_a'] + $res['inserted_b'] + $res['updated'];
            $after = $this->snapshot($orderId);
            if ($changes > 0) {
                (new AuditLogger($this->pdo))->log($orderId, self::AUDIT_EVENT, $userId, $userId === null ? 'system' : $this->roleOf($userId),
                    ['trench_rows' => $before['trench_rows'], 'contractor_total' => $before['contractor_total'], 'items' => $before['items']],
                    [
                        'revision' => $rev, 'file_sha256' => $fileSha256, 'ready_for_engineering_review' => $ready,
                        'archived_ids' => array_column($res['archived'], 'id'), 'inserted_a' => $res['inserted_a'], 'inserted_b' => $res['inserted_b'],
                        'updated' => $res['updated'], 'unchanged' => $res['unchanged'], 'recalculated' => $res['recalculated'],
                        'documents_unmatched' => array_column($docs['unmatched'], 'name'), 'user_excluded' => array_column($res['user_excluded'], 'ext_key'),
                        'trench_rows' => $after['trench_rows'],
                        'contractor_total' => $after['contractor_total'], 'items' => $after['items'],
                    ],
                    "RN-031: استيراد مقاطع مراجعة الكروكي rev {$rev} — " . count($res['archived']) . " صف اتأرشف، {$res['inserted_a']} مقطع A «جاهز» + {$res['inserted_b']} مقطع B «بضغطة» (مش داخل في الحساب)، {$res['updated']} اتحدّث"
                    . ($ready ? '' : ' — الملف مش معتمد للمراجعة الهندسية (ready_for_engineering_review=false)'));
            }
            if ($apply) {
                $this->pdo->commit();
            } else {
                $this->pdo->rollBack();
            }
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'mode'        => $apply ? 'apply' : 'dry-run',
            'order_id'    => $orderId,
            'wo_number'   => $woNumber,
            'revision'    => $rev,
            'ready'       => $ready,
            'plan'        => ['a' => count(array_filter($plan['rows'], static fn($p) => $p['tier'] === 'A')), 'b' => count(array_filter($plan['rows'], static fn($p) => $p['tier'] === 'B')),
                              'length_a' => round(array_sum(array_map(static fn($p) => $p['tier'] === 'A' ? (float)$p['data']['length_m'] : 0.0, $plan['rows'])), 2),
                              'length_b' => round(array_sum(array_map(static fn($p) => $p['tier'] === 'B' ? (float)$p['data']['length_m'] : 0.0, $plan['rows'])), 2)],
            'skipped'     => $plan['skipped'],
            'warnings'    => $plan['warnings'],
            'documents'   => $docs,
            'manual_rows' => $manualList,
            'result'      => $res,
            'changes'     => count($res['archived']) + $res['inserted_a'] + $res['inserted_b'] + $res['updated'],
            'before'      => $before,
            'after'       => $after,
        ];
    }

    /**
     * Segments of the order the USER archived (review of 6530b48, MEDIUM 1): wo_trench_rows_archive rows with
     * archived_by set and no migration (the UI delete / a hand archive — any system run carries its migration id), keyed by the archived row's
     * ext_key — the archive column (migration 015), else the ext_key inside row_json. The latest archive of a key wins.
     *
     * @return array<string, array<string, mixed>> ext_key => archive row (id, original_id, archived_by, archived_at, reason)
     */
    private function userArchivedSegments(int $orderId): array
    {
        $archiver = new RowArchive($this->pdo);
        $fromJson = "CASE WHEN JSON_VALID(row_json) THEN JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.ext_key')) END";
        $key = $archiver->archiveHasColumn('wo_trench_rows_archive', 'ext_key') ? "COALESCE(ext_key, {$fromJson})" : $fromJson;
        $stmt = $this->pdo->prepare("SELECT id, original_id, archived_by, archived_at, reason, {$key} AS k FROM wo_trench_rows_archive
            WHERE work_order_id = :wo AND archived_by IS NOT NULL AND migration IS NULL ORDER BY id");
        $stmt->execute([':wo' => $orderId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)($r['k'] ?? '');
            if (str_starts_with($k, self::SOURCE_PREFIX . ':')) {
                $out[$k] = $r;
            }
        }
        return $out;
    }

    /**
     * Every document of the file is matched by SHA-256 against the files uploaded to the order (deleted ones excluded).
     * An unmatched document is a warning (reported and recorded in the audit event), never a refusal.
     *
     * @param array<int, mixed> $documents
     * @param array<int, mixed> $entities
     * @return array{matched: list<array{name:string, doc_id:int}>, unmatched: list<array{name:string, used_by_segments:int, included:bool}>}
     */
    private function checkDocuments(int $orderId, array $documents, array $entities): array
    {
        $repo = new DocumentRepository($this->pdo, $this->rootDir);
        $byHash = [];
        foreach ($repo->listByOrder($orderId) as $doc) {
            $path = $repo->getFilePath($doc);
            if (is_file($path)) {
                $byHash[strtolower((string)hash_file('sha256', $path))] = (int)$doc['id'];
            }
        }
        $uses = [];
        foreach ($entities as $e) {
            if (is_array($e) && (string)($e['kind'] ?? '') === 'segment') {
                $uses[(string)($e['document_id'] ?? '')] = ($uses[(string)($e['document_id'] ?? '')] ?? 0) + 1;
            }
        }
        $out = ['matched' => [], 'unmatched' => []];
        foreach ($documents as $d) {
            if (!is_array($d)) {
                continue;
            }
            $name = (string)($d['name'] ?? '');
            $hash = strtolower(trim((string)($d['hash'] ?? '')));
            if ($hash !== '' && isset($byHash[$hash])) {
                $out['matched'][] = ['name' => $name, 'doc_id' => $byHash[$hash]];
            } else {
                $out['unmatched'][] = ['name' => $name, 'used_by_segments' => (int)($uses[(string)($d['id'] ?? '')] ?? 0), 'included' => (int)($d['included'] ?? 0) === 1];
            }
        }
        return $out;
    }

    /**
     * Trench rows and the BOQ rows generated by the trench rules (item → qty, value), with the order totals.
     *
     * @return array{trench_rows:int, trench_counted:int, contractor_total:float, consultant_total:float, items:array<string, array{qty:float, value:float}>}
     */
    private function snapshot(int $orderId): array
    {
        $order = $this->loadOrder($orderId);
        $rows = $this->trench->listTrenchRows($orderId);
        $stmt = $this->pdo->prepare('SELECT item_code, SUM(quantity) q, SUM(quantity * COALESCE(contractor_unit_price, 0)) v FROM wo_boq_items
            WHERE work_order_id = :id AND source_ref LIKE :pfx GROUP BY item_code ORDER BY item_code');
        $stmt->execute([':id' => $orderId, ':pfx' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $items[(string)$r['item_code']] = ['qty' => round((float)$r['q'], 3), 'value' => round((float)$r['v'], 2)];
        }
        return [
            'trench_rows'      => count($rows),
            'trench_counted'   => count(TrenchCalcEngine::calcRows($rows)),
            'contractor_total' => round((float)$order['contractor_total'], 2),
            'consultant_total' => round((float)$order['consultant_total'], 2),
            'items'            => $items,
        ];
    }

    /** @return array<string, mixed> */
    private function loadOrder(int $orderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM work_orders WHERE id = :id');
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($order)) {
            throw new RuntimeException("الأمر #{$orderId} مش موجود.");
        }
        return $order;
    }

    private function roleOf(int $userId): string
    {
        $stmt = $this->pdo->prepare('SELECT role FROM users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        return (string)($stmt->fetchColumn() ?: 'system');
    }

    /**
     * The before → after table of a run (CLI output, Arabic): rows archived / inserted / updated, every item generated by
     * the trench rules (quantity and value) and the order total.
     *
     * @param array<string, mixed> $report run()
     */
    public static function formatReport(array $report): string
    {
        $n = static fn(float $v, int $d = 2): string => number_format($v, $d, '.', ',');
        $q = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
        $r = $report['result'];
        $L = [];
        $L[] = ($report['mode'] === 'apply' ? 'تطبيق' : 'dry-run (اتحسب واترجع، ولا حاجة اتغيرت)') . " — أمر {$report['wo_number']} (#{$report['order_id']}) — rev {$report['revision']}"
            . ($report['ready'] ? '' : ' — ⚠ الملف مش معتمد للمراجعة الهندسية (ready_for_engineering_review=false)');
        $L[] = sprintf('المقاطع في الملف: A «جاهز» %d (%s م) + B «بضغطة» %d (%s م، مش داخلة في الحساب)', $report['plan']['a'], $n($report['plan']['length_a']), $report['plan']['b'], $n($report['plan']['length_b']));
        $L[] = '';
        $L[] = '| البند | قبل | بعد |';
        $L[] = '|---|---|---|';
        $L[] = '| صفوف الحفر (كلها / داخلة في الحساب) | ' . $report['before']['trench_rows'] . ' / ' . $report['before']['trench_counted'] . ' | ' . $report['after']['trench_rows'] . ' / ' . $report['after']['trench_counted'] . ' |';
        $L[] = '| صفوف اتأرشفت | — | ' . count($r['archived']) . ($r['archived'] !== [] ? ' (#' . implode('، #', array_column($r['archived'], 'id')) . ')' : '') . ' |';
        $L[] = "| صفوف اتضافت A / B | — | {$r['inserted_a']} / {$r['inserted_b']} |";
        $L[] = "| صفوف اتحدّثت / زي ما هي | — | {$r['updated']} / {$r['unchanged']} |";
        $L[] = '| مقاطع مستبعدة بقرار المستخدم (ما اترجعتش) | — | ' . count($r['user_excluded'] ?? []) . ' |';
        $L[] = '| مقاطع عدّلها المستخدم (ما اتكتبش فوقها) | — | ' . count($r['user_edited'] ?? []) . ' |';
        $codes = array_unique(array_merge(array_keys($report['before']['items']), array_keys($report['after']['items'])));
        sort($codes);
        foreach ($codes as $c) {
            $b = $report['before']['items'][$c] ?? null;
            $a = $report['after']['items'][$c] ?? null;
            $L[] = "| {$c} (كمية = قيمة) | " . ($b === null ? '—' : $q($b['qty']) . ' = ' . $n($b['value'])) . ' | ' . ($a === null ? '—' : $q($a['qty']) . ' = ' . $n($a['value'])) . ' |';
        }
        $L[] = '| **إجمالي المقاول للأمر** | ' . $n($report['before']['contractor_total']) . ' | ' . $n($report['after']['contractor_total']) . ' |';
        if ($r['calc'] !== null) {
            $L[] = '';
            $L[] = "إعادة الحساب: {$r['calc']['generated']} بند اتولّد، {$r['calc']['boq_archived']} بند قديم اتأرشف، المراجعة اتنقلت لـ {$r['calc']['review_carried']} وفضلت للمستخدم في {$r['calc']['review_not_carried']}.";
        }
        foreach ($report['documents']['matched'] as $d) {
            $L[] = "مستند مطابق (SHA-256): {$d['name']} = مستند الأمر #{$d['doc_id']}";
        }
        foreach ($report['documents']['unmatched'] as $d) {
            $L[] = "⚠ مستند في الملف مش مرفوع على الأمر (SHA-256 مختلف): {$d['name']}" . ($d['included'] ? '' : ' (مستبدل / مش داخل)') . " — مقاطع منه: {$d['used_by_segments']}";
        }
        foreach ($r['user_excluded'] ?? [] as $u) {
            $L[] = "مستبعد بقرار المستخدم: المقطع {$u['label']} ({$n($u['length_m'])} م، {$u['tier']}) — المستخدم #{$u['archived_by']} أرشف صفه #{$u['original_id']} في {$u['archived_at']}" . ($u['reason'] !== '' ? " (السبب: {$u['reason']})" : '') . ' — ما اترجعش';
        }
        foreach ($report['skipped'] as $s) {
            $L[] = "اتساب: {$s}";
        }
        foreach ($report['warnings'] as $w) {
            $L[] = "تنبيه: {$w}";
        }
        return implode("\n", $L);
    }
}
