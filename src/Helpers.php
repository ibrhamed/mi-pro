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
     * @return array{label:string,short:string,class:string}
     */
    public static function statusMeta(?string $status): array
    {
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
            '90'  => '90 — طلبات بدون صكوك (شبكة مع عداد)',
            '91'  => '91 — طلبات بدون صكوك (شبكة بدون عداد)',
            '111' => '111 — إنشاء محطة/محول لمشترك/مشتركين',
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

    public static function formatMoney(float|string|null $amount): string
    {
        return number_format((float)($amount ?? 0), 2, '.', ',') . ' ر.س';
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
