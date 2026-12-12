<?php
declare(strict_types=1);

namespace MiPro;

final class Helpers
{
    private static string $configuredBaseUrl = '';
    private static string $appName = 'MI PRO';
    private static string $appSubtitle = 'نظام مقايسات أوامر عمل التوزيع — العقد الموحد';

    /**
     * @param array{name?:string,subtitle?:string,base_url?:string} $appConfig
     */
    public static function init(array $appConfig): void
    {
        if (!empty($appConfig['name'])) {
            self::$appName = (string)$appConfig['name'];
        }
        if (!empty($appConfig['subtitle'])) {
            self::$appSubtitle = (string)$appConfig['subtitle'];
        }
        if (isset($appConfig['base_url'])) {
            self::$configuredBaseUrl = rtrim((string)$appConfig['base_url'], '/');
        }
    }

    public static function appName(): string
    {
        return self::$appName;
    }

    public static function appSubtitle(): string
    {
        return self::$appSubtitle;
    }

    public static function contractorName(): string
    {
        return Env::get('MIPRO_CONTRACTOR_NAME', 'مؤسسة السهلي للمقاولات') ?? 'مؤسسة السهلي للمقاولات';
    }

    public static function contractorNameEn(): string
    {
        return Env::get('MIPRO_CONTRACTOR_NAME_EN', 'Alsahly Contracting Est.') ?? 'Alsahly Contracting Est.';
    }

    /**
     * Tryout-copy banner (docs/PLAN_FINISH_2026-12-08.md, principle ب-1): a fixed orange bar on top of every page, only
     * when MIPRO_ENV_LABEL is set - scripts\Refresh-Tryout.ps1 sets it on the :8087 server, with MIPRO_ENV_REFRESHED_AT
     * = when mi_pro was copied. Live (:8085) and the test server (:8086) do not set it: '' and the page is unchanged.
     */
    public static function envBanner(): string
    {
        if (trim(Env::get('MIPRO_ENV_LABEL')) === '') {
            return '';
        }
        $at = trim(Env::get('MIPRO_ENV_REFRESHED_AT'));
        $text = 'نسخة تجارب — أي تغيير هنا ما بيوصلش للموقع الحقيقي (آخر تحديث: ' . ($at !== '' ? $at : 'غير معروف') . ')';
        return '<div id="mipro-env-banner" role="status" style="position:sticky;top:0;z-index:2147483000;background:#f97316;'
            . 'color:#fff;font-weight:700;text-align:center;padding:8px 12px;font-size:15px;line-height:1.5;'
            . 'box-shadow:0 2px 6px rgba(0,0,0,.25);direction:rtl">' . Security::e($text) . '</div>';
    }

    /**
     * Renders one of the 12 official MI PRO Brand v2 SVG icons.
     */
    public static function icon(string $name, string $class = 'ui-icon'): string
    {
        $safe = preg_replace('/[^a-z0-9_-]/i', '', $name) ?? '';
        if ($safe === '') {
            return '';
        }
        $src = self::asset('svg/icons/' . $safe . '.svg');
        return '<img class="' . Security::e($class) . '" src="' . Security::e($src) . '" alt="" aria-hidden="true" width="18" height="18">';
    }

    public static function basePath(): string
    {
        if (self::$configuredBaseUrl !== '') {
            return self::$configuredBaseUrl;
        }

        if (PHP_SAPI === 'cli-server') {
            return '';
        }

        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(dirname($scriptName), '/');

        return ($dir === '.' || $dir === '\\') ? '' : $dir;
    }

    public static function strLen(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $count = preg_match_all('/./us', $value);
        return $count !== false ? $count : strlen($value);
    }

