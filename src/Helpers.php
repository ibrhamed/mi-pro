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
            require $templatePath;
            return;
        }

        ob_start();
        require $templatePath;
        $content = (string)ob_get_clean();

        $flashes = Security::pullFlashes();
        $currentUser = Auth::user();
        require dirname(__DIR__) . '/templates/layout.php';
    }
}