    public static function strSub(string $value, int $start, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length, 'UTF-8');
        }

        if (preg_match_all('/./us', $value, $matches) !== false) {
            return implode('', array_slice($matches[0], $start, $length));
        }

        return substr($value, $start, $length);
    }

    public static function url(string $path = '/'): string
    {
        $normalized = '/' . ltrim($path, '/');
        return self::basePath() . $normalized;
    }

    public static function asset(string $path): string
    {
        return self::url('/assets/' . ltrim($path, '/'));
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . self::url($path));
        exit;
    }

    /**
     * @return array<int, string>
     */
    public static function allowedStatuses(): array
    {
        return ['review', 'ready', 'approved'];
    }

    /**
     * Label of an order status. `$openBlockers` = RulesEngine::approvalBlockers()['total'] of the order (AG-5): a stored
     * «ready» status with blockers still open is shown as needing review, with the count — the label never says «جاهزة
     * للاعتماد» while «اعتمد» is locked. Null = not known here (lists): the stored status as it is.
     *
     * Batch 29 b-1: `$awaitingDocs` (RulesEngine::isAwaitingDocs: a D-03 empty statement on an order with no document) = the
     * computed status «مستني المستندات» on an open order — the stored status is not changed.
     *
     * @return array{label:string,short:string,class:string}
     */
    public static function statusMeta(?string $status, ?int $openBlockers = null, bool $awaitingDocs = false): array
    {
        if ($awaitingDocs && $status !== 'approved') {
            return [
                'label' => RulesEngine::AWAITING_DOCS_LABEL,
                'short' => RulesEngine::AWAITING_DOCS_LABEL,
                'class' => 'badge-neutral',
            ];
        }
        if ($status === 'ready' && $openBlockers !== null && $openBlockers > 0) {
            return [
                'label' => 'تحتاج مراجعة — بقي ' . $openBlockers . ' مانع',
                'short' => 'للمراجعة',
                'class' => 'badge-review',
            ];
        }
        return match ($status) {
            'review' => [
                'label' => 'تحتاج مراجعة',
                'short' => 'للمراجعة',
                'class' => 'badge-review',
            ],
            'ready' => [
                'label' => 'جاهزة للاعتماد',
                'short' => 'جاهزة',
                'class' => 'badge-ready',
            ],
            'approved' => [
                'label' => 'معتمدة',
                'short' => 'معتمدة',
                'class' => 'badge-approved',
            ],
            default => [
                'label' => 'إنشاء جديد',
                'short' => 'جديد',
                'class' => 'badge-neutral',
            ],
        };
    }

    /**
     * Official SEC Distribution Work Order Types (Appendix A — دليل شغل المقايسات).
     *
     * @return array<string, string>
     */
    public static function commonWoTypes(): array
    {
        return [
            '1'   => '1 — توصيلة عدادات بدون حفرية',
            '2'   => '2 — توصيلة عدادات بحفرية جهد منخفض',
            '3'   => '3 — توصيلة عدادات بمحطة',
            '7'   => '7 — عدادات بشبكة هوائية',
            '16'  => '16 — تمديدات الطلبات الحكومية',
            '17'  => '17 — تنفيذ شبكة بدون عداد بالقطاع الغربي',
            '20'  => '20 — تعزيز شبكات أرضية جهد منخفض',
            '21'  => '21 — تعزيز شبكات أرضية جهد متوسط',
            '22'  => '22 — تعزيز شبكات هوائية جهد منخفض',
            '23'  => '23 — تعزيز شبكات هوائية جهد متوسط',
            '24'  => '24 — تعزيز محطات ومحولات أرضية',
            '25'  => '25 — تعزيز محولات هوائية',
            '26'  => '26 — تركيب أجهزة تعزيز موثوقية الشبكة',
            '29'  => '29 — ربط محطات تحويل',
            '56'  => '56 — إزالة شبكة خطوط هوائية',
            '69'  => '69 — إزالة محطة/محول',
            '73'  => '73 — نقل عداد',
            '74'  => '74 — إزالة عداد',
            '80'  => '80 — إحلال شبكات أرضية ومحطات',
            '81'  => '81 — إحلال شبكات هوائية ومحولات',
            // 85 / 86 / 95 / 140 / 152: أسماؤها من تقرير أولاب (olap_work_orders.wo_type_name، 88 أمر)، والسنة كانت مقلوبة في التصدير («5102م» = 2015م)
            '85'  => '85 — إحلال شبكات أرضية ومحطات 2015م',
            '86'  => '86 — إحلال شبكات هوائية ومحولات 2015م',
            '90'  => '90 — طلبات بدون صكوك (شبكة مع عداد)',
            '91'  => '91 — طلبات بدون صكوك (شبكة بدون عداد)',
            '95'  => '95 — إحلال شبكات أرضية ومحطات 2016م',
            '111' => '111 — إنشاء محطة/محول لمشترك/مشتركين',
            '140' => '140 — رفع مساحي لعام 2012م',
            '152' => '152 — كهربة مزارع بالقطاع الغربي 2015م',
            '334' => '334 — أتمتة معدات',
            '341' => '341 — تعزيز شبكة أرضية ومحطات',
            '342' => '342 — تعزيز شبكة هوائية ومحطات',
            '344' => '344 — تحويل الشبكة من هوائي إلى أرضي',
            '350' => '350 — مشاريع ربط محطات التحويل',
            '360' => '360 — استبدال شبكات',
            '401' => '401 — توصيل عداد بدون حفرية (أرضي/هوائي)',
            '402' => '402 — توصيل عداد بحفرية شبكة أرضية',
            '403' => '403 — توصيل عداد شبكة هوائية LV',
            '404' => '404 — توصيل عداد بمحطة شبكة أرضية MV',
            '405' => '405 — توصيل عداد بمحول شبكة هوائية MV',
            '407' => '407 — إيصال مؤقت (مناسبات)',
            '408' => '408 — إزالة عداد على المشترك',
            '409' => '409 — إزالة/نقل شبكة على المشترك',
            '410' => '410 — إنشاء محطة/محول لمشترك/مشتركين',
            '430' => '430 — مخططات منح وزارة البلدية',
            '432' => '432 — أتمتة الشبكة',
            '434' => '434 — مشروع الأتمتة',
            '440' => '440 — الرفع المساحي',
            '441' => '441 — تعزيز شبكة أرضية ومحطات',
            '442' => '442 — تعزيز شبكة هوائية ومحطات',
            '443' => '443 — المغذيات الإشعاعية',
            '444' => '444 — تحويل الشبكة من هوائي إلى أرضي',
            '450' => '450 — مشاريع ربط محطات التحويل',
            '460' => '460 — استبدال شبكات',
            '465' => '465 — استبدال شبكات التوزيع',
            '466' => '466 — أتمتة شبكات أرضي',
            '470' => '470 — مشاريع التجمعات/القرى',
            '501' => '501 — إزالة عداد (صيانة)',
            '502' => '502 — استبدال عداد (صيانة)',
            '503' => '503 — نقل/فحص/ترقيم/فصل عداد (صيانة)',
            '801' => '801 — تركيب عداد إيصال سريع',
            '802' => '802 — تمديد شبكة أرضية LV إيصال سريع',
            '803' => '803 — تمديد شبكة هوائية LV إيصال سريع',
            '804' => '804 — تركيب محطة أرضية MV إيصال سريع',
            '805' => '805 — تركيب محول هوائي MV إيصال سريع',
            '806' => '806 — إيصال وزارة الإسكان جهد منخفض',
            '810' => '810 — تنفيذ أعمال على حساب المشترك',
            '901' => '901 — إضافة عداد طاقة شمسية',
        ];
    }

    /**
     * Classifies BOQ item matching status against Unified Contract catalog (Executive Spec §5).
     *
     * @param array<string, mixed> $item
     * @return array{label:string,class:string}
     */
    public static function boqMatchMeta(array $item): array
    {
        $cPrice = (float)($item['contractor_unit_price'] ?? 0);
        if ($cPrice <= 0) {
            return ['label' => 'سعر غير موجود', 'class' => 'badge-error'];
        }
        if (($item['price_source'] ?? 'contract') === 'external_supplier') {
            return ['label' => 'مورد خارجي', 'class' => 'badge-review'];
        }
        if (empty($item['contract_item_id'])) {
            return ['label' => 'خارج الكتالوج', 'class' => 'badge-review'];
        }
        $catUnit = trim((string)($item['catalog_unit'] ?? ''));
        $boqUnit = trim((string)($item['unit'] ?? ''));
        if ($catUnit !== '' && $boqUnit !== '' && strcasecmp($catUnit, $boqUnit) !== 0) {
            return ['label' => 'اختلاف الوحدة', 'class' => 'badge-error'];
        }
        return ['label' => 'تطابق كامل', 'class' => 'badge-approved'];
    }

    /**
     * A length / quantity in meters for messages and notes (batch 27b, review L-1: the one helper behind OcrService,
     * RulesEngine, TrenchCalcEngine and DrawingCompare): $decimals places, trailing zeros and a trailing point dropped.
     */
    public static function formatMeters(float $v, int $decimals = 2, string $thousands = ''): string
    {
        return rtrim(rtrim(number_format($v, $decimals, '.', $thousands), '0'), '.');
    }

    /**
     * One CSV row made safe against formula injection (review of 2dec90f2, LOW 1): a text cell that starts with = + - @ or a
     * tab / CR gets a leading «'» so a spreadsheet shows it as text and never runs it; numbers (and numeric text such as
     * «-3.00») are left as they are; null = ''. Used by every CSV export (/catalog/export, /contracts/export).
     *
     * @param array<int|string, mixed> $row
     * @return list<string>
     */
    public static function csvSafeRow(array $row): array
    {
        $out = [];
        foreach ($row as $v) {
            if ($v === null) {
                $out[] = '';
                continue;
            }
            if (is_int($v) || is_float($v) || is_bool($v)) {
                $out[] = (string)$v;
                continue;
            }
            $s = (string)$v;
            $out[] = ($s !== '' && !is_numeric($s) && strpbrk($s[0], "=+-@\t\r") !== false) ? "'" . $s : $s;
        }
        return $out;
    }

    public static function formatMoney(float|string|null $amount): string
    {
        return number_format((float)($amount ?? 0), 2, '.', ',') . ' ر.س';
    }

    /**
     * Display-only formatting for SEC/SAP material codes so 7-digit numeric codes (e.g. 8114004)
     * render consistently with a leading zero (08114004) across screens without altering stored values.
     */
    public static function formatMaterialCode(?string $code): string
    {
        $c = trim((string)($code ?? ''));
        if ($c === '') {
            return '—';
        }
        if (preg_match('/^\d{7}$/', $c) === 1) {
            return '0' . $c;
        }
        return $c;
    }

    /**
     * B7 (UI_UX_AUDIT): one digit system in MI PRO — Western 0-9. Arabic-Indic (٠-٩) and Eastern Arabic-Indic (۰-۹)
     * digits become 0-9, and the Arabic decimal / thousands separators become «.» / «,». Used on every request input
     * (public/index.php) so a value typed on an Arabic keyboard is stored and computed like one typed in Western digits.
     */
    public static function westernDigits(string $value): string
    {
        static $map = [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ];
        return strtr($value, $map);
    }

    /**
     * Applies westernDigits() to every string of a request array (recursively). Password fields are left exactly as
     * typed: they are secrets compared byte for byte, never numbers.
     *
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    public static function westernDigitsInput(array $input): array
    {
        foreach ($input as $k => $v) {
            if (is_string($k) && str_contains(strtolower($k), 'password')) {
                continue;
            }
            if (is_array($v)) {
                $input[$k] = self::westernDigitsInput($v);
            } elseif (is_string($v)) {
                $input[$k] = self::westernDigits($v);
            }
        }
        return $input;
    }

    /**
     * The ONE server-side check of a number the user typed (forms: quantities, prices, lengths, counts, amounts).
     * The numeric fields are type="text" (B7), so the browser no longer rejects «12abc» / «1,2,3» / «-5»: this does.
     * Accepted: Western or Arabic-Indic digits, one decimal point, and thousands separators only in groups of three
     * («1,250.5»), a trailing point («5.» = 5), an optional «ر.س» / «SAR» suffix. Rejected with a clear Arabic message (InvalidArgumentException):
     * letters or other symbols, misplaced or ambiguous separators («1,2,3», «12,34», «12،5», «1 250»), a negative value unless $allowNegative, a
     * fraction where $integer. Blank = NULL (the caller decides whether the field is required). The conversion itself
     * is CalculationEngine::parseNullableNumber (no second parser).
     *
     * @throws \InvalidArgumentException
     */
    public static function parseUserNumber(mixed $raw, string $label, bool $allowNegative = false, bool $integer = false): ?float
    {
        if ($raw === null) {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $raw = is_float($raw) && is_finite($raw) ? rtrim(rtrim(sprintf('%.6F', $raw), '0'), '.') : (string)$raw;
        }
        if (!is_string($raw)) {
            throw new \InvalidArgumentException("قيمة «{$label}» غير صحيحة — اكتب رقماً.");
        }
        $s = trim(str_replace(['ر.س', 'SAR', "\u{00A0}"], ['', '', ' '], self::westernDigits($raw)));
        if ($s === '') {
            return null;
        }
        $shown = self::strSub(trim($raw), 0, 30);
        if (preg_match('/^[+-]?(?:(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d*)?|\.\d+)$/', $s) !== 1) {
            throw new \InvalidArgumentException("قيمة «{$label}» غير صحيحة («{$shown}»): اكتب رقماً فقط مثل 1250.5 أو 1,250.5 — بدون حروف أو رموز، وفاصل الآلاف (,) كل 3 أرقام فقط.");
        }
        $n = CalculationEngine::parseNullableNumber($s);
        if ($n === null) {
            throw new \InvalidArgumentException("قيمة «{$label}» غير صحيحة («{$shown}») — اكتب رقماً.");
        }
        if ($n < 0 && !$allowNegative) {
            throw new \InvalidArgumentException("قيمة «{$label}» لا يمكن أن تكون سالبة («{$shown}»).");
        }
        if ($integer && abs($n - round($n)) > 0.0000001) {
            throw new \InvalidArgumentException("قيمة «{$label}» يجب أن تكون عدداً صحيحاً بدون كسور («{$shown}»).");
        }
        return $n;
    }

    /**
     * The ONE server-side check of a date the user typed (date fields are type="text" YYYY-MM-DD since B2/B7).
     * Blank = NULL; anything else must be a real calendar date YYYY-M-D (checkdate: «2026-02-30» is rejected), returned
     * zero-padded («2026-1-6» → «2026-01-06»), else InvalidArgumentException with a clear Arabic message — never silently
     * stored as NULL.
     *
     * @throws \InvalidArgumentException
     */
    public static function parseUserDate(mixed $raw, string $label): ?string
    {
        $s = trim(self::westernDigits((string)($raw ?? '')));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 1900 || (int)$m[1] > 2200) {
            $shown = self::strSub(trim((string)$raw), 0, 30);
            throw new \InvalidArgumentException("تاريخ «{$label}» غير صحيح («{$shown}»): اكتبه بالشكل YYYY-MM-DD (سنة-شهر-يوم) وتاريخاً موجوداً فعلاً، مثل 2026-12-06.");
        }
        return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
    }

    public static function formatDateTime(?string $dateTime): string
    {
        if ($dateTime === null || $dateTime === '') {
            return '—';
        }

        $ts = strtotime($dateTime);
        if ($ts === false) {
            return $dateTime;
        }

        return date('Y-m-d H:i', $ts);
    }

    // -----------------------------------------------------------------------------------------------------------------
    // Batch 28b (owner 2026-12-10 «في حاجات المفروض تبقى وتفضل في الباك اند، المستخدم لما بيشوفها بيتلخبط»): what the
    // employee sees is the item, quantity, price, total and plain warnings; rule codes, hashes, tiers, reader stamps and
    // source refs stay in the data and show ONLY to the owner / developer roles, inside a closed «تفاصيل فنية».
    // Display only: nothing here reads or changes a number.
    // -----------------------------------------------------------------------------------------------------------------

    /**
     * A finding whose stored title / message is technical: the plain text the employee sees instead (null = keep the
     * stored text through plain()). '' as message = no message line. One place for every screen (order, /today, radar).
     *
     * @var array<string, array{0:?string, 1:?string}>
     */
    public const RULE_PLAIN = [
        // rules that could not run for lack of inputs: ONE «ناقص» line, never «ما اتفحصتش» / «القاعدة محتاجة مدخلات»
        'S1-DRAWING' => ['ناقص: ارفع المخطط', ''],
        'D-10'       => ['ناقص: أدخل عدد مسارات الجهد المتوسط المختبرة من الكروكي', null], // its message stays (codes stripped)
        'V-24'       => ['نهايات الجهد المنخفض مش متكافئة مع الأطراف الموصّلة', null],
        'V-29'       => ['بنود متلازمة ناقصة', null],
        'V-44'       => [null, 'فيه صفوف حفر من ملف مراجعة مش معتمد للمراجعة الهندسية، أو مقاطع مش داخلة في الحساب — راجعها في تبويب الحفريات قبل الاعتماد.'],
        'V-46'       => [null, 'فيه صفوف حفر اتقرت بنسخة قديمة من قارئ المخطط وأرقامها متسابة زي ما هي — أعد استخراجها من المخطط (النسخة الأحدث).'],
        'V-47'       => ['بند معدّل يدوياً والحساب الآلي بيطلع قيمة تانية (اليدوي يحكم)', null],
        'V-49'       => ['كابل غير مخطط: بند تمديده ما بيتحسبش', null],
    ];

    /**
     * Source file / source key → the human name the employee sees («من …»). A key matches a WHOLE token of the raw value
     * (letters / digits on both sides break it: «translab», «Sapphire», «packaged_cable» match nothing); first match wins,
     * so the drawing comes before the sketch. «ocr» is not here: it names the attached document by its doc_type
     * (sourceName's $docType), else the neutral «من المستندات المرفقة» — never «الكروكي» by guess (review 28b M4).
     *
     * @var array<string, string>
     */
    public const SOURCE_NAMES = [
        'موقف_أوامر_عمل_مقاول.xlsx'   => 'من تقرير أولاب الرسمي',
        'موقف_أوامر_عمل_مقاول'        => 'من تقرير أولاب الرسمي',
        'موقف أوامر عمل مقاول'        => 'من تقرير أولاب الرسمي',
        'olap'                        => 'من تقرير أولاب الرسمي',
        'أولاب'                       => 'من تقرير أولاب الرسمي',
        'مراجعة_مقايسات_التوزيع.xlsx' => 'من ملف مراجعة المقايسات',
        'مراجعة_مقايسات_التوزيع'      => 'من ملف مراجعة المقايسات',
        'المخطط'                      => 'من المخطط',
        'drawing'                     => 'من المخطط',
        'drawing_reader'              => 'من المخطط',
        'reader'                      => 'من المخطط',
        'الكروكي'                     => 'من الكروكي',
        'sketch'                      => 'من الكروكي',
        'بيان المستودع'               => 'من بيان المستودع',
        'warehouse'                   => 'من بيان المستودع',
        'شهادة المختبر'               => 'من شهادة المختبر',
        'lab'                         => 'من شهادة المختبر',
        'قائمة المواد'                => 'من قائمة المواد',
        'materials_list'              => 'من قائمة المواد',
        'package'                     => 'من قائمة المواد',
        'صرفية'                       => 'من صرفية SAP',
        'sap'                         => 'من صرفية SAP',
        'sap_excel'                   => 'من صرفية SAP',
        'uds'                         => 'من UDS الفعلية',
        'calc_excel'                  => 'من ملف حساب الكميات',
        'qty_calc_excel'              => 'من ملف حساب الكميات',
        'حصر'                         => 'من ملف حساب الكميات',
        'rules'                       => 'محسوب من صفوف الحفر',
        'قاعدة'                       => 'محسوب من صفوف الحفر',
        'site_question'               => 'من أسئلة الموقع',
        'manual'                      => 'إدخال يدوي',
        'يدوي'                        => 'إدخال يدوي',
    ];

    /** Signed-in user may see the technical details («تفاصيل فنية»): the rules-management permission (admin, rule_owner). */
    public static function canSeeTech(): bool
    {
        return Auth::can('rules.manage');
    }

    /**
     * The message as the signed-in user should read it: raw for canSeeTech(), plain() for everyone else (flash, JSON
     * errors). A message that was only codes becomes a plain sentence ($fallback), never «—» or an empty line.
     */
    public static function userText(?string $message, string $fallback = 'فيه مانع، راجع تبويب المراجعة'): string
    {
        return self::canSeeTech() ? (string)$message : self::plain($message, $fallback);
    }

    /**
     * The human name of a source («من المخطط», «من تقرير أولاب الرسمي», …); unknown → «من مستندات الأمر». «ocr» = read
     * from an attached document: «من <نوع المستند>» when the row's document type is known, else «من المستندات المرفقة».
     */
    public static function sourceName(?string $raw, ?string $docType = null): string
    {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return '';
        }
        $has = static fn(string $needle): bool => preg_match('/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/iu', $raw) === 1;
        foreach (self::SOURCE_NAMES as $needle => $name) {
            if ($has($needle)) {
                return $name;
            }
        }
        if ($has('ocr')) {
            $type = trim((string)$docType);
            return $type !== '' && isset(DocumentRepository::DOC_TYPES[$type]) && $type !== 'other'
                ? 'من ' . trim((string)preg_replace('/\s*\(.*\)\s*$/u', '', DocumentRepository::DOC_TYPES[$type]))
                : 'من المستندات المرفقة';
        }
        return 'من مستندات الأمر';
    }

    /**
     * The rule / finding / question codes plain() takes out of a text: the exact list (RuleRegistry ids + their aliases,
     * the site-question ids, the finding codes RulesEngine emits, RULE_PLAIN) — never a look-alike such as N-1, C-01.
     *
     * @return list<string>
     */
    public static function knownCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            $codes = array_merge(RuleRegistry::knownCodes(), array_keys(self::RULE_PLAIN), self::FINDING_CODES,
                array_map(static fn(array $q): string => (string)$q[0], SiteQuestionService::DEFAULT_QUESTIONS));
            $codes = array_values(array_unique(array_filter($codes, static fn(string $c): bool => preg_match('/^[A-Z][A-Z0-9]*-\d/', $c) === 1)));
            usort($codes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        }
        return $codes;
    }

    /** Finding codes RulesEngine emits that are not RuleRegistry ids / aliases (the quoted codes in src/ outside RuleRegistry::knownCodes(), 2026-12-10). */
    public const FINDING_CODES = ['D-02A', 'D-02B', 'D-02D', 'D-03A', 'D-03B', 'D-03C', 'D-08', 'D-17', 'D-17M', 'D-18', 'D-19A', 'D-19B', 'V-40', 'V-41', 'V-50', 'V-51', 'V-52'];
    /**
     * Plain-language text for the employee: the KNOWN rule / finding / question codes (knownCodes(), exact tokens — N-1,
     * C-01 or an item code stay), RN-0xx, § marks, hashes, the internal file names and import notes are taken out; OLAP →
     * «أولاب», «المحرك» → «الحساب الآلي». Numbers, item codes and words stay; «—» (no value) stays «—». When nothing is
     * left of a non-empty text, $fallback is returned.
     */
    public static function plain(?string $text, string $fallback = ''): string
    {
        $t = trim((string)$text);
        if ($t === '' || $t === '—') {
            return $t;
        }
        $t = preg_replace('/\s*sha256:[0-9a-f]+/iu', '', $t) ?? $t;
        $t = str_replace(['موقف_أوامر_عمل_مقاول.xlsx', 'مراجعة_مقايسات_التوزيع.xlsx'], ['تقرير أولاب الرسمي', 'ملف مراجعة المقايسات'], $t);
        // internal annotations: [migration 011: …], [P0-2: …], (CONFLICTS_LEDGER L-09), ready_for_…=false
        $t = preg_replace('/\s*\[[^\]]*(?:migration|P\d-\d|LEDGER|ADR-)[^\]]*\]/iu', '', $t) ?? $t;
        $t = preg_replace('/\s*\([^)]*LEDGER[^)]*\)/iu', '', $t) ?? $t;
        $t = preg_replace('/\s*\(\s*[a-z_]+=[a-z0-9_]+\s*\)/iu', '', $t) ?? $t;
        // «migration 011» → «تحديث بيانات» (the space / text after it stays)
        $t = preg_replace('/\b(?:data\.)?migrations?(?:[_\s-]*\d+)?\b/iu', 'تحديث بيانات', $t) ?? $t;
        $t = preg_replace('/أولاب\s*\(\s*OLAP\s*\)/u', 'أولاب', $t) ?? $t;
        $t = preg_replace('/\(\s*OLAP\s*\)/u', '(أولاب)', $t) ?? $t;
        $t = str_replace(['OLAP', 'المحرك'], ['أولاب', 'الحساب الآلي'], $t);
        $t = self::stripCodes($t);
        return $t !== '' ? $t : $fallback;
    }

    /**
     * Only the known rule codes (knownCodes(), RN-0xx, a range, a «§ n») and the brackets / separators they leave are
     * taken out; nothing else is rewritten. For data the employee reads as it is (the drawing evidence, review 28b LOW-4)
     * that carries a rule citation, e.g. «(طرف المشترك على أمر العدادات، RN-038)».
     */
    public static function stripCodes(?string $text): string
    {
        $t = trim((string)$text);
        if ($t === '' || $t === '—') {
            return $t;
        }
        // the known codes (and RN-0xx), a range «D-01..D-07», an «§ 3» after one; one separator next to a code goes with it
        $one = '(?:' . implode('|', array_map(static fn(string $c): string => preg_quote($c, '/'), self::knownCodes())) . '|RN-\d{1,3}[A-Z]?)(?:\s*§\s*[\d.]+)?';
        $code = '(?<![\w\-\/.])' . $one . '(?:\s*(?:\.\.|…)\s*' . $one . ')?(?![\w\-])';
        $t = preg_replace(['/' . $code . '\s*[—–·:]\s*/u', '/\s*[—–·:]\s*' . $code . '/u', '/' . $code . '/u'], '', $t) ?? $t;
        $t = preg_replace('/§\s*[\d.]+/u', '', $t) ?? $t;
        // tidy what the removals left: empty / separator-only brackets, dangling separators and words («—» kept)
        for ($i = 0; $i < 3; $i++) {
            $t = preg_replace('/[\(\[]\s*[\/،,·—–\-:|\s]*[\)\]]/u', '', $t) ?? $t;
            $t = preg_replace('/([\(\[])\s*[\/،,·—–:|]+\s*/u', '$1', $t) ?? $t;
            $t = preg_replace('/\s*[\/،,·—–:|]+\s*([\)\]])/u', '$1', $t) ?? $t;
            $t = preg_replace('/(?<![\p{L}])(?:تحت بوابة|بوابة|المرجع|القاعدة|قاعدة)\s*:?\s*(?=$|[.)\]·—])/u', '', $t) ?? $t;
            $t = preg_replace('/^\s*[\/،,·:|.]+\s*/u', '', $t) ?? $t;
            $t = preg_replace('/\s*[\/،,·:|]+\s*$/u', '', $t) ?? $t;
            $t = preg_replace('/\s*·\s*(?:·\s*)+/u', ' · ', $t) ?? $t;
            $t = preg_replace('/\s*\/\s*(?:\/\s*)+/u', ' / ', $t) ?? $t;
            $t = preg_replace(['/([\(\[])\s+/u', '/\s+([\)\]])/u', '/\|\s*·\s*/u'], ['$1', '$1', '| '], $t) ?? $t;
        }
        return trim(preg_replace('/\s{2,}/u', ' ', $t) ?? $t);
    }

    /** The title the employee sees for a finding (RULE_PLAIN first, else the stored title made plain; never empty). */
    public static function ruleTitle(string $code, ?string $title): string
    {
        // batch 32 (G3): a stored title that is already a plain «ناقص:» line (S1-DRAWING with a sketch on the order) is shown
        // as it is — RULE_PLAIN's generic line would say «ارفع المخطط» while the sketch is there
        if (isset(self::RULE_PLAIN[$code]) && str_starts_with(trim((string)$title), 'ناقص:')) {
            return trim((string)$title);
        }
        $mapped = self::RULE_PLAIN[$code][0] ?? null;
        return $mapped ?? self::plain($title, 'تنبيه محتاج مراجعة');
    }

    /**
     * The message the employee sees for a finding ('' = the finding has no message). A message that was only codes falls
     * back to ruleTitle(), never to an empty line.
     */
    public static function ruleMessage(string $code, ?string $message, ?string $title = null): string
    {
        $mapped = self::RULE_PLAIN[$code][1] ?? null;
        if ($mapped !== null) {
            return $mapped;
        }
        return trim((string)$message) === '' ? '' : self::plain($message, self::ruleTitle($code, $title));
    }
    /**
     * The closed «تفاصيل فنية» box: rendered ONLY for canSeeTech() (owner / developer); '' for every other role.
     * $rows = label => value (string or list of strings); empty values are skipped, a list without labels is allowed.
     *
     * @param array<int|string, string|int|float|null|list<string>> $rows
     */
    public static function techDetails(array $rows, string $class = ''): string
    {
        if (!self::canSeeTech()) {
            return '';
        }
        $items = '';
        foreach ($rows as $label => $value) {
            $vals = is_array($value) ? $value : [$value];
            $vals = array_values(array_filter(array_map(static fn($v): string => trim((string)$v), $vals), static fn(string $v): bool => $v !== ''));
            if ($vals === []) {
                continue;
            }
            $items .= '<li>' . (is_string($label) ? '<span class="tech-k">' . Security::e($label) . ':</span> ' : '')
                . implode(' · ', array_map(static fn(string $v): string => '<span class="tech-v" dir="auto">' . Security::e($v) . '</span>', $vals)) . '</li>';
        }
        if ($items === '') {
            return '';
        }
        return '<details class="tech-details no-print' . ($class !== '' ? ' ' . Security::e($class) : '') . '" data-tech-details>'
            . '<summary>تفاصيل فنية</summary><ul>' . $items . '</ul></details>';
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function render(string $template, array $data = [], bool $useLayout = true): void
    {
        $templatePath = dirname(__DIR__) . '/templates/' . $template . '.php';
        if (!is_file($templatePath)) {
            http_response_code(500);
            echo 'Template not found.';
            exit;
        }

        extract($data, EXTR_SKIP);

        if (!$useLayout) {
            if (self::canSeeTech()) {
                require $templatePath;
                return;
            }
            ob_start();
            require $templatePath;
            echo self::stripHtmlComments((string)ob_get_clean());
            return;
        }

        ob_start();
        require $templatePath;
        $content = (string)ob_get_clean();

        $flashes = Security::pullFlashes();
        $currentUser = Auth::user();
        if (self::canSeeTech()) {
            require dirname(__DIR__) . '/templates/layout.php';
            return;
        }
        // batch 28b: the template notes (HTML comments: rule codes, spec sections) are not sent to the employee's browser
        ob_start();
        require dirname(__DIR__) . '/templates/layout.php';
        echo self::stripHtmlComments((string)ob_get_clean());
    }

    /** Drops HTML comments (never conditional «<!--[if» ones) — template notes stay in the source, not in the page. */
    public static function stripHtmlComments(string $html): string
    {
        return preg_replace('/<!--(?!\[).*?-->/su', '', $html) ?? $html;
    }
}
