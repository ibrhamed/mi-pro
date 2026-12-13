<?php
declare(strict_types=1);

/**
 * MI PRO - Front Controller & Router (Tasks 1–8)
 * Supports both Apache (.htaccess) and PHP built-in server (php -S localhost:8000 -t public public/index.php).
 */

if (PHP_SAPI === 'cli-server') {
    $requestedPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $publicRoot = realpath(__DIR__);
    $requestedFile = realpath(__DIR__ . $requestedPath);
    if (
        $publicRoot !== false
        && $requestedFile !== false
        && str_starts_with($requestedFile, $publicRoot . DIRECTORY_SEPARATOR)
        && is_file($requestedFile)
    ) {
        return false;
    }
}

$rootDir = dirname(__DIR__);
require_once $rootDir . '/src/bootstrap.php';
\MiPro\ErrorHandling::configure($rootDir); // P1-7: no PHP errors printed into pages in production; logged instead

use MiPro\AuditLogger;
use MiPro\Auth;
use MiPro\BackupService;
use MiPro\BoqChangeGuard;
use MiPro\BoqPreparationService;
use MiPro\BoqRepository;
use MiPro\CalculationEngine;
use MiPro\CatalogRepository;
use MiPro\DashboardRepository;
use MiPro\Database;
use MiPro\DocumentRepository;
use MiPro\DrawingCompare;
use MiPro\DrawingReader;
use MiPro\ExcelParserService;
use MiPro\ExportService;
use MiPro\Helpers;
use MiPro\IntakeService;
use MiPro\LearningService;
use MiPro\LifecycleRepository;
use MiPro\OcrService;
use MiPro\OlapReportImporter;
use MiPro\OrderFrameChecks;
use MiPro\PricingService;
use MiPro\RowArchive;
use MiPro\RuleRegistry;
use MiPro\RulesEngine;
use MiPro\SapRepository;
use MiPro\Security;
use MiPro\SimpleXlsx;
use MiPro\SiteQuestionService;
use MiPro\SmartSuggestionEngine;
use MiPro\SubmissionPackDataBuilder;
use MiPro\TrenchCalcEngine;
use MiPro\WorkOrderRepository;

$configPath = is_file($rootDir . '/config/config.php')
    ? $rootDir . '/config/config.php'
    : $rootDir . '/config/config.example.php';

/** @var array{app:array<string,mixed>,db:array<string,mixed>} $config */
$config = require $configPath;

// timezone: set once for web and CLI in src/bootstrap.php (config app.timezone)
Helpers::init($config['app']);
// batch 9 review MED-3 (fail-closed): the tryout copy (MIPRO_ENV_LABEL or port 8087) never runs on the live database —
// a server started without MIPRO_DB_NAME falls back to mi_pro (config.php) and would write there with no banner
if ((trim(\MiPro\Env::get('MIPRO_ENV_LABEL')) !== '' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 8087)
    && strtolower(trim((string)($config['db']['name'] ?? ''))) === 'mi_pro') {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'نسخة التجارب متوصّلة بقاعدة الموقع الحقيقي (mi_pro)، فاترفض التشغيل. شغّلها من scripts/Refresh-Tryout.ps1.';
    exit;
}
Security::startSession();
Security::sendHeaders();
// B7: Western digits (0-9) only — whatever keyboard the user typed on (passwords untouched).
$_POST = Helpers::westernDigitsInput($_POST);
$_GET = Helpers::westernDigitsInput($_GET);

// Normalize request path relative to base path
$rawPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$basePath = Helpers::basePath();
if ($basePath !== '' && str_starts_with($rawPath, $basePath)) {
    $routePath = substr($rawPath, strlen($basePath));
} else {
    $routePath = $rawPath;
}
$routePath = '/' . trim($routePath, '/');
if ($routePath !== '/') {
    $routePath = rtrim($routePath, '/');
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Connect to MySQL
try {
    $pdo = Database::connect($config['db']);
} catch (Throwable $e) {
    // review of batch 2: the PDO / driver message (host, user, SQLSTATE) goes to the PHP error log only, never to the page
    error_log('MI PRO DB connect error: ' . get_class($e) . ': ' . $e->getMessage()
        . ($e->getPrevious() !== null ? ' | ' . get_class($e->getPrevious()) . ': ' . $e->getPrevious()->getMessage() : '') . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>خطأ في الاتصال — ' . Security::e(Helpers::appName()) . '</title>'
        . '<style>body{font-family:Tahoma,Arial,sans-serif;background:#f4f6f9;color:#1e293b;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:1rem;}'
        . '.box{background:#fff;border:1px solid #e2e8f0;border-radius:12px;max-width:520px;padding:2rem;box-shadow:0 4px 16px rgba(15,23,42,.06);}'
        . 'h1{margin:0 0 .75rem;color:#b91c1c;font-size:1.25rem;}p{margin:0 0 .75rem;line-height:1.7;color:#475569;}code{background:#f1f5f9;padding:.15rem .4rem;border-radius:4px;}</style></head>'
        . '<body><div class="box"><h1>تعذر الاتصال بقاعدة البيانات</h1>'
        . '<p>النظام مش قادر يوصل لقاعدة البيانات دلوقتي. حاول تاني بعد شوية، ولو اتكرر بلّغ مسؤول النظام (التفاصيل في سجل الأخطاء).</p>'
        . '</div></body></html>';
    exit;
}

$woRepo      = new WorkOrderRepository($pdo);
$catalogRepo = new CatalogRepository($pdo);
$pricingSvc  = new PricingService($catalogRepo);
$boqRepo     = new BoqRepository($pdo);
$docRepo     = new DocumentRepository($pdo, $rootDir);
$excelParser = new ExcelParserService($pdo, $catalogRepo, $boqRepo);
$ocrService  = new OcrService($pdo);
$rulesEngine = new RulesEngine($pdo);
$ruleRegistry = new RuleRegistry($pdo);
$ruleRegistry->ensureSeeded();
$trenchCalc  = new TrenchCalcEngine($pdo, $catalogRepo, $boqRepo);
$frameChecks = new OrderFrameChecks($pdo); // RN-061 §5: the review markers of the output frames (+ the approval gate)
$sapRepo     = new SapRepository($pdo);
$auditLogger = new AuditLogger($pdo);
$lifecycleRp = new LifecycleRepository($pdo);
$backupSvc   = new BackupService($pdo, $config['db'], $rootDir);
$dashRepo    = new DashboardRepository($pdo);
$smartEngine = new SmartSuggestionEngine($pdo, $catalogRepo, $boqRepo, $auditLogger);
$siteQService = new SiteQuestionService($pdo, $catalogRepo, $boqRepo, $auditLogger);
$siteQService->ensureSeeded();
$learningSvc  = new LearningService($pdo, $auditLogger);
$learningSvc->ensureSeeded();
$prepService = new BoqPreparationService($pdo, $docRepo, $excelParser, $ocrService, $trenchCalc, $boqRepo, $rulesEngine, $auditLogger, $smartEngine);
$intakeSvc   = new IntakeService($pdo, $rootDir, $woRepo, $docRepo, $excelParser, $ocrService, $prepService);

// B6: sidebar «عملي اليوم» badge = the same «تحتاج قرارك» count as the /today headline (one definition).
$reviewBadgeCount = $dashRepo->countNeedDecision();
// 1.11 (USER_INPUT_AUDIT #1): the intake «رقم أمر العمل» field is shown only after an intake whose files did not reveal
// the number (the number normally comes from the file names / PDF content + the OLAP match).
$intakeNeedsNumber = !empty($_SESSION['intake_need_wo_number']);
$renderPage = static function (string $tpl, array $data, string $activeNav = 'orders') use ($reviewBadgeCount, $intakeNeedsNumber): void {
    $data['activeNav'] = $activeNav;
    $data['reviewBadgeCount'] = $reviewBadgeCount;
    $data['intakeNeedsNumber'] = $intakeNeedsNumber;
    Helpers::render($tpl, $data);
};

// A database error (PDOException — it extends RuntimeException) is never shown to the user: the SQLSTATE / SQL text goes
// to the PHP error log, the user gets a generic Arabic message. Domain errors (RuntimeException etc.) keep their message.
$flashDbError = static function (PDOException $e, string $context, string $prefix = ''): void {
    error_log('MI PRO DB error [' . $context . ']: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    Security::flash('error', $prefix . 'حصل خطأ في قاعدة البيانات وما اتحفظش التغيير. حاول تاني، ولو اتكرر بلّغ مسؤول النظام (التفاصيل في سجل الأخطاء).');
};

$requirePostCsrf = static function (string $fallbackRedirect): void {
    $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
    if (!Security::verifyCsrf($csrf)) {
        Security::flash('error', 'انتهت صلاحية رمز الحماية (CSRF). يرجى المحاولة مرة أخرى.');
        Helpers::redirect($fallbackRedirect);
    }
};

// A number the user typed in a form field (Helpers::parseUserNumber — the one server-side check): blank → $default,
// a bad value («12abc», «1,2,3», a negative where not allowed) → flash message with the field name, nothing saved.
$postNumber = static function (string $field, string $label, string $redirect, ?float $default = null, bool $allowNegative = false, bool $integer = false): ?float {
    try {
        return Helpers::parseUserNumber($_POST[$field] ?? null, $label, $allowNegative, $integer) ?? $default;
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect($redirect);
    }
};

// 1.11 (USER_INPUT_AUDIT #12): after a catalog price change, the rows of THAT item in open 2026-priced orders that still
// carry the old catalog price are repriced automatically (BoqRepository::repriceOrderForCatalogChanges: hand-set /
// V-26 prices and an empty new price are kept and reported, approved orders never touched). One transaction and one
// audit event (before / after per row) per order. The «إعادة تسعير» buttons stay (owner decision RN-017 item 3).
// Returns [success text to append, error text or ''] — a failed order is reported, never swallowed.
$autoRepriceForCatalog = static function (array $changes) use ($boqRepo, $rulesEngine, $auditLogger): array {
    if ($changes === []) {
        return ['', ''];
    }
    $orders = 0;
    $rows = 0;
    $manual = 0;
    $noPrice = 0;
    $failed = [];
    foreach ($boqRepo->findOpenOrdersForCatalogChanges($changes) as $woId => $order) {
        try {
            $res = $boqRepo->repriceOrderForCatalogChanges($woId, $changes, static function (array $r) use ($auditLogger, $woId): void {
                $auditLogger->log($woId, 'boq.repriced', Auth::user()['id'] ?? null, Auth::role(), $r['before'], $r['after'],
                    "إعادة تسعير تلقائية بعد تعديل كتالوج العقد (قائمة {$r['year']}): {$r['updated']} صف للبند المعدّل فقط");
            });
            if ($res['updated'] > 0) {
                $rulesEngine->evaluate($woId);
                $orders++;
                $rows += $res['updated'];
            }
            $manual += $res['skipped_manual'];
            $noPrice += $res['skipped_no_price'];
        } catch (Throwable $e) {
            error_log('MI PRO catalog reprice error [order ' . $woId . ']: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $failed[] = (string)($order['wo_number'] ?? $woId);
        }
    }
    $ok = $orders > 0 ? " وأُعيد تسعير {$rows} صف في {$orders} أمر مفتوح (صفوف البند المعدّل اللي كانت على سعر الكتالوج القديم بس)." : '';
    if ($manual > 0) {
        $ok .= " واتساب {$manual} صف بسعر مختلف عن الكتالوج القديم (يدوي / تصحيح) من غير تغيير.";
    }
    if ($noPrice > 0) {
        $ok .= " و{$noPrice} صف ما اتغيرش لأن السعر الجديد فاضي أو صفر.";
    }
    $err = $failed === [] ? '' : 'اتحفظ الكتالوج، لكن إعادة تسعير الأوامر دي فشلت وما اتغيرش فيها أي سعر: ' . implode('، ', $failed)
        . ' — استخدم زرار «إعادة تسعير» في الأمر، ولو اتكرر بلّغ مسؤول النظام (التفاصيل في سجل الأخطاء).';
    return [$ok, $err];
};

$sendXlsxDownload = static function (string $filename, string $binary): never {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . strlen($binary));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $binary;
    exit;
};

// -------------------------------------------------------------------------
// Owner quick sign-in (B-006): POST with CSRF, from this machine only — anything else is 403
// -------------------------------------------------------------------------
if ($routePath === '/login/owner') {
    $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
    if ($method !== 'POST' || !Auth::isOwnerQuickLoginAllowed($_SERVER) || !Security::verifyCsrf($csrf) || !Auth::signInOwner($pdo)) {
        http_response_code(403);
        echo 'الدخول السريع غير مسموح.';
        exit;
    }
    $auditLogger->log(null, 'auth.owner_quick_login', (int)Auth::user()['id'], Auth::role(), null,
        ['host' => (string)$_SERVER['HTTP_HOST'], 'ip' => (string)$_SERVER['REMOTE_ADDR']], 'دخول سريع للمالك من الجهاز نفسه');
    Helpers::redirect(Auth::mustChangePassword() ? '/account/password' : '/orders');
}

// -------------------------------------------------------------------------
// Public Route: Login (/login)
// -------------------------------------------------------------------------
if ($routePath === '/login') {
    if (Auth::check()) {
        Helpers::redirect('/orders');
    }

    $error = null;
    $oldUsername = '';

    if ($method === 'POST') {
        $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
        $oldUsername = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if (!Security::verifyCsrf($csrf)) {
            $error = 'انتهت صلاحية الجلسة (رمز الحماية غير صالح). يرجى المحاولة مرة أخرى.';
        } elseif ($oldUsername === '' || $password === '') {
            $error = 'يرجى إدخال اسم المستخدم وكلمة المرور.';
        } elseif (($lockSeconds = Auth::loginLockSeconds($pdo, $oldUsername, Auth::clientIp())) > 0) {
            // locked: the password is not even checked
            $error = 'محاولات دخول غلط كتير. جرّب تاني بعد ' . (int)ceil($lockSeconds / 60) . ' دقيقة.';
        } elseif (Auth::attempt($pdo, $oldUsername, $password)) {
            Auth::clearLoginFailures($pdo, $oldUsername, Auth::clientIp());
            $user = Auth::user();
            if (Auth::mustChangePassword()) {
                Security::flash('warning', 'يرجى تغيير كلمة المرور الافتراضية قبل المتابعة.');
                Helpers::redirect('/account/password');
            }
            Security::flash('success', 'مرحباً بك، ' . ($user['name'] ?? '') . '.');
            Helpers::redirect('/orders');
        } else {
            $error = 'اسم المستخدم أو كلمة المرور غير صحيحة.';
            if (Auth::recordLoginFailure($pdo, $oldUsername, Auth::clientIp())) {
                $error = 'محاولات دخول غلط كتير. الدخول مقفول ' . Auth::LOGIN_LOCK_MINUTES . ' دقيقة.';
                $auditLogger->log(null, 'auth.locked', null, 'system', null, ['username' => Helpers::strSub($oldUsername, 0, 80), 'ip' => Auth::clientIp()],
                    'قفل الدخول بعد ' . Auth::LOGIN_MAX_FAILS . ' محاولات غلط');
            }
        }
    }

    Helpers::render('login', [
        'pageTitle'   => 'تسجيل الدخول',
        'error'       => $error,
        'oldUsername' => $oldUsername,
        'flashes'     => Security::pullFlashes(),
        'ownerQuickLogin' => Auth::isOwnerQuickLoginAllowed($_SERVER),
    ], false);
    exit;
}

// -------------------------------------------------------------------------
// Protected Routes
// -------------------------------------------------------------------------
Auth::requireAuth();
if (!Auth::refreshSession($pdo)) { // account disabled or removed since the sign-in
    Helpers::redirect('/login');
}
$currentUser = Auth::user();
assert($currentUser !== null);

// Logout (POST /logout)
if ($routePath === '/logout' && $method === 'POST') {
    $requirePostCsrf('/orders');
    Auth::logout();
    Security::startSession();
    Security::flash('success', 'تم تسجيل الخروج بنجاح.');
    Helpers::redirect('/login');
}

// Change Password (GET/POST /account/password)
if ($routePath === '/account/password') {
    $forced = Auth::mustChangePassword();
    $error = null;
    if ($method === 'POST') {
        $requirePostCsrf('/account/password');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (strlen($newPass) < 8) {
            $error = 'يجب أن تتكون كلمة المرور الجديدة من 8 أحرف على الأقل.';
        } elseif ($newPass !== $confirm) {
            $error = 'كلمتا المرور غير متطابقتين.';
        } else {
            Auth::updatePassword($pdo, (int)$currentUser['id'], $newPass);
            $auditLogger->log(null, 'user.password_changed', (int)$currentUser['id'], Auth::role(), null, ['forced' => $forced], 'تحديث كلمة مرور الحساب');
            Security::flash('success', 'تم تحديث كلمة المرور بنجاح.');
            Helpers::redirect('/orders');
        }
    }
    $renderPage('account/password', [
        'pageTitle'   => 'تغيير كلمة المرور',
        'currentUser' => $currentUser,
        'forced'      => $forced,
        'error'       => $error,
    ], 'orders');
    exit;
}

if (Auth::mustChangePassword()) {
    Helpers::redirect('/account/password');
}

// «عرض فقط»: a viewer never writes. Every request that is not a read is refused here, whatever the route itself checks
// (sign-out and the own password are handled above).
if (Auth::role() === 'viewer' && !in_array($method, ['GET', 'HEAD'], true)) {
    Auth::requirePermission('orders.edit'); // not granted to «viewer»: renders 403 and exits
}

// -------------------------------------------------------------------------
// Preview before every button that changes the BOQ (docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md, owner
// «موافق انجز» 2026-12-09). The first POST of such a button runs the very same code inside a transaction that is rolled
// back (BoqChangeGuard shadow run) and shows the before → after page; only a second POST carrying the one-time
// confirmation token executes — with the inputs STORED at preview time (they replace $_POST here, before routing).
// $guardedBoqAction returns the run's result only after a confirmed commit; a preview renders and exits; exceptions of
// the run propagate (after the rollback) to the route's own catch blocks, so the route keeps its messages.
// opts: route (the confirm route, default this one), json (AJAX), lock_message, projection (display-only run after the
// action), on_noop (callable(result): a «nothing changes» outcome flashed by the route instead of the empty preview),
// preview_only (upload routes: never confirm here).
// -------------------------------------------------------------------------
$boqGuard = new BoqChangeGuard($pdo, $auditLogger);
if ($method === 'POST' && isset($_POST[BoqChangeGuard::TOKEN_FIELD])) {
    $_POST = $boqGuard->confirmInput($routePath, (int)$currentUser['id'], $_POST);
}
$guardedBoqAction = static function (string $actionKey, int $orderId, string $back, callable $run, array $opts = []) use ($boqGuard, $currentUser, $routePath, $renderPage, $woRepo, $prepService): mixed {
    $json = !empty($opts['json']);
    $route = (string)($opts['route'] ?? $routePath);
    $lockMessage = (string)($opts['lock_message'] ?? TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
    $userId = (int)$currentUser['id'];
    $token = empty($opts['preview_only']) ? trim((string)($_POST[BoqChangeGuard::TOKEN_FIELD] ?? '')) : '';
    $refuse = static function (string $msg) use ($json, $back): void {
        if ($json) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => Helpers::userText($msg)], JSON_UNESCAPED_UNICODE); // batch 28b: codes for the owner only
            exit;
        }
        Security::flash('error', $msg);
        Helpers::redirect($back);
    };
    // batch 30 «ليه مفيش بنود»: a build action (auto-prepare / trench calculate, uploads included) that changes nothing on
    // an order whose BOQ has no line says why, with the tab that fixes it (BoqPreparationService::whyEmpty; [] otherwise)
    $whyEmptyOf = static fn(bool $noop): array => $noop && in_array($actionKey, BoqPreparationService::WHY_EMPTY_ACTIONS, true)
        ? $prepService->whyEmpty($orderId) : [];
    $show = static function (array $diff, ?array $projection, ?string $tok, ?string $error, ?array $whyEmpty = null, array $notes = [], string $choice = '', array $labAlerts = []) use ($renderPage, $woRepo, $orderId, $actionKey, $route, $back, $whyEmptyOf): void {
        $renderPage('orders/change_preview', [
            'pageTitle'   => 'معاينة قبل التنفيذ',
            'order'       => $woRepo->findById($orderId),
            'orderId'     => $orderId,
            'actionKey'   => $actionKey,
            'actionLabel' => BoqChangeGuard::ACTION_LABELS[$actionKey] ?? $actionKey,
            'diff'        => $diff,
            'projection'  => $projection,
            'token'       => $tok,
            'route'       => $route,
            'back'        => $back,
            'error'       => $error,
            'whyEmpty'    => $whyEmpty ?? $whyEmptyOf($tok === null),
            'previewNotes' => $notes, // batch 32 (G1): rows the run leaves as they are («اتعدّل يدوي، ما اتغيرش»)
            'previewChoice' => $choice, // batch 32 re-review LOW-1: «اختار استبدال / مسار جديد» — its own line, not a kept row
            'labAlerts'    => $labAlerts, // the lab certificate warnings of this run
        ], 'orders');
        exit;
    };
    if ($token === '') {
        try {
            $pv = $boqGuard->preview($orderId, $actionKey, $route, BoqChangeGuard::paramsOf($_POST), $run, $userId, Auth::role(), $back,
                $opts['projection'] ?? null, $lockMessage);
        } catch (\MiPro\BoqGuardException $e) {
            // reviewer L5 + M-1 (2026-12-09): a failure of the guard itself (broken shadow / leftover after rollback) is a
            // message on the page, never a 500; every other exception of the run goes on to the route's own catch blocks
            // (database errors are never shown raw); nothing was written (the preview always rolls back)
            error_log('MI PRO guard preview ' . $actionKey . ' #' . $orderId . ': ' . $e->getMessage());
            $refuse($e->getMessage());
        }
        if ($pv['status'] === 'refused') {
            $refuse((string)$pv['message']);
        }
        $whyEmpty = !$json ? $whyEmptyOf($pv['status'] === 'noop') : [];
        if ($pv['status'] === 'noop' && isset($opts['on_noop']) && $whyEmpty === []) {
            ($opts['on_noop'])($pv['result'] ?? null); // the route flashes its own «nothing changed» message and redirects
        }
        if ($json) {
            echo json_encode($pv['status'] === 'noop'
                ? ['ok' => false, 'error' => 'مفيش أي بند هيتغير.']
                : ['ok' => false, 'needs_confirm' => true, 'token' => $pv['token'], 'preview' => [
                    'summary' => BoqChangeGuard::summaryLine($pv['diff']), 'big' => $pv['diff']['big'], 'human' => $pv['diff']['human'],
                    'by_code' => array_slice($pv['diff']['by_code'], 0, 20), 'totals' => $pv['diff']['totals']]], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $show($pv['diff'], $pv['projection'] ?? null, $pv['token'] ?? null, null, $whyEmpty,
            is_array($pv['result'] ?? null) ? array_map('strval', (array)($pv['result']['preview_notes'] ?? [])) : [],
            is_array($pv['result'] ?? null) ? (string)($pv['result']['trench_needs_choice'] ?? '') : '',
            is_array($pv['result'] ?? null) ? array_map('strval', (array)($pv['result']['lab_alerts'] ?? [])) : []);
    }
    try {
        $res = $boqGuard->confirm($token, $orderId, $actionKey, $route, $run, $userId, Auth::role(), $_POST, $lockMessage);
    } catch (\MiPro\BoqGuardException $e) {
        error_log('MI PRO guard confirm ' . $actionKey . ' #' . $orderId . ': ' . $e->getMessage());
        $refuse($e->getMessage());
    }
    if ($res['status'] === 'needs_ack') {
        if ($json) {
            $refuse((string)$res['message']);
        }
        $show($res['entry']['diff'], $res['entry']['projection'] ?? null, (string)$res['token'], (string)$res['message']);
    }
    if ($res['status'] !== 'ok') {
        $refuse((string)$res['message']);
    }
    // owner 2026-12-09: the summary line only when a BOQ line / total changed (a site answer with no item keeps the
    // route's own message, never «… 0 بند متغير»)
    if (!$json && !empty($res['diff']['boq_changed'])) {
        Security::flash('info', 'اتنفذ بعد المعاينة: ' . BoqChangeGuard::summaryLine($res['diff']));
    }
    return $res['result'];
};
// A5 / A6 / A7: the BOQ-building half of the auto-prepare (BoqPreparationService::buildBoq + the empty header fields),
// one guarded run; the document reading (parsePendingDocuments) happens before the guard.
$autoPrepareRun = static function (int $orderId, int $parsedDocs = 0) use ($prepService, $smartEngine, $woRepo, $ocrService, $excelParser, $trenchCalc, $currentUser): callable {
    return static function () use ($orderId, $parsedDocs, $prepService, $smartEngine, $woRepo, $ocrService, $excelParser, $trenchCalc, $currentUser): array {
        $res = $prepService->buildBoq($orderId, (int)$currentUser['id'], Auth::role(), $parsedDocs);
        $fresh = $woRepo->findById($orderId);
        $res['auto_meta'] = $fresh !== null
            ? $smartEngine->autoFillOrderMetadata($fresh, $prepService->automaticReadings($orderId, $ocrService->listByOrder($orderId)), $excelParser->listMaterials($orderId), $trenchCalc->listCalcTrenchRows($orderId))
            : ['updated_fields' => []];
        return $res;
    };
};
// ق-ز (owner register 2026-12-09, ROADMAP أ2, MASTER_PROMPT «قاعدة البساطة»): the scenario half of the ONE build button
// «جهّز المقايسة» (POST /orders/{id}/auto-prepare, used when the order has no attachment) and of the old
// POST /orders/{id}/scenario/apply (kept as an alias). 1.11: no guessed scenario / length / cable count; previewed (spec A9).
$scenarioBuild = static function (int $orderId, array $order, string $back) use ($guardedBoqAction, $postNumber, $smartEngine, $trenchCalc, $rulesEngine, $currentUser): array {
    $scenario = trim((string)($_POST['scenario'] ?? ''));
    $scLen = $postNumber('length_m', 'طول المسار (م)', $back);
    $scCables = $postNumber('cables', 'عدد الكابلات', $back, null, false, true);
    $postNumber('protected_width', 'عرض الشارع المصان (م)', $back);
    if (!isset(SmartSuggestionEngine::SCENARIO_PRESETS[$scenario]) || $scLen === null || $scLen <= 0 || $scCables === null || $scCables < 1) {
        // 1.11: no guessed scenario / length / cable count — the user states them (or the type dictionary preselects the scenario)
        Security::flash('error', 'اختر سيناريو أمر العمل وأدخل طول المسار وعدد الكابلات — لا يبني النظام مقايسة بقيم افتراضية.');
        Helpers::redirect($back);
    }
    $res = $guardedBoqAction('scenario.apply', $orderId, $back,
        static fn() => $smartEngine->applyScenarioPreset($order, $scenario, $_POST, $trenchCalc, $currentUser['id'], Auth::role()));
    $rulesEngine->evaluate($orderId);
    return $res;
};

// Delegated Dashboard, /today, /health & /reports/daily-brief Controller
if (\MiPro\Http\DashboardController::handle($routePath, $method, $pdo, $dashRepo, $woRepo, $rootDir, $renderPage, $sendXlsxDownload)) {
    exit;
}

// «الرادار» (GET /radar) + «الاعتماد» (GET /orders/{id}/approve-flow), owner decision 2026-12-09: read-only screens; every
// number from RadarService / ApproveFlowService (the same services the order tabs use), forms post to the existing routes
$radarSvc = new \MiPro\RadarService($pdo, $dashRepo, $siteQService, $frameChecks);
$approveFlowSvc = new \MiPro\ApproveFlowService($woRepo, $boqRepo, $docRepo, $excelParser, $ocrService, $trenchCalc, $rulesEngine,
    $siteQService, $frameChecks, $sapRepo, $catalogRepo, $radarSvc, $rootDir);
if (\MiPro\Http\RadarController::handle($routePath, $method, $radarSvc, $approveFlowSvc)) {
    exit;
}

// -------------------------------------------------------------------------
// Sample Excel Templates Download
// -------------------------------------------------------------------------
if ($routePath === '/catalog/template' && $method === 'GET') {
    $sendXlsxDownload('MI-PRO-Catalog-Template.xlsx', ExportService::buildCatalogTemplateXlsx());
}
if ($routePath === '/templates/sap' && $method === 'GET') {
    $sendXlsxDownload('MI-PRO-SAP-Template.xlsx', ExportService::buildSapTemplateXlsx());
}
if ($routePath === '/templates/qty-calc' && $method === 'GET') {
    $sendXlsxDownload('MI-PRO-QtyCalc-Template.xlsx', ExportService::buildQtyCalcTemplateXlsx());
}

if ($routePath === '/api/materials/search' && $method === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    $q = trim((string)($_GET['q'] ?? ''));
    echo json_encode($catalogRepo->searchMaterialsFast($q, 25), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($routePath === '/admin/rules' && $method === 'GET') {
    Auth::requirePermission('rules.manage');
    $prefix = trim((string)($_GET['prefix'] ?? 'all'));
    $recentVersions = $pdo->query("
        SELECT rv.*, u.name AS actor_name
        FROM rule_versions rv
        LEFT JOIN users u ON u.id = rv.changed_by
        ORDER BY rv.id DESC
        LIMIT 25
    ")->fetchAll();
    $renderPage('admin/rules', [
        'pageTitle'      => 'سجل القواعد الموحد (Rule Registry)',
        'rules'          => $ruleRegistry->listAll($prefix),
        'filterPrefix'   => $prefix,
        'recentVersions' => $recentVersions,
        'currentUser'    => $currentUser,
    ], 'rules');
    exit;
}

if ($method === 'POST' && preg_match('#^/admin/rules/([A-Za-z0-9_-]+)/update$#', $routePath, $m)) {
    Auth::requirePermission('rules.manage');
    $requirePostCsrf('/admin/rules');
    $ruleId = strtoupper(trim((string)$m[1]));
    try {
        $res = $ruleRegistry->publishNewVersion($ruleId, [
            'formula'     => (string)($_POST['formula'] ?? ''),
            'severity'    => (string)($_POST['severity'] ?? 'warning'),
            'tolerance'   => isset($_POST['tolerance']) ? trim((string)$_POST['tolerance']) : null,
            'source_ref'  => (string)($_POST['source_ref'] ?? ''),
            'is_active'   => isset($_POST['is_active']) ? 1 : 0,
            'change_note' => (string)($_POST['change_note'] ?? ''),
        ], (int)$currentUser['id'], Auth::role(), $auditLogger);
        Security::flash(
            'success',
            "تم نشر الإصدار v{$res['to_version']} للقاعدة {$res['rule_id']} وإنشاء {$res['proposals_created']} اقتراح إعادة حساب للأوامر المفتوحة (مع الحفاظ على {$res['skipped_approved']} أمر معتمد دون مساس)."
        );
    } catch (PDOException $e) {
        $flashDbError($e, 'admin/rules/publish');
    } catch (Throwable $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/admin/rules');
}

if ($routePath === '/admin/users' && $method === 'GET') {
    Auth::requirePermission('admin.users');
    $renderPage('admin/users', [
        'pageTitle' => 'المستخدمون والصلاحيات',
        'users'     => Auth::listUsers($pdo),
    ], 'users');
    exit;
}

if ($routePath === '/admin/users/create' && $method === 'POST') {
    Auth::requirePermission('admin.users');
    $requirePostCsrf('/admin/users');
    $name = trim((string)($_POST['name'] ?? ''));
    $uname = trim((string)($_POST['username'] ?? ''));
    $pass = (string)($_POST['password'] ?? '');
    $role = trim((string)($_POST['role'] ?? 'engineer'));
    if ($name === '' || $uname === '' || strlen($pass) < 6) {
        Security::flash('error', 'الاسم واسم المستخدم وكلمة المرور (6 أحرف على الأقل) مطلوبة.');
        Helpers::redirect('/admin/users');
    }
    try {
        $newUid = Auth::createUser($pdo, $name, $uname, $pass, $role);
        $auditLogger->log(null, 'user.created', $currentUser['id'], Auth::role(), null, ['id' => $newUid, 'username' => $uname, 'role' => $role], 'إنشاء مستخدم جديد');
        Security::flash('success', "تم إنشاء المستخدم ({$uname}) بنجاح.");
    } catch (PDOException $e) {
        Security::flash('error', 'اسم المستخدم مسجل مسبقاً.');
    }
    Helpers::redirect('/admin/users');
}

if ($method === 'POST' && preg_match('#^/admin/users/([0-9]+)/disabled$#', $routePath, $m)) {
    Auth::requirePermission('admin.users');
    $requirePostCsrf('/admin/users');
    $uid = (int)$m[1];
    $off = (string)($_POST['disabled'] ?? '') === '1';
    if ($uid === (int)$currentUser['id']) {
        Security::flash('error', 'مينفعش تقفل حسابك وانت داخل بيه.');
        Helpers::redirect('/admin/users');
    }
    Auth::setDisabled($pdo, $uid, $off);
    $auditLogger->log(null, $off ? 'user.disabled' : 'user.enabled', $currentUser['id'], Auth::role(), null, ['id' => $uid], $off ? 'قفل حساب' : 'فتح حساب');
    Security::flash('success', $off ? 'الحساب اتقفل.' : 'الحساب اتفتح.');
    Helpers::redirect('/admin/users');
}

if ($method === 'POST' && preg_match('#^/admin/users/([0-9]+)/role$#', $routePath, $m)) {
    Auth::requirePermission('admin.users');
    $requirePostCsrf('/admin/users');
    $uid = (int)$m[1];
    $newRole = trim((string)($_POST['role'] ?? 'engineer'));
    if ($uid === (int)$currentUser['id']) { // a role change applies at once: the only admin could lock itself out
        Security::flash('error', 'مينفعش تغيّر دور حسابك وانت داخل بيه.');
        Helpers::redirect('/admin/users');
    }
    Auth::updateRole($pdo, $uid, $newRole);
    $auditLogger->log(null, 'user.role_updated', $currentUser['id'], Auth::role(), null, ['user_id' => $uid, 'role' => $newRole], 'تحديث صلاحية مستخدم');
    Security::flash('success', 'تم تحديث صلاحية المستخدم.');
    Helpers::redirect('/admin/users');
}

// the admin sets a new password for another user (owner 2026-12-09); that user chooses their own at the next sign-in.
// The password is never logged nor shown back.
if ($method === 'POST' && preg_match('#^/admin/users/([0-9]+)/password$#', $routePath, $m)) {
    Auth::requirePermission('admin.users');
    $requirePostCsrf('/admin/users');
    $uid = (int)$m[1];
    if ($uid === (int)$currentUser['id']) {
        Security::flash('error', 'كلمة مرور حسابك بتتغيّر من صفحة «تغيير كلمة المرور».');
        Helpers::redirect('/admin/users');
    }
    $target = Auth::findUser($pdo, $uid);
    $newPass = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if ($target === null) {
        Security::flash('error', 'المستخدم غير موجود.');
    } elseif (strlen($newPass) < 8) {
        Security::flash('error', 'يجب أن تتكون كلمة المرور الجديدة من 8 أحرف على الأقل.');
    } elseif ($newPass !== $confirm) {
        Security::flash('error', 'كلمتا المرور غير متطابقتين.');
    } else {
        Auth::updatePassword($pdo, $uid, $newPass, true);
        $auditLogger->log(null, 'user.password_reset', $currentUser['id'], Auth::role(), null, ['user_id' => $uid], 'تعيين كلمة مرور جديدة لمستخدم');
        Security::flash('success', 'تم تعيين كلمة مرور جديدة للمستخدم (' . $target['username'] . ')، وهيُطلب منه يغيّرها أول ما يدخل.');
    }
    Helpers::redirect('/admin/users');
}

if ($method === 'POST' && preg_match('#^/admin/users/([0-9]+)/name$#', $routePath, $m)) {
    Auth::requirePermission('admin.users');
    $requirePostCsrf('/admin/users');
    $uid = (int)$m[1];
    $target = Auth::findUser($pdo, $uid);
    $newName = trim((string)($_POST['name'] ?? ''));
    if ($target === null) {
        Security::flash('error', 'المستخدم غير موجود.');
    } elseif ($newName === '') {
        Security::flash('error', 'الاسم الكامل مطلوب.');
    } elseif (mb_strlen($newName) > Auth::NAME_MAX) {
        Security::flash('error', 'الاسم الكامل لازم ميزيدش عن ' . Auth::NAME_MAX . ' حرف.');
    } elseif ($newName === $target['name']) {
        Security::flash('warning', 'الاسم زي ما هو، مفيش تغيير.');
    } else {
        Auth::updateName($pdo, $uid, $newName);
        $auditLogger->log(null, 'user.renamed', $currentUser['id'], Auth::role(), ['user_id' => $uid, 'name' => $target['name']], ['user_id' => $uid, 'name' => $newName], 'تعديل اسم مستخدم');
        Security::flash('success', 'تم تعديل الاسم.');
    }
    Helpers::redirect('/admin/users');
}

if ($routePath === '/admin/backup' && $method === 'GET') {
    Auth::requirePermission('admin.backup');
    $renderPage('admin/backup', [
        'pageTitle' => 'النسخ الاحتياطي والاستعادة',
        'runs'      => $backupSvc->listRuns(),
    ], 'backup');
    exit;
}

if ($routePath === '/admin/backup/create' && $method === 'POST') {
    Auth::requirePermission('admin.backup');
    $requirePostCsrf('/admin/backup');
    try {
        $run = $backupSvc->createBackup($currentUser['id']);
        $auditLogger->log(null, 'backup.created', $currentUser['id'], Auth::role(), null, $run, 'إنشاء نسخة احتياطية لقاعدة البيانات');
        Security::flash('success', "تم إنشاء النسخة الاحتياطية {$run['filename']} ({$run['tables_count']} جدولاً) بنجاح.");
    } catch (PDOException $e) {
        $flashDbError($e, 'admin/backup/create');
    } catch (Throwable $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/admin/backup');
}

if ($method === 'POST' && preg_match('#^/admin/backup/([0-9]+)/verify$#', $routePath, $m)) {
    Auth::requirePermission('admin.backup');
    $requirePostCsrf('/admin/backup');
    try {
        $res = $backupSvc->verifyRestore((int)$m[1]);
        $auditLogger->log(null, 'backup.restore_tested', $currentUser['id'], Auth::role(), null, $res, $res['report']);
        Security::flash($res['ok'] ? 'success' : 'error', $res['report']);
    } catch (PDOException $e) {
        $flashDbError($e, 'admin/backup/verify');
    } catch (Throwable $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/admin/backup');
}

// -------------------------------------------------------------------------
// Help Guide (/help) & Central SAP Disbursements (/sap)
// -------------------------------------------------------------------------
if ($routePath === '/help' && $method === 'GET') {
    $renderPage('help/index', ['pageTitle' => 'طريقة العمل'], 'help');
    exit;
}

if ($routePath === '/sap' && $method === 'GET') {
    $q = trim((string)($_GET['q'] ?? ''));
    $renderPage('sap/index', [
        'pageTitle' => 'صرفيات SAP',
        'stats'     => $sapRepo->getStats(),
        'movements' => $sapRepo->listRecent($q, 100),
        'search'    => $q,
        'hubStats'  => (new \MiPro\ContractsHubRepository($pdo))->stats(),
    ], 'sap');
    exit;
}

// موازنة المستودع لكل الأوامر (board item 5, 2026-12-11): المطلوب صرفه / إرجاعه في جدول واحد — read-only
$warehouseFilter = static function (array $rows): array {
    $q = trim((string)($_GET['q'] ?? ''));
    $type = trim((string)($_GET['type'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    if (!isset(\MiPro\WarehouseReconciliation::STATUS_LABELS[$status])) {
        $status = '';
    }
    $rows = array_values(array_filter($rows, static function (array $r) use ($q, $type, $status): bool {
        if ($q !== '' && !str_contains((string)$r['wo_number'], $q) && (ltrim($q, '0') === '' || !str_contains(ltrim((string)$r['code'], '0'), ltrim($q, '0')))
            && !str_contains((string)$r['group'], $q) && mb_stripos((string)$r['description'], $q) === false) {
            return false;
        }
        return ($type === '' || (string)$r['wo_type'] === $type) && ($status === '' || $r['status'] === $status);
    }));
    return [$rows, ['q' => $q, 'type' => $type, 'status' => $status]];
};

if ($routePath === '/warehouse' && $method === 'GET') {
    $all = \MiPro\WarehouseReconciliation::portfolio($pdo);
    [$rows, $filters] = $warehouseFilter($all);
    $renderPage('warehouse/index', [
        'pageTitle' => 'موازنة المستودع',
        'rows'      => $rows,
        'counts'    => \MiPro\WarehouseReconciliation::counts($rows),
        'types'     => array_values(array_unique(array_map(static fn(array $r): string => (string)$r['wo_type'], $all))),
        'orders'    => count(array_unique(array_column($all, 'order_id'))),
        'filters'   => $filters,
    ], 'warehouse');
    exit;
}

if ($routePath === '/warehouse/export' && $method === 'GET') {
    [$rows] = $warehouseFilter(\MiPro\WarehouseReconciliation::portfolio($pdo));
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mi-pro-warehouse-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $whOut = fopen('php://output', 'w');
    if ($whOut !== false) {
        // review LOW-7: the rows (each through Helpers::csvSafeRow) built and tested in one place
        foreach (\MiPro\WarehouseReconciliation::exportCsvRows($rows) as $csvRow) {
            fputcsv($whOut, $csvRow);
        }
        fclose($whOut);
    }
    exit;
}

if ($routePath === '/sap/import' && $method === 'POST') {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $requirePostCsrf('/sap');
    $file = $_FILES['sap_file'] ?? null;
    if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        Security::flash('error', 'يرجى اختيار ملف تقرير صرف SAP (.xlsx أو .csv).');
        Helpers::redirect('/sap');
    }
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true)) {
        Security::flash('error', 'صيغة الملف غير مدعومة. يرجى رفع .xlsx أو .csv.');
        Helpers::redirect('/sap');
    }
    try {
        $rows = SimpleXlsx::readFile((string)$file['tmp_name'], $ext);
        $res = $sapRepo->importBulkRows($rows);
        Security::flash('success', "تم استيراد {$res['imported']} حركة صرف SAP بنجاح (متجاوز: {$res['skipped']}).");
    } catch (PDOException $e) {
        $flashDbError($e, 'sap/import', 'تعذر استيراد تقرير SAP: ');
    } catch (Throwable $e) {
        Security::flash('error', 'تعذر استيراد تقرير SAP: ' . $e->getMessage());
    }
    Helpers::redirect('/sap');
}

// -------------------------------------------------------------------------
// Unified Multi-File / Folder Intake (POST /orders/intake)
// -------------------------------------------------------------------------
if ($routePath === '/orders/intake' && $method === 'POST') {
    // owner decision G1 «الرفع مسموح، التجهيز لأ» (Suite BF G1): finance / rule_owner upload here (documents.upload, not the
    // read-only viewer); the auto-prepare that follows is gated by orders.edit further down.
    Auth::requirePermission('documents.upload');
    $requirePostCsrf('/orders');
    $files = $_FILES['intake_files'] ?? null;
    if (!is_array($files) || empty($files['name']) || !is_array($files['name'])) {
        Security::flash('error', 'لم يتم تحديد أي ملفات للمعالجة.');
        Helpers::redirect('/orders');
    }

    $normalized = [];
    $rawNames = [];
    $detectedWo = null;
    $detectedType = null;
    $failedFiles = []; // every file not taken, with its reason (shown + error_log; never dropped silently)
    $count = count($files['name']);
    for ($i = 0; $i < $count; $i++) {
        $upErr = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($upErr !== UPLOAD_ERR_OK) {
            if ($upErr !== UPLOAD_ERR_NO_FILE) {
                $failedFiles[] = ['name' => basename((string)($files['name'][$i] ?? '')), 'reason' => IntakeService::uploadErrorReason($upErr)];
                error_log('[MI PRO] /orders/intake file «' . basename((string)($files['name'][$i] ?? '')) . '»: upload error ' . $upErr);
            }
            continue;
        }
        $rawName = (string)$files['name'][$i];
        $fname = basename($rawName);
        $rawNames[] = $rawName;
        $normalized[] = [
            'name'     => $fname,
            'type'     => (string)($files['type'][$i] ?? ''),
            'tmp_name' => (string)($files['tmp_name'][$i] ?? ''),
            'error'    => (int)$files['error'][$i],
            'size'     => (int)($files['size'][$i] ?? 0),
        ];
    }

    // batch 29 intake guard (#22696 = 5540260 from «…-eb5540260ced.jpg»; review M7): ALL the names at once —
    // IntakeService::woNumberFromNames prefers a known order / OLAP job; never digits inside a hex / UUID token, a phone or
    // a timestamp; else manual entry
    $detectedWo = $intakeSvc->woNumberFromNames($rawNames);

    if ($normalized === []) {
        Security::flash('error', 'لم يتم رفع أي ملف صالح.' . ($failedFiles !== [] ? ' ' . IntakeService::failedFilesMessage($failedFiles) : ''));
        Helpers::redirect('/orders');
    }

    // If filename did not contain WO #, peek inside uploaded PDF(s) via PyMuPDF before rejecting
    $manualWo = preg_replace('/[^0-9]/', '', trim((string)($_POST['manual_wo_number'] ?? ''))) ?? '';
    $woNumber = $manualWo !== '' ? $manualWo : $detectedWo;
    if ($woNumber === null || $woNumber === '') {
        foreach ($normalized as $nf) {
            if (strtolower(pathinfo($nf['name'], PATHINFO_EXTENSION)) === 'pdf' && is_file($nf['tmp_name'])) {
                $peek = $ocrService->peekPdfEntities($nf['tmp_name']);
                if (!empty($peek['wo_number'])) {
                    $woNumber = (string)$peek['wo_number'];
                    if ($detectedType === null && !empty($peek['wo_type'])) {
                        $detectedType = (string)$peek['wo_type'];
                    }
                    break;
                }
            }
        }
    }

    if ($woNumber === null || $woNumber === '') {
        $_SESSION['intake_need_wo_number'] = true;
        Security::flash('error', 'لم يتمكن النظام من التقاط رقم أمر العمل من أسماء أو محتوى الملفات المرفوعة. يمنع النظام توليد رقم وهمي — اكتب رقم الأمر في خانة «رقم أمر العمل» وارفع الملفات مرة أخرى، أو سمِّ الملف برقم الأمر.');
        Helpers::redirect('/orders');
    }
    unset($_SESSION['intake_need_wo_number']);

    // the type named in the file names decides between the number's orders («802 262081967.pdf» with 801 + 802 → 802;
    // IntakeService::detectTypeForNumber); else the type read inside the PDF; two of the number's types named = refused
    $typeInfo = $intakeSvc->detectTypeForNumber($woNumber, array_column($normalized, 'name'));
    if ($typeInfo['conflict'] !== []) {
        Security::flash('error', "الملفات المرفوعة فيها أكتر من نوع لأمر العمل {$woNumber} (" . implode('، ', $typeInfo['conflict']) . '). ارفع ملفات كل أمر لوحدها، أو من داخل الأمر نفسه.');
        Helpers::redirect('/orders?q=' . urlencode($woNumber));
    }
    $woType = $typeInfo['type'] ?? ($detectedType ?? '');

    // Find existing work order or create a new one automatically
    // Phase 1 key = number + type (+ contract): with the detected type the exact job is used; without it the number
    // only identifies an order when exactly one carries it.
    // An order with BOQ work wins over its OLAP header-only twins; a number already carried by any order is never
    // duplicated (ambiguous → the user picks the order); a new order gets no guessed contract.
    $found = $woRepo->resolveByNumber($woNumber, $woType);
    if ($found['id'] === null && $found['candidates'] > 0) {
        Security::flash('error', "رقم أمر العمل {$woNumber} موجود في أكثر من أمر (نوع/عقد مختلف). افتح الأمر الصحيح وارفع المرفقات من داخله.");
        Helpers::redirect('/orders?q=' . urlencode($woNumber));
    }

    if ($found['id'] !== null) {
        $orderId = $found['id'];
        if ($found['header_only']) {
            $woRepo->activateHeaderOnly($orderId);
        }
    } else {
        $orderId = $woRepo->create([
            'wo_number'   => $woNumber,
            'wo_type'     => $woType !== '' ? $woType : 'غير محدد',
            'contract_no' => '',
            'location'    => '',
        ], $currentUser['id']);
    }

    $uploaded = 0;
    $skippedDup = 0;
    foreach ($normalized as $f) {
        try {
            $ing = $intakeSvc->ingestFile($orderId, $f, (int)$currentUser['id']);
            if ($ing['status'] === 'uploaded') {
                $uploaded++;
            } elseif ($ing['status'] === 'duplicate') {
                $skippedDup++;
            }
        } catch (Throwable $e) {
            // the other files of the batch go on; this one is named with its reason (flash below) and logged
            $failedFiles[] = ['name' => (string)$f['name'], 'reason' => $e->getMessage()];
            error_log('[MI PRO] /orders/intake order ' . $orderId . ' file «' . $f['name'] . '»: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
    }
    if ($failedFiles !== []) {
        Security::flash('error', IntakeService::failedFilesMessage($failedFiles));
    }

    $msg = "تم استلام ومعالجة {$uploaded} ملف لأمر العمل رقم {$woNumber} بنجاح.";
    if ($skippedDup > 0) {
        $msg .= " (تم تجاهل {$skippedDup} ملف مكرر مرفوع مسبقاً).";
    }

    // G1 (docs/SPEC_DANGEROUS_BUTTONS_PREVIEW_2026-12-09.md §2-ج; owner 2026-12-09 «الرفع مسموح، التجهيز لأ»): the upload
    // (and a new order from the file number) stays open to every role that could use it; the BOQ auto-prepare needs
    // orders.edit (as POST /orders/{id}/auto-prepare) and never runs on an approved (locked) version — files only.
    if (!Auth::can('orders.edit')) {
        Security::flash('success', $msg);
        Security::flash('info', 'اتحفظت الملفات. تجهيز المقايسة تلقائياً للمهندس بس.');
        Helpers::redirect('/orders/' . $orderId);
    }
    $intakeOrder = $woRepo->findById($orderId);
    if ($intakeOrder !== null && (string)$intakeOrder['status'] === 'approved') {
        Security::flash('success', $msg);
        Security::flash('error', 'النسخة معتمدة ومقفلة: اتحفظت الملفات بس، وما اتعملش تجهيز تلقائي للمقايسة. افتح إصداراً جديداً لإعادة التجهيز.');
        Helpers::redirect('/orders/' . $orderId);
    }

    // ق-1 (spec «preview before dangerous buttons» §3-6), only for whoever may prepare (G1 above): the files are read now
    // (inputs, they never touch the BOQ); the BOQ is no longer built from an upload — the auto-prepare preview is shown
    // and the build waits for the confirmation (POST /orders/{id}/auto-prepare with the token)
    $prepService->parsePendingDocuments($orderId);
    Security::flash('success', $msg);
    try {
        $guardedBoqAction('auto-prepare', $orderId, '/orders/' . $orderId . '?tab=review', $autoPrepareRun($orderId),
            ['route' => '/orders/' . $orderId . '/auto-prepare', 'preview_only' => true, 'lock_message' => 'النسخة معتمدة ومقفلة: الملفات اترفعت، لكن المقايسة ما اتلمستش. افتح إصداراً جديداً لإعادة التجهيز.',
                'on_noop' => static function ($r) use ($orderId): void {
                    if (!empty($r['lab_alerts'])) { // nothing to confirm, the lab certificate warning is still said
                        Security::flash('warning', implode(' · ', (array)$r['lab_alerts']));
                    }
                    Helpers::redirect('/orders/' . $orderId);
                }]);
    } catch (\InvalidArgumentException $e) { // batch 25 review M-1: a refused line is a message, never a 500 (nothing written)
        Security::flash('error', $e->getMessage() . ' — ما اتجهزتش المقايسة (ما اتغيرش أي بند).');
    }
    Helpers::redirect('/orders/' . $orderId);
}

// -------------------------------------------------------------------------
// Task 2: Unified Contract Item Catalog (/catalog) + Fast Search API
// -------------------------------------------------------------------------
if ($routePath === '/api/catalog/search' && $method === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    $q = trim((string)($_GET['q'] ?? ''));
    echo json_encode($catalogRepo->searchFast($q, 30), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST' && preg_match('#^/material-links/([0-9]+)/confirm$#', $routePath, $m)) {
    Auth::requirePermission('rules.manage');
    $requirePostCsrf('/material-links');
    $linkId = (int)$m[1];
    $matLinkRepo = new \MiPro\MaterialLinkRepository($pdo);
    $uid = (int)(Auth::user()['id'] ?? 0);
    try {
        $confirmed = $matLinkRepo->confirmLink($linkId, $uid);
        if ($confirmed !== null) {
            $uRole = (string)(Auth::user()['role'] ?? 'admin');
            $auditLogger->log(
                null,
                'material_link.confirmed',
                $uid > 0 ? $uid : null,
                $uRole,
                null,
                [
                    'link_id'       => $linkId,
                    'material_code' => $confirmed['material_code'],
                    'item_code'     => $confirmed['item_code'],
                    'price_year'    => $confirmed['price_year'],
                    'relation'      => $confirmed['relation'],
                    'retired_ids'   => $confirmed['retired_ids'],
                ],
                'تأكيد ربط مادة من شاشة /material-links'
            );
            Security::flash('success', 'تم تأكيد ربط المادة ' . $confirmed['material_code'] . ' بالبند ' . ($confirmed['item_code'] ?: '—') . '.');
        } else {
            Security::flash('error', 'الصف ده مش موجود أو من غير بند عقد، فما اتأكدش.');
        }
    } catch (PDOException $e) {
        $flashDbError($e, 'material-links/confirm', 'تعذّر حفظ التأكيد: ');
    }
    Helpers::redirect('/material-links');
}

if ($routePath === '/material-links' && $method === 'GET') {
    $q            = trim((string)($_GET['q'] ?? ''));
    $statusFilter = trim((string)($_GET['status'] ?? 'all'));
    $yearFilter   = trim((string)($_GET['year'] ?? 'all'));
    $onlyUsed     = ((string)($_GET['used'] ?? '') === '1');

    $matLinkRepo = new \MiPro\MaterialLinkRepository($pdo);
    $dbLive      = $matLinkRepo->tableExists();
    $rawRows     = $dbLive ? $matLinkRepo->listAllRows() : [];

    if (!$dbLive) {
        $seedPath = dirname(__DIR__) . '/database/migrations/data/023_material_links_seed.csv';
        if (is_file($seedPath) && ($fh = fopen($seedPath, 'r')) !== false) {
            $header = fgetcsv($fh);
            if (is_array($header) && isset($header[0])) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$header[0]) ?? (string)$header[0];
            }
            while (is_array($header) && ($cols = fgetcsv($fh)) !== false) {
                if (count($cols) < 10) {
                    continue;
                }
                $r = [];
                foreach ($header as $idx => $hName) {
                    $r[(string)$hName] = (string)($cols[$idx] ?? '');
                }
                $rawRows[] = $r;
            }
            fclose($fh);
        }
    }

    $grouped = [];
    $rowsTotal = 0;
    foreach ($rawRows as $row) {
        $mCode = ltrim(trim((string)($row['material_code'] ?? '')), '0');
        if ($mCode === '') {
            continue;
        }
        $rawStatus = strtolower(trim((string)($row['status'] ?? 'unlinked')));
        if ($dbLive && $rawStatus === 'retired' && (int)($row['price_year'] ?? 0) === 0 && trim((string)($row['relation'] ?? '')) === 'أساسي') {
            continue;
        }
        $rowsTotal++;
        $itemCode = trim((string)($row['item_code'] ?? ''));
        $uiStatus = ($rawStatus === 'unlinked' || ($itemCode === '' || strtoupper($itemCode) === 'NONE'))
            ? ($rawStatus === 'proposed' ? 'proposed' : ($rawStatus === 'conflict' ? 'conflict' : 'unlinked'))
            : $rawStatus;

        if (!isset($grouped[$mCode])) {
            $grouped[$mCode] = [
                'material_code'  => $mCode,
                'material_desc'  => trim((string)($row['material_desc'] ?? '')),
                'orders_using'   => (int)($row['orders_using'] ?? 0),
                'links'          => [],
                'sources'        => [],
                'overall_status' => 'active',
            ];
        }
        $grouped[$mCode]['orders_using'] = max($grouped[$mCode]['orders_using'], (int)($row['orders_using'] ?? 0));
        if ($grouped[$mCode]['material_desc'] === '' && trim((string)($row['material_desc'] ?? '')) !== '') {
            $grouped[$mCode]['material_desc'] = trim((string)$row['material_desc']);
        }
        $row['ui_status'] = $uiStatus;
        $grouped[$mCode]['links'][] = $row;
        $src = trim((string)($row['source'] ?? ''));
        if ($src !== '' && !in_array($src, $grouped[$mCode]['sources'], true)) {
            $grouped[$mCode]['sources'][] = $src;
        }
    }

    $prio = ['conflict' => 4, 'proposed' => 3, 'unlinked' => 2, 'active' => 1, 'retired' => 0];
    $counts = ['materials_total' => count($grouped), 'rows_total' => $rowsTotal, 'active' => 0, 'proposed' => 0, 'conflict' => 0, 'unlinked' => 0, 'retired' => 0];
    foreach ($grouped as $mCode => &$mat) {
        $bestSt = 'retired';
        $bestP  = -1;
        foreach ($mat['links'] as $lk) {
            $st = (string)$lk['ui_status'];
            $p  = $prio[$st] ?? 0;
            if ($p > $bestP) {
                $bestP  = $p;
                $bestSt = $st;
            }
        }
        $mat['overall_status'] = $bestSt;
        if (isset($counts[$bestSt])) {
            $counts[$bestSt]++;
        }
    }
    unset($mat);

    $filtered = [];
    $qLower = mb_strtolower($q, 'UTF-8');
    foreach ($grouped as $mat) {
        if ($onlyUsed && (int)$mat['orders_using'] <= 0) {
            continue;
        }
        if ($statusFilter !== 'all' && $mat['overall_status'] !== $statusFilter) {
            continue;
        }
        $links = $mat['links'];
        if ($yearFilter !== 'all') {
            $links = array_values(array_filter($links, static fn(array $l): bool => trim((string)($l['price_year'] ?? '')) === $yearFilter));
            if ($links === []) {
                continue;
            }
        }
        if ($qLower !== '') {
            $hay = mb_strtolower(
                $mat['material_code'] . ' ' . $mat['material_desc'] . ' ' . implode(' ', $mat['sources']) . ' '
                . implode(' ', array_map(static fn(array $l): string => ($l['item_code'] ?? '') . ' ' . ($l['item_desc'] ?? ''), $links)),
                'UTF-8'
            );
            if (!str_contains($hay, $qLower)) {
                continue;
            }
        }
        $mat['links'] = $links;
        $filtered[] = $mat;
    }

    usort($filtered, static function (array $a, array $b) use ($prio): int {
        $pa = $prio[$a['overall_status']] ?? 0;
        $pb = $prio[$b['overall_status']] ?? 0;
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        if ($a['orders_using'] !== $b['orders_using']) {
            return $b['orders_using'] <=> $a['orders_using'];
        }
        return strcmp((string)$a['material_code'], (string)$b['material_code']);
    });

    $renderPage('material_links/index', [
        'pageTitle'    => 'ربط المواد بالبنود',
        'materials'    => $filtered,
        'counts'       => $counts,
        'dbLive'       => $dbLive,
        'seedPathRel'  => $dbLive ? 'material_item_links (DB-1)' : 'database/migrations/data/023_material_links_seed.csv',
        'q'            => $q,
        'statusFilter' => $statusFilter,
        'yearFilter'   => $yearFilter,
        'onlyUsed'     => $onlyUsed,
        'hubStats'     => (new \MiPro\ContractsHubRepository($pdo))->stats(),
    ], 'material_links');
    exit;
}

// «الكتالوج الهندسي الشامل» = section «العقود والأسعار والتحويل» (owner's page, 2026-12-10): read-only GET tabs. Schedule C,
// material links and SAP keep their own (old) URLs and pages with every form / import / edit action; /contracts?tab= of
// those three just redirects there. Nothing here writes; the excavation calculator runs the engine's own functions.
if ($routePath === '/contracts' && $method === 'GET') {
    $hubTab = (string)($_GET['tab'] ?? 'assemblies');
    $hubTabs = \MiPro\ContractsHubRepository::TABS;
    if (!isset($hubTabs[$hubTab])) {
        $hubTab = 'assemblies';
    }
    $hubQ = trim((string)($_GET['q'] ?? ''));
    if (in_array($hubTab, ['schedule', 'links', 'sap'], true)) {
        Helpers::redirect($hubTabs[$hubTab][1] . ($hubQ !== '' ? '?q=' . rawurlencode($hubQ) : ''));
    }
    $hub = new \MiPro\ContractsHubRepository($pdo);
    $hubPage = max(1, (int)($_GET['page'] ?? 1));
    $hubData = ['hubTab' => $hubTab, 'q' => $hubQ, 'hubStats' => $hub->stats()];
    switch ($hubTab) {
        case 'assemblies':
            $hubData['paged'] = \MiPro\ContractsHubRepository::paginate($hub->assemblyRows($hubQ), $hubPage);
            $hubAsm = trim((string)($_GET['asm'] ?? ''));
            $hubData['asmCode'] = $hubAsm;
            $hubData['asmTitle'] = $hubAsm !== '' ? $hub->assemblyTitle($hubAsm) : '';
            $hubData['asmBom'] = $hubAsm !== '' ? $hub->assemblyBom($hubAsm) : null;
            break;
        case 'materials':
            $hubData['paged'] = \MiPro\ContractsHubRepository::paginate($hub->materials($hubQ), $hubPage);
            break;
        case 'codes':
            $hubData['rows'] = $hub->typeCodes($hubQ);
            $hubCode = trim((string)($_GET['code'] ?? ''));
            $hubData['classifyCode'] = $hubCode;
            $hubData['classified'] = $hub->classify($hubCode);
            // batch 35: the spec's classifyWorkOrder (division + «النوع إ»), with the optional consultant name (display only)
            $hubData['classifyName'] = mb_substr(trim((string)($_GET['cons_name'] ?? '')), 0, 80);
            $hubData['workClass'] = $hubCode === '' ? null
                : \MiPro\ContractsHubRepository::classifyWorkOrder((string)($hubData['classified']['code'] ?? $hubCode), $hubData['classifyName']);
            break;
        case 'lists':
            $hubData['lists'] = $hub->officialLists();
            break;
        case 'qty':
            $hubData['rows'] = $hub->qtyRule();
            break;
        case 'calc':
            $hubCode = trim((string)($_GET['code'] ?? ''));
            $hubData['classifyCode'] = $hubCode;
            $hubData['classified'] = $hub->classify($hubCode);
            // batch 35: the spec's classifyWorkOrder (division + «النوع إ»), with the optional consultant name (display only)
            $hubData['classifyName'] = mb_substr(trim((string)($_GET['cons_name'] ?? '')), 0, 80);
            $hubData['workClass'] = $hubCode === '' ? null
                : \MiPro\ContractsHubRepository::classifyWorkOrder((string)($hubData['classified']['code'] ?? $hubCode), $hubData['classifyName']);
            $hubData['register'] = $hub->registerStats();
            $hubCalcIn = [
                'lv' => max(0, min(50, (int)CatalogRepository::parseNumber((string)($_GET['lv'] ?? '2')))), 'mv' => max(0, min(50, (int)CatalogRepository::parseNumber((string)($_GET['mv'] ?? '0')))),
                'len' => max(0.0, min(100000.0, CatalogRepository::parseNumber((string)($_GET['len'] ?? '100')))),
                'layer' => in_array((string)($_GET['layer'] ?? ''), \MiPro\TrenchCalcEngine::STREET_LAYERS, true) ? (string)$_GET['layer'] : \MiPro\TrenchCalcEngine::STREET_LAYERS[1],
                'soil' => in_array((string)($_GET['soil'] ?? ''), \MiPro\TrenchCalcEngine::SOIL_TYPES, true) ? (string)$_GET['soil'] : \MiPro\TrenchCalcEngine::SOIL_TYPES[0],
                'year' => (int)($_GET['year'] ?? 2026) === 2021 ? 2021 : 2026,
            ];
            $hubData['calcIn'] = $hubCalcIn;
            $hubData['calc'] = $hub->excavationCalc($hubCalcIn['lv'], $hubCalcIn['mv'], $hubCalcIn['len'], $hubCalcIn['layer'], $hubCalcIn['soil'], $hubCalcIn['year']);
            $hubData['engineStages'] = $hub->engineStages();
            break;
        case 'cancelled':
            $hubData['rows'] = $hub->cancelledRows($hubQ);
            break;
        case 'ops':
            $hubOpsF = ['src' => trim((string)($_GET['src'] ?? '')), 'volt' => trim((string)($_GET['volt'] ?? '')), 'arch' => trim((string)($_GET['arch'] ?? ''))];
            $hubData['opsFilter'] = $hubOpsF;
            $hubData['opsFacets'] = $hub->opsFacets();
            $hubData['opsInOlap'] = $hub->opsInOlap();
            $hubData['paged'] = \MiPro\ContractsHubRepository::paginate($hub->ops($hubQ, $hubOpsF['src'], $hubOpsF['volt'], $hubOpsF['arch']), $hubPage);
            break;
        case 'stations':
            $hubData['rows'] = $hub->stations($hubQ);
            break;
    }
    $renderPage('contracts/index', ['pageTitle' => 'الكتالوج الهندسي الشامل — ' . $hubTabs[$hubTab][0]] + $hubData, 'contracts');
    exit;
}

if ($routePath === '/contracts/export' && $method === 'GET') {
    $hubExport = (new \MiPro\ContractsHubRepository($pdo))->export((string)($_GET['tab'] ?? ''), trim((string)($_GET['q'] ?? '')), trim((string)($_GET['code'] ?? '')),
        ['src' => trim((string)($_GET['src'] ?? '')), 'volt' => trim((string)($_GET['volt'] ?? '')), 'arch' => trim((string)($_GET['arch'] ?? ''))]); // batch 35: ops filters
    if ($hubExport === null) {
        http_response_code(404);
        echo 'لا يوجد تصدير لهذا التبويب';
        exit;
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="MI-PRO-' . $hubExport['name'] . '.csv"');
    $hubOut = fopen('php://output', 'w');
    fwrite($hubOut, "\xEF\xBB\xBF");
    foreach ($hubExport['rows'] as $hubRow) {
        fputcsv($hubOut, Helpers::csvSafeRow($hubRow)); // formula-injection guard (one helper for every CSV export)
    }
    fclose($hubOut);
    exit;
}

if ($routePath === '/catalog' && $method === 'GET') {
    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['category'] ?? ''));
    $catStatus = trim((string)($_GET['status'] ?? ''));
    if (!isset(CatalogRepository::CATALOG_STATUSES[$catStatus])) {
        $catStatus = '';
    }
    $page = max(1, (int)($_GET['page'] ?? 1));
    $paged = $catalogRepo->listPaginated($q, $cat, $page, 50, $catStatus);
    $categories = $catalogRepo->getCategories();
    // «الأسعار والمناطق» (owner's catalog v3, migration 083): a region column + the 20-region table of one item, display only
    $catHub = new \MiPro\ContractsHubRepository($pdo);
    $catRegions = $catHub->regions();
    $catRegionNo = (int)($_GET['region'] ?? 0);
    if (!isset($catRegions[$catRegionNo]) || $catRegionNo === 1) {
        $catRegionNo = 0; // 1 = جدة = the catalog price already shown
    }
    $catPricesCode = trim((string)($_GET['prices'] ?? ''));

    $renderPage('catalog/index', [
        'pageTitle'    => 'كتالوج بنود العقد الموحد',
        'items'        => $paged['items'],
        'total'        => $paged['total'],
        'page'         => $paged['page'],
        'pages'        => $paged['pages'],
        'categories'   => $categories,
        'search'       => $q,
        'category'     => $cat,
        'catStatus'    => $catStatus,
        'statusCounts' => $catalogRepo->catalogStatusCounts($q, $cat),
        'hubStats'     => $catHub->stats(),
        'regions'      => $catRegions,
        'regionNo'     => $catRegionNo,
        'regionPrices' => $catRegionNo > 0 ? $catHub->regionPricesFor($paged['items'], $catRegionNo) : [],
        'regionReady'  => $catHub->regionTableExists(),
        'pricesCode'   => $catPricesCode,
        'pricesTable'  => $catPricesCode !== '' ? $catHub->regionTable($catPricesCode) : null,
    ], 'catalog');
    exit;
}

// The catalog as CSV with the page's filters (search, category, status): both codes, both years' prices, the status
if ($routePath === '/catalog/export' && $method === 'GET') {
    $q = trim((string)($_GET['q'] ?? ''));
    $cat = trim((string)($_GET['category'] ?? ''));
    $catStatus = trim((string)($_GET['status'] ?? ''));
    if (!isset(CatalogRepository::CATALOG_STATUSES[$catStatus])) {
        $catStatus = '';
    }
    $rows = $catalogRepo->listFiltered($q, $cat, $catStatus);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mi-pro-catalog-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fputcsv($out, Helpers::csvSafeRow(['كود 2026', 'كود 2021', 'الوصف', 'التصنيف', 'الوحدة', 'سعر المقاول 2026', 'سعر المقاول 2021', 'سعر الاستشاري 2026', 'سعر الاستشاري 2021', 'الحالة', 'الأنواع']));
        // a missing price stays blank, never 0; stored values only (a blank 2021 consultant price is derived at pricing time)
        $num = static fn($v): string => $v === null ? '' : number_format((float)$v, 2, '.', '');
        foreach ($rows as $r) {
            $st = CatalogRepository::catalogStatus($r);
            $no2026 = $st === 'cancelled' || $st === 'only2021'; // a 2021 code has no 2026 price (resolvePriceForOrder)
            fputcsv($out, Helpers::csvSafeRow([ // formula-injection guard (one helper for every CSV export)
                (string)$r['item_code'],
                (string)($r['code_2021'] ?? ''),
                (string)$r['description'],
                (string)$r['category'],
                (string)$r['unit'],
                $no2026 ? '' : $num($r['contractor_price'] ?? null),
                $num($r['price_2021'] ?? null),
                $no2026 ? '' : $num($r['consultant_price'] ?? null),
                $num($r['consultant_price_2021'] ?? null),
                CatalogRepository::CATALOG_STATUSES[$st],
                (string)($r['wo_types'] ?? ''),
            ]));
        }
        fclose($out);
    }
    exit;
}

if ($routePath === '/catalog/save' && $method === 'POST') {
    Auth::requirePermission('catalog.edit');
    $requirePostCsrf('/catalog');

    $code = trim((string)($_POST['item_code'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    // Empty fields = not given: an existing item keeps its value (CatalogRepository::upsertTracked)
    $unit = trim((string)($_POST['unit'] ?? ''));
    $cat  = trim((string)($_POST['category'] ?? ''));
    // An empty price field = not given: an existing item keeps its price (an empty field is never an official 0);
    // a new item gets contractor 0 / consultant = contractor (CatalogRepository::upsertTracked).
    $cPrice = $postNumber('contractor_price', 'سعر المقاول', '/catalog');
    $sPrice = $postNumber('consultant_price', 'سعر الاستشاري', '/catalog');
    $woTypes = trim((string)($_POST['wo_types'] ?? ''));

    if ($code === '' || $desc === '') {
        Security::flash('error', 'رقم البند والوصف حقول مطلوبة.');
        Helpers::redirect('/catalog');
    }

    try {
        $tracked = $catalogRepo->upsertTracked([
            'item_code'        => Helpers::strSub($code, 0, 40),
            'description'      => Helpers::strSub($desc, 0, 500),
            'unit'             => $unit !== '' ? Helpers::strSub($unit, 0, 40) : null,
            'category'         => $cat !== '' ? Helpers::strSub($cat, 0, 100) : null,
            'contractor_price' => $cPrice,
            'consultant_price' => $sPrice,
            'wo_types'         => $woTypes !== '' ? Helpers::strSub($woTypes, 0, 100) : null,
        ]);
    } catch (PDOException $e) {
        $flashDbError($e, 'catalog/save', 'ما اتحفظش البند: ');
        Helpers::redirect('/catalog');
    }
    [$repriced, $repriceError] = $autoRepriceForCatalog($tracked['change'] !== null ? [$tracked['change']] : []);

    Security::flash('success', ($tracked['action'] === 'inserted' ? "تم إضافة البند ({$code}) إلى كتالوج العقد." : "تم تحديث البند ({$code}) بنجاح.") . $repriced);
    if ($repriceError !== '') {
        Security::flash('error', $repriceError);
    }
    Helpers::redirect('/catalog');
}

if ($routePath === '/catalog/import' && $method === 'POST') {
    Auth::requirePermission('catalog.edit');
    $requirePostCsrf('/catalog');

    $file = $_FILES['catalog_file'] ?? null;
    if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        Security::flash('error', 'يرجى اختيار ملف Excel (.xlsx) أو CSV صالح للاستيراد.');
        Helpers::redirect('/catalog');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true)) {
        Security::flash('error', 'صيغة الملف غير مدعومة. يرجى رفع ملف .xlsx أو .csv.');
        Helpers::redirect('/catalog');
    }

    $result = null;
    try {
        $rows = SimpleXlsx::readFile((string)$file['tmp_name'], $ext);
        $result = $catalogRepo->importRows($rows); // one transaction: all accepted rows or none
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', 'تعذر استيراد الملف: ' . $e->getMessage());
    } catch (PDOException $e) {
        $flashDbError($e, 'catalog/import', 'تعذر استيراد الملف (ما اتحفظش أي صف): ');
    } catch (Throwable $e) {
        Security::flash('error', 'تعذر استيراد الملف: ' . $e->getMessage());
    }
    if ($result !== null) {
        [$repriced, $repriceError] = $autoRepriceForCatalog($result['changes']);
        Security::flash(
            'success',
            sprintf('تم استيراد كتالوج العقد بنجاح: %d جديد، %d محدث، %d متجاوز.', $result['inserted'], $result['updated'], $result['skipped']) . $repriced
        );
        if ($result['rejected'] !== []) {
            Security::flash('error', 'اترفض ' . count($result['rejected']) . ' صف وما اتحفظش (سعر غير صحيح): ' . implode(' | ', array_slice($result['rejected'], 0, 10))
                . (count($result['rejected']) > 10 ? ' …' : ''));
        }
        if ($repriceError !== '') {
            Security::flash('error', $repriceError);
        }
    }
    Helpers::redirect('/catalog');
}

if ($method === 'POST' && preg_match('#^/catalog/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('catalog.edit');
    $requirePostCsrf('/catalog');
    try {
        $catalogRepo->delete((int)$m[1]);
        Security::flash('success', 'تم حذف البند من الكتالوج.');
    } catch (PDOException $e) {
        $flashDbError($e, 'catalog/delete', 'ما اتحذفش البند: ');
    }
    Helpers::redirect('/catalog');
}

// -------------------------------------------------------------------------
// Task 1: Orders List (/orders) & Manual Create (/orders/create)
// -------------------------------------------------------------------------
// Instant CSV Export of Filtered Work Orders (GET /orders/export.csv)
if ($routePath === '/orders/export.csv' && $method === 'GET') {
    $search      = trim((string)($_GET['q'] ?? ''));
    $status      = trim((string)($_GET['status'] ?? ''));
    $priceYear   = trim((string)($_GET['price_year'] ?? ''));
    $stage       = trim((string)($_GET['stage'] ?? ''));
    $onlyStarred = ((string)($_GET['starred'] ?? '') === '1');
    if (!in_array($status, Helpers::allowedStatuses(), true)) {
        $status = '';
    }
    if (!in_array($priceYear, ['2026', '2021'], true)) {
        $priceYear = '';
    }
    if (!in_array($stage, ['no_docs', 'prep', 'review_boq', 'certified', 'collected', 'alerts'], true) && !isset(WorkOrderRepository::DECISION_STAGES[$stage])) {
        $stage = '';
    }
    $paged = $woRepo->listPaginated($search, $status, 1, 200, $priceYear, $stage, $onlyStarred);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mi-pro-orders-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        fputcsv($out, ['رقم أمر العمل', 'النوع', 'رقم العقد', 'سنة الأسعار', 'الموقع', 'المستندات', 'البنود', 'إجمالي المقاول', 'إجمالي الاستشاري', 'الجاهزية %', 'الحالة', 'آخر تعديل']);
        foreach ($paged['items'] as $o) {
            fputcsv($out, [
                (string)$o['wo_number'],
                (string)$o['wo_type'],
                (string)$o['contract_no'],
                $o['price_year'] !== null ? (string)$o['price_year'] : 'غير محددة',
                (string)$o['location'],
                (int)($o['docs_count'] ?? 0),
                (int)($o['items_count'] ?? 0),
                number_format((float)$o['contractor_total'], 2, '.', ''),
                number_format((float)$o['consultant_total'], 2, '.', ''),
                (int)($o['readiness_score'] ?? 0),
                Helpers::statusMeta((string)$o['status'])['label'],
                (string)$o['updated_at'],
            ]);
        }
        fclose($out);
    }
    exit;
}

// AJAX Star / Favorite Order Toggle (POST /orders/{id}/star)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/star$#', $routePath, $m)) {
    header('Content-Type: application/json; charset=UTF-8');
    // review LOW 9 (2026-12-10): starring is a write — orders.edit (there is no star permission of its own); JSON 403 for the
    // header button's fetch, the same answer as Auth::requirePermission
    if (!Auth::can('orders.edit')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => Helpers::canSeeTech() ? 'صلاحية غير كافية (orders.edit)' : 'مالكش صلاحية تعديل الأمر'], JSON_UNESCAPED_UNICODE); // batch 28b
        exit;
    }
    $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
    if (!Security::verifyCsrf($csrf)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => Helpers::canSeeTech() ? 'CSRF invalid' : 'انتهت الجلسة، حدّث الصفحة وحاول تاني'], JSON_UNESCAPED_UNICODE); // batch 28b
        exit;
    }
    $newStar = $woRepo->toggleStar((int)$m[1]);
    echo json_encode(['ok' => true, 'is_starred' => $newStar, 'starred_count' => $woRepo->countStarred()], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($routePath === '/orders' && $method === 'GET') {
    $search      = trim((string)($_GET['q'] ?? ''));
    $status      = trim((string)($_GET['status'] ?? ''));
    $priceYear   = trim((string)($_GET['price_year'] ?? ''));
    $stage       = trim((string)($_GET['stage'] ?? ''));
    $onlyStarred = ((string)($_GET['starred'] ?? '') === '1');
    $page        = max(1, (int)($_GET['page'] ?? 1));
    if (!in_array($status, Helpers::allowedStatuses(), true)) {
        $status = '';
    }
    if (!in_array($priceYear, ['2026', '2021'], true)) {
        $priceYear = '';
    }
    if (!in_array($stage, ['no_docs', 'prep', 'review_boq', 'certified', 'collected', 'alerts'], true) && !isset(WorkOrderRepository::DECISION_STAGES[$stage])) {
        $stage = '';
    }

    $counts       = $woRepo->getCounts($search);
    $paged        = $woRepo->listPaginated($search, $status, $page, 50, $priceYear, $stage, $onlyStarred);
    $pipeline     = $woRepo->getExecutivePipelineSummary();
    $starredCount = $woRepo->countStarred();

    $renderPage('orders/index', [
        'pageTitle'    => 'سجل أوامر العمل',
        'counts'       => $counts,
        'orders'       => $paged['items'],
        'total'        => $paged['total'],
        'page'         => $paged['page'],
        'pages'        => $paged['pages'],
        'search'       => $search,
        'status'       => $status,
        'priceYear'    => $priceYear,
        'stage'        => $stage,
        'onlyStarred'  => $onlyStarred,
        'starredCount' => $starredCount,
        'pipeline'     => $pipeline,
        'woTypes'      => Helpers::commonWoTypes(),
        'contracts'    => $woRepo->listContracts(),
    ], 'orders');
    exit;
}

if ($routePath === '/orders/create') {
    Auth::requirePermission('orders.create'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $errors = [];
    $old = [
        'wo_number'   => '',
        'wo_type'     => '',
        'contract_no' => '',
        'location'    => '',
    ];
    // Step 1.11 (USER_INPUT_AUDIT #2): the user types the NUMBER only. Its header (type, contract → price year) comes
    // from أولاب (OLAP): one OLAP job → taken as is; several → the user picks one from the list ($olapChoices);
    // none → the number is not in OLAP and type / contract are typed by hand (the exception, $manualHeader).
    $olapChoices = [];
    $manualHeader = false;

    if ($method === 'POST') {
        $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
        $old = [
            'wo_number'   => trim((string)($_POST['wo_number'] ?? '')),
            'wo_type'     => trim((string)($_POST['wo_type'] ?? '')),
            'contract_no' => trim((string)($_POST['contract_no'] ?? '')),
            'location'    => trim((string)($_POST['location'] ?? '')),
        ];

        if (!Security::verifyCsrf($csrf)) {
            $errors['form'] = 'انتهت صلاحية رمز الحماية (CSRF). يرجى إعادة إرسال النموذج.';
        } else {
            if ($old['wo_number'] === '') {
                $errors['wo_number'] = 'رقم أمر العمل مطلوب.';
            } elseif (!preg_match('/^[0-9]+$/', $old['wo_number'])) {
                $errors['wo_number'] = 'رقم أمر العمل يجب أن يتكون من أرقام فقط (0-9).';
            } elseif (strlen($old['wo_number']) > 32) {
                $errors['wo_number'] = 'رقم أمر العمل طويل جداً (الحد الأقصى 32 رقماً).';
            } else {
                // A number that exists in أولاب (OLAP) takes its header from OLAP — no manual header: a typed type /
                // contract must be one of its OLAP jobs.
                $olapJobs = (new OlapReportImporter($pdo))->findStaged($old['wo_number']);
                $olapKeys = array_map(static fn($j) => $j['wo_type_code'] . ' / ' . $j['contract_no'], $olapJobs);
                $picked = trim((string)($_POST['olap_job'] ?? ''));
                if ($olapJobs === []) {
                    $manualHeader = true;
                } elseif ($old['wo_type'] !== '' || $old['contract_no'] !== '') {
                    if (!in_array($old['wo_type'] . ' / ' . $old['contract_no'], $olapKeys, true)) {
                        $errors['wo_number'] = 'أمر العمل ' . $old['wo_number'] . ' موجود في أولاب (OLAP) برأس: ' . implode('، ', $olapKeys) . ' (نوع / عقد). اختر النوع والعقد المطابقين — رأس الأمر يؤخذ من أولاب ولا يُدخل يدوياً.';
                        $olapChoices = count($olapJobs) > 1 ? $olapJobs : [];
                    }
                } elseif (count($olapJobs) === 1) {
                    $old['wo_type'] = (string)$olapJobs[0]['wo_type_code'];
                    $old['contract_no'] = (string)$olapJobs[0]['contract_no'];
                } elseif ($picked !== '' && in_array(str_replace('|', ' / ', $picked), $olapKeys, true)) {
                    [$old['wo_type'], $old['contract_no']] = explode('|', $picked, 2);
                } else {
                    $olapChoices = $olapJobs;
                    $errors['olap_job'] = 'رقم الأمر ' . $old['wo_number'] . ' له ' . count($olapJobs) . ' أوامر في أولاب (نوع / عقد مختلف) — اختر الأمر المقصود.';
                }

                if (!isset($errors['wo_number']) && !isset($errors['olap_job'])
                    && $woRepo->existsByKey($old['wo_number'], $old['wo_type'], $old['contract_no'])
                    && $woRepo->findHeaderOnlyIdByKey($old['wo_number'], $old['wo_type'], $old['contract_no']) === null) {
                    // Phase 1 key = number + type + contract (one number may carry several OLAP jobs). A header-only
                    // OLAP row with this key is not a duplicate: create() reuses it.
                    $errors['wo_number'] = 'أمر العمل (' . $old['wo_number'] . ' / نوع ' . $old['wo_type'] . ' / عقد ' . $old['contract_no'] . ') مسجل مسبقاً في النظام.';
                }
            }

            if ($manualHeader) {
                if ($old['wo_type'] === '') {
                    $errors['wo_type'] = 'الرقم غير موجود في أولاب — أدخل نوع أمر العمل (مثل 402، 430، 450).';
                } elseif (Helpers::strLen($old['wo_type']) > 20) {
                    $errors['wo_type'] = 'نوع أمر العمل طويل جداً (الحد الأقصى 20 حرفاً).';
                }
                if (Helpers::strLen($old['contract_no']) > 60) {
                    $errors['contract_no'] = 'رقم العقد طويل جداً (الحد الأقصى 60 حرفاً).';
                }
            }

            if (Helpers::strLen($old['location']) > 255) {
                $errors['location'] = 'الموقع طويل جداً (الحد الأقصى 255 حرفاً).';
            }

            if ($errors === []) {
                try {
                    $newId = $woRepo->create($old, $currentUser['id']);
                    $rulesEngine->evaluate($newId);
                    Security::flash('success', 'تم إنشاء أمر العمل رقم ' . $old['wo_number'] . ($manualHeader ? ' بنجاح (رأس يدوي: الرقم غير موجود في أولاب).' : ' بنجاح — النوع ' . $old['wo_type'] . ' والعقد ' . $old['contract_no'] . ' من أولاب.'));
                    Helpers::redirect('/orders/' . $newId);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {
                        $errors['wo_number'] = 'رقم أمر العمل (' . $old['wo_number'] . ') مسجل مسبقاً في النظام.';
                    } else {
                        $errors['form'] = 'حدث خطأ أثناء حفظ أمر العمل. يرجى المحاولة مرة أخرى.';
                    }
                }
            }
        }
    }

    $renderPage('orders/create', [
        'pageTitle'    => 'أمر عمل جديد',
        'errors'       => $errors,
        'old'          => $old,
        'woTypes'      => Helpers::commonWoTypes(),
        'contracts'    => $woRepo->listContracts(),
        'olapChoices'  => $olapChoices,
        'manualHeader' => $manualHeader,
    ], 'orders');
    exit;
}

// -------------------------------------------------------------------------
// Order-Scoped Routes (/orders/{id}/...)
// -------------------------------------------------------------------------

// Status Change (POST /orders/{id}/status)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/status$#', $routePath, $m)) {
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId);

    $order = $woRepo->findById($orderId);
    if ($order === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
        exit;
    }

    $toStatus = trim((string)($_POST['to_status'] ?? ''));
    $note = Helpers::strSub(trim((string)($_POST['note'] ?? '')), 0, 1000);

    if (!in_array($toStatus, Helpers::allowedStatuses(), true)) {
        Security::flash('error', 'الحالة المختارة غير صالحة.');
        Helpers::redirect('/orders/' . $orderId);
    }

    $fromStatus = (string)$order['status'];
    if ($toStatus === $fromStatus) {
        Security::flash('info', 'حالة أمر العمل الحالية هي نفسها الحالة المختارة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=log');
    }

    // Strict RBAC + Zero-Bypass Governance Gate (Principles 8 & 9 + AC-09 Site Questions Gate)
    if ($toStatus === 'approved') {
        Auth::requirePermission('orders.approve');
        $eval = $rulesEngine->evaluate($orderId);
        if ($eval['errors'] > 0) {
            $auditLogger->log($orderId, 'approval.blocked', $currentUser['id'], Auth::role(), ['status' => $fromStatus], ['errors' => $eval['errors']], 'تم منع الاعتماد لوجود أخطاء حرجة غير محلولة');
            Security::flash(
                'error',
                "مُنع الاعتماد تلقائياً (سياسة الصفر تنازل): يوجد {$eval['errors']} خطأ حرج مفتوح (مثل بنود مستخرجة آلياً غير مؤكدة D-09 أو أسعار ناقصة D-03B). عالجها أولاً من تبويب «المراجعة» و«بيان الأعمال»."
            );
            Helpers::redirect('/orders/' . $orderId . '?tab=review');
        }
        $qGate = $siteQService->checkApprovalGate($orderId);
        if ($qGate['blocked']) {
            $auditLogger->log($orderId, 'approval.blocked_site_questions', $currentUser['id'], Auth::role(), ['status' => $fromStatus], ['unanswered' => $qGate['unanswered_count']], $qGate['message']);
            Security::flash('error', $qGate['message']);
            Helpers::redirect('/orders/' . $orderId . '?tab=review');
        }
        // Review of track-ui H2 (RN-061 §5/§6): a red frame marker or an amber one without a recorded decision blocks
        // the approval (WorkOrderRepository::changeStatus enforces the same gate on every other path).
        $fGate = $frameChecks->approvalGate($orderId);
        if ($fGate['blocked']) {
            $auditLogger->log($orderId, 'approval.blocked_frame_checks', $currentUser['id'], Auth::role(), ['status' => $fromStatus],
                ['markers' => array_map(static fn(array $mk): array => ['code' => $mk['code'], 'tone' => $mk['tone'], 'key' => $mk['key']], $fGate['markers'])], $fGate['message']);
            Security::flash('error', $fGate['message']);
            Helpers::redirect('/orders/' . $orderId . '?tab=review');
        }
    } else {
        Auth::requirePermission('orders.ready');
    }

    try {
        // an approval = status + line lock + version snapshot in ONE transaction (WorkOrderRepository::changeStatus)
        $woRepo->changeStatus($orderId, $fromStatus, $toStatus, $currentUser['id'], $note);
    } catch (\DomainException $e) { // the frame gate inside the status write (a decision / change in between)
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    if ($toStatus === 'approved') {
        $learningSvc->onOrderApproved($orderId);
    }
    $auditLogger->log($orderId, 'status.changed', $currentUser['id'], Auth::role(), ['status' => $fromStatus], ['status' => $toStatus], $note);
    Security::flash('success', 'تم تحديث حالة أمر العمل وتسجيل التغيير في سجل التدقيق.');
    Helpers::redirect('/orders/' . $orderId . '?tab=log');
}

// One-Click Auto-Prepare BOQ Pipeline (POST /orders/{id}/auto-prepare)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/auto-prepare$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId);
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً لإعادة التجهيز.');
        Helpers::redirect('/orders/' . $orderId);
    }
    // ق-ز (owner register 2026-12-09, ROADMAP أ2): ONE build button «جهّز المقايسة». With attachments it builds from them
    // (below); an order with no attachment (the same test the page uses to show the scenario fields, 1.11 #8) falls back
    // to the scenario build. The preview's confirmation posts back here and takes the same branch.
    if ($docRepo->listByOrder($orderId) === [] && !$woRepo->hasEnteredBuildInputs($orderId)) { // review M1: entered inputs → built from them
        $res = $scenarioBuild($orderId, $order, '/orders/' . $orderId . '?tab=review');
        Security::flash(
            'success',
            "جهّز المقايسة بالسيناريو (الأمر مالوش مرفقات): {$res['trench_items']} بنود حفريات وإعادة + {$res['work_items']} بنود كابلات واختبارات ومختبر — راجعها وأكّدها من المراجعة السريعة."
        );
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    // spec §3-6: the pending documents are read first (inputs, outside the guard), then the BOQ build is previewed /
    // confirmed as ONE transaction (G4: no half-done preparation)
    $parsedDocs = $prepService->parsePendingDocuments($orderId);
    try {
        $res = $guardedBoqAction('auto-prepare', $orderId, '/orders/' . $orderId . '?tab=review', $autoPrepareRun($orderId, $parsedDocs),
            ['lock_message' => 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً لإعادة التجهيز.']);
    } catch (\InvalidArgumentException $e) { // batch 25 review M-1: a refused line is a message, never a 500 (nothing written)
        Security::flash('error', $e->getMessage() . ' — ما اتجهزتش المقايسة (ما اتغيرش أي بند).');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $autoMeta = $res['auto_meta'];
    $metaSuffix = $autoMeta['updated_fields'] !== [] ? (' · تم إكمال ' . count($autoMeta['updated_fields']) . ' حقول تلقائياً') : '';
    if (!empty($res['ocr_trenches_rejected'])) {
        $metaSuffix .= ' · ⚠ أطوال كروكي مرفوضة لأنها أطول من الكابل المسحوب (راجعها من المستند وأدخلها يدوياً): ' . implode('، ', $res['ocr_trenches_rejected']);
    }
    if (!empty($res['trench_duplicates_skipped'])) {
        $metaSuffix .= ' · تم تجاهل ' . (int)$res['trench_duplicates_skipped'] . ' صف حفرية مكرر من نفس الكروكي';
    }
    if (!empty($res['trench_replaced'])) { // batch 32 (G1): the old auto rows archived for the sketch section's new reading
        $metaSuffix .= ' · اتأرشف ' . (int)$res['trench_replaced'] . ' صف حفر آلي من قراءة قديمة للكروكي واتبدل بقراءته الجديدة'
            . (!empty($res['trench_kept_edited']) ? ' (ما اتغيرش: ' . implode('، ', (array)$res['trench_kept_edited']) . ')' : '');
    }
    if (!empty($res['trench_needs_choice'])) { // batch 32 review HIGH-1: the employee chooses, nothing replaced
        $metaSuffix .= ' · ' . (string)$res['trench_needs_choice'];
    }
    if (!empty($res['smart_skipped_rejected'])) {
        $metaSuffix .= ' · ما رجعتش بنود شلتها قبل كده: ' . implode('، ', $res['smart_skipped_rejected']);
    }
    if (!empty($res['missing_sources'])) { // decision D5: stated, never a refusal
        $metaSuffix .= ' · مصادر ناقصة: ' . implode('، ', $res['missing_sources']);
    }
    foreach ((array)($res['lab_alerts'] ?? []) as $labAlert) {
        $metaSuffix .= ' · ⚠ ' . $labAlert;
    }
    // batch 25 M3: no contract on the header nor in OLAP — «عقد غير معروف», the order stays unpriced (never a guessed contract)
    foreach (array_unique(array_merge((array)($res['meta_alerts'] ?? []), (array)($autoMeta['alerts'] ?? []))) as $metaAlert) {
        $metaSuffix .= ' · ⚠ ' . $metaAlert;
    }
    Security::flash(
        'success',
        sprintf(
            'جهّز المقايسة من المرفقات — اكتمل التجهيز التلقائي السريع: %d مستندات مقروءة، %d صفوف حفرية من الكروكي، %d بنود حفريات، %d بنود حصر، %d بنود فنية مستنتجة من المرفقات — الجاهزية %d%%%s.',
            $res['parsed_docs'],
            (int)($res['ocr_trenches'] ?? 0),
            $res['trench_items'],
            $res['qty_items'],
            (int)($res['smart_staged'] ?? 0),
            $res['score'],
            $metaSuffix
        )
    );
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Apply Proactive Smart Suggestions (POST /orders/{id}/suggestions/apply)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/suggestions/apply$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $onlyCode = trim((string)($_POST['item_code'] ?? ''));
    $customQtyRaw = trim((string)($_POST['custom_qty'] ?? ''));
    $customQty = $postNumber('custom_qty', 'الكمية', '/orders/' . $orderId . '?tab=review');
    $customQty = $customQty !== null && $customQty > 0 ? $customQty : null;
    // a line removed from this order does not come back as a suggestion (owner 2026-12-08); the catalog / manual add
    // stays open for adding it on purpose
    $rejectedCodes = $boqRepo->rejectedSuggestionCodes($orderId);
    if ($onlyCode !== '' && isset($rejectedCodes[\MiPro\BoqRepository::normCode($onlyCode)])) {
        Security::flash('error', "البند {$onlyCode} اتشال من الأمر قبل كده، فمش هيرجع من الاقتراحات. لو محتاجه ضيفه من بيان الأعمال.");
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $suggestions = $smartEngine->buildSuggestions(
        $order,
        $boqRepo->listByOrder($orderId),
        $excelParser->listMaterials($orderId),
        $sapRepo->listByWoNumber((string)$order['wo_number']),
        $trenchCalc->listCalcTrenchRows($orderId),
        $ocrService->listByOrder($orderId)
    );
    // «تطبيق الكل» never brings back an item removed from this order
    [$suggestions, $skippedRejected] = \MiPro\BoqPreparationService::withoutRejected($suggestions, $rejectedCodes);
    // «تطبيق الكل» leaves the cards of an unconfirmed material link: say how many, each is applied from its card
    $leftUnconfirmed = static function (mixed $res): bool {
        $n = is_array($res) ? (int)($res['skipped_unconfirmed'] ?? 0) : 0;
        if ($n > 0) {
            Security::flash('warning', "سيبنا {$n} كارت من ربط مادة لسه مش مؤكد (مقترح أو متعارض) — راجع كل واحد في تبويب المراجعة وطبّقه من كارته.");
        }
        return $n > 0;
    };
    try {
        $res = $guardedBoqAction('suggestions.apply', $orderId, '/orders/' . $orderId . '?tab=review',
            static fn() => $smartEngine->applySuggestions($order, $suggestions, $onlyCode !== '' ? $onlyCode : null, $currentUser['id'], Auth::role(), $customQty),
            ['on_noop' => static function (mixed $noopRes) use ($orderId, $skippedRejected, $leftUnconfirmed): void {
                if ($skippedRejected !== []) {
                    Security::flash('warning', 'ما رجعتش بنود شلتها قبل كده من الأمر: ' . implode('، ', $skippedRejected) . ' (لو محتاجها ضيفها بالبند).');
                }
                if (!$leftUnconfirmed($noopRes)) {
                    Security::flash('info', 'كل المقترحات مطبّقة مسبقاً على بيان الأعمال.');
                }
                Helpers::redirect('/orders/' . $orderId . '?tab=review');
            }]);
    } catch (\InvalidArgumentException $e) { // batch 25 review M-1: a refused line is a message, never a 500 (nothing written)
        Security::flash('error', $e->getMessage() . ' — ما اتطبقتش المقترحات (ما اتغيرش أي بند).');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $rulesEngine->evaluate($orderId);
    if ($skippedRejected !== []) {
        Security::flash('warning', 'ما رجعتش بنود شلتها قبل كده من الأمر: ' . implode('، ', $skippedRejected) . ' (لو محتاجها ضيفها بالبند).');
    }
    $hasLeft = $leftUnconfirmed($res);
    if ($res['applied'] > 0) {
        Security::flash('success', "تم تطبيق {$res['applied']} مقترحاً ذكياً بقيمة " . number_format($res['total_value'], 2) . " ر.س وتحديث بيان الأعمال والجاهزية.");
    } elseif (!$hasLeft) {
        Security::flash('info', 'كل المقترحات مطبّقة مسبقاً على بيان الأعمال.');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=' . ($onlyCode !== '' ? 'review' : 'boq'));
}

// «اتراجع» — the 2026 template header was reviewed visually before signing (new-employee guide pre-export check, coordinator
// 2026-12-10): one audit_events row (RulesEngine::HEADER_REVIEW_EVENT) with the reviewer + time, the same logger as the D-09
// confirmation; no new table, no money. orders.edit, CSRF, the approved lock respected; a second click records nothing.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/header-review$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $back = '/orders/' . $orderId . '?tab=review#pre-export-checks';
    $requirePostCsrf($back);
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect($back);
    }
    if (\MiPro\PricingService::detectPriceYear($order) !== 2026) {
        Security::flash('info', 'مراجعة ترويسة قالب 2026 لأوامر عقد 2026 بس.');
        Helpers::redirect($back);
    }
    // a review still valid for the current frame totals is not recorded twice; totals changed since = a new review (LOW 5)
    $hrSeen = $pdo->prepare('SELECT after_json FROM audit_events WHERE work_order_id = :wo AND event_type = :ev ORDER BY id DESC LIMIT 1');
    $hrSeen->execute([':wo' => $orderId, ':ev' => RulesEngine::HEADER_REVIEW_EVENT]);
    $hrLast = $hrSeen->fetchColumn();
    if ($hrLast !== false && RulesEngine::headerReviewCurrent($pdo, $orderId, (string)$hrLast)) {
        Security::flash('info', 'مراجعة الترويسة متسجّلة قبل كده.');
        Helpers::redirect($back);
    }
    $auditLogger->log($orderId, RulesEngine::HEADER_REVIEW_EVENT, (int)$currentUser['id'], Auth::role(), null,
        ['reviewed' => true] + RulesEngine::headerReviewTotals($pdo, $orderId), 'المراجعة البصرية لترويسة قالب 2026 قبل التوقيع — اتراجعت');
    Security::flash('success', 'اتسجّلت مراجعة ترويسة قالب 2026 باسمك.');
    Helpers::redirect($back);
}

// Reject Smart Suggestion with Mandatory Short Reason (POST /orders/{id}/suggestions/reject)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/suggestions/reject$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    $itemCode = strtoupper(trim((string)($_POST['item_code'] ?? '')));
    $reason = trim((string)($_POST['rejection_reason'] ?? ''));
    $sourceId = trim((string)($_POST['source_id'] ?? 'S-01'));
    $tier = trim((string)($_POST['confidence_tier'] ?? 'B'));
    $suggQty = (float)($_POST['suggested_qty'] ?? 0);
    $sourceHash = trim((string)($_POST['source_hash'] ?? ''));

    if ($itemCode === '' || $reason === '') {
        Security::flash('error', 'يرجى اختيار سبب الرفض من القائمة قبل رفض المقترح.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $smartEngine->recordFeedback(
        $orderId,
        (string)($order['wo_type'] ?? ''),
        $itemCode,
        $sourceId,
        $tier,
        'rejected',
        $reason,
        $suggQty,
        null,
        $sourceHash,
        (int)$currentUser['id'],
        Auth::role()
    );
    Security::flash('success', "تم رفض المقترح {$itemCode} (السبب: {$reason}) ولن يتكرر ما لم يتغير مصدره.");
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Smart Auto-Fill Empty Order Metadata (POST /orders/{id}/meta/autofill)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/meta/autofill$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] !== 'approved') {
        $res = $smartEngine->autoFillOrderMetadata(
            $order,
            $ocrService->listByOrder($orderId),
            $excelParser->listMaterials($orderId),
            $trenchCalc->listCalcTrenchRows($orderId)
        );
        if ($res['updated_fields'] !== []) {
            $auditLogger->log($orderId, 'order.meta_autofilled', $currentUser['id'], Auth::role(), null, $res['updated_fields'], 'إكمال تلقائي لبيانات أمر العمل الناقصة من المستندات');
            $rulesEngine->evaluate($orderId);
            Security::flash('success', 'تم الإكمال التلقائي لـ ' . count($res['updated_fields']) . ' حقل ناقص من المستندات والبيانات المتاحة.');
        } elseif ($res['alerts'] === []) {
            Security::flash('info', 'جميع الحقول القابلة للاستنتاج مكتملة بالفعل.');
        }
        foreach ($res['alerts'] as $metaAlert) { // batch 25 M3: «عقد غير معروف» — the order stays unpriced
            Security::flash('warning', $metaAlert);
        }
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
}

// AJAX Guided Step-by-Step Quick Review Endpoint (POST /orders/{id}/boq/{itemId}/quick-review)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/quick-review$#', $routePath, $m)) {
    header('Content-Type: application/json; charset=UTF-8');
    if (!Auth::can('orders.verify')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'لا تملك صلاحية التأكيد والمراجعة.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $csrf = isset($_POST['_csrf_token']) ? (string)$_POST['_csrf_token'] : null;
    if (!Security::verifyCsrf($csrf)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'رمز الحماية CSRF غير صالح.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $orderId = (int)$m[1];
    $itemId  = (int)$m[2];
    $order = $woRepo->findById($orderId);
    if ($order === null || (string)$order['status'] === 'approved') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'أمر العمل غير قابل للتعديل.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $qtyRaw = trim((string)($_POST['quantity'] ?? ''));
    $newQty = null;
    $curItem = null;
    if ($qtyRaw !== '') {
        try {
            $newQty = Helpers::parseUserNumber($qtyRaw, 'الكمية');
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => Helpers::userText($e->getMessage(), 'الكمية مش مقروءة — اكتبها رقم')], JSON_UNESCAPED_UNICODE); // batch 28b
            exit;
        }
        foreach ($boqRepo->listByOrder($orderId) as $bi) {
            if ((int)$bi['id'] === $itemId) {
                $curItem = $bi;
                break;
            }
        }
    }
    $reviewItem = static function () use ($boqRepo, $orderId, $itemId, $curItem, $newQty, $currentUser): void {
        if ($curItem !== null && $newQty !== null && $newQty > 0) {
            $boqRepo->updateItem(
                $orderId,
                $itemId,
                $newQty,
                $curItem['contractor_unit_price'] !== null ? (float)$curItem['contractor_unit_price'] : null,
                $curItem['consultant_unit_price'] !== null ? (float)$curItem['consultant_unit_price'] : null,
                trim((string)($_POST['notes'] ?? ($curItem['notes'] ?? ''))),
                $currentUser['id']
            );
        }
        $boqRepo->verifyItem($orderId, $itemId, $currentUser['id']);
    };
    // spec B4: a quick review that CHANGES the quantity is previewed (JSON needs_confirm + token) and confirmed; a plain
    // confirmation of the line as it is stays one click
    if ($curItem !== null && $newQty !== null && $newQty > 0 && abs($newQty - (float)$curItem['quantity']) >= 0.0005) {
        $guardedBoqAction('boq.quick-review', $orderId, '/orders/' . $orderId . '?tab=review', $reviewItem, ['json' => true]);
    } else {
        $reviewItem();
    }
    $eval = $rulesEngine->evaluate($orderId);
    $freshOrder = $woRepo->findById($orderId);
    $remaining = 0;
    foreach (CalculationEngine::countedItems($boqRepo->listByOrder($orderId)) as $bi) { // review M-A: excluded lines are not «unreviewed»
        if ((string)($bi['verification_state'] ?? '') === 'auto_extracted') {
            $remaining++;
        }
    }
    $auditLogger->log($orderId, 'boq.quick_reviewed', $currentUser['id'], Auth::role(), ['item_id' => $itemId], ['qty' => $qtyRaw, 'remaining' => $remaining], 'تأكيد سريع من شاشة المراجعة خطوة بخطوة');
    echo json_encode([
        'ok'                   => true,
        'remaining_unverified' => $remaining,
        'readiness_score'      => $eval['score'],
        'errors'               => $eval['errors'],
        'contractor_total'     => number_format((float)($freshOrder['contractor_total'] ?? 0), 2),
        'consultant_total'     => number_format((float)($freshOrder['consultant_total'] ?? 0), 2),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Inline Multi-File Drag-Drop Upload Directly Inside Any Order (POST /orders/{id}/documents/upload-batch)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/upload-batch$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    $files = $_FILES['batch_files'] ?? null;
    if (!is_array($files) || empty($files['name']) || !is_array($files['name'])) {
        Security::flash('error', 'لم يتم اختيار أي ملفات للرفع.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }
    $uploaded = 0;
    $skippedDup = 0;
    $failedFiles = []; // every file not taken, with its reason (shown + error_log; never dropped silently)
    $count = count($files['name']);
    for ($i = 0; $i < $count; $i++) {
        $upErr = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($upErr !== UPLOAD_ERR_OK) {
            if ($upErr !== UPLOAD_ERR_NO_FILE) {
                $failedFiles[] = ['name' => basename((string)($files['name'][$i] ?? '')), 'reason' => IntakeService::uploadErrorReason($upErr)];
                error_log('[MI PRO] /orders/' . $orderId . '/documents/upload-batch file «' . basename((string)($files['name'][$i] ?? '')) . '»: upload error ' . $upErr);
            }
            continue;
        }
        $f = [
            'name'     => basename((string)$files['name'][$i]),
            'type'     => (string)($files['type'][$i] ?? ''),
            'tmp_name' => (string)($files['tmp_name'][$i] ?? ''),
            'error'    => (int)$files['error'][$i],
            'size'     => (int)($files['size'][$i] ?? 0),
        ];
        try {
            $ing = $intakeSvc->ingestFile($orderId, $f, (int)$currentUser['id']);
            if ($ing['status'] === 'uploaded') {
                $uploaded++;
            } elseif ($ing['status'] === 'duplicate') {
                $skippedDup++;
            }
        } catch (Throwable $e) {
            // the other files go on; this one is named with its reason (flash below) and logged
            $failedFiles[] = ['name' => (string)$f['name'], 'reason' => $e->getMessage()];
            error_log('[MI PRO] /orders/' . $orderId . '/documents/upload-batch file «' . $f['name'] . '»: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
    }
    if ($failedFiles !== []) {
        Security::flash('error', IntakeService::failedFilesMessage($failedFiles));
    }
    $msg = "تم رفع {$uploaded} ملف.";
    if ($skippedDup > 0) {
        $msg .= " (تجاهل {$skippedDup} ملف مكرر).";
    }
    if ((string)$order['status'] !== 'approved') {
        // ق-1 (spec §3-6): the files are read now; the BOQ is no longer rebuilt from an upload — the auto-prepare
        // preview is shown and the build waits for the confirmation
        $prepService->parsePendingDocuments($orderId);
        Security::flash('success', $msg . ' اتقرت الملفات. راجع معاينة تجهيز المقايسة وأكّدها.');
        try {
            $guardedBoqAction('auto-prepare', $orderId, '/orders/' . $orderId . '?tab=review', $autoPrepareRun($orderId),
                ['route' => '/orders/' . $orderId . '/auto-prepare', 'preview_only' => true,
                    'on_noop' => static fn() => Helpers::redirect('/orders/' . $orderId . '?tab=review')]);
        } catch (\InvalidArgumentException $e) { // batch 25 review M-1: a refused line is a message, never a 500 (nothing written)
            Security::flash('error', $e->getMessage() . ' — ما اتجهزتش المقايسة (ما اتغيرش أي بند).');
        }
    }
    Security::flash('success', $msg);
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Discrepancy Resolution (POST /orders/{id}/discrepancies/apply-calc)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/discrepancies/apply-calc$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $code = trim((string)($_POST['item_code'] ?? ''));
    $qty  = $postNumber('target_qty', 'كمية الحصر', '/orders/' . $orderId . '?tab=review');
    $rowId = (int)($_POST['boq_item_id'] ?? 0);
    if ($code !== '' && $qty !== null && $qty > 0) {
        try {
            $guardedBoqAction('discrepancies.apply-calc', $orderId, '/orders/' . $orderId . '?tab=review',
                static fn() => $prepService->applyCalcQtyToBoq($orderId, $code, $qty, $currentUser['id'], Auth::role(), $rowId > 0 ? $rowId : null),
                ['lock_message' => 'النسخة معتمدة ومقفلة.']);
            Security::flash('success', "تم حسم الفارق واعتماد كمية الحصر ({$qty}) للبند {$code}.");
        } catch (\InvalidArgumentException $e) {
            Security::flash('error', $e->getMessage());
        }
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Financial Lifecycle Save (Certificate -> Extract -> Collection with SEC payment-evidence gate)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/lifecycle/save$#', $routePath, $m)) {
    Auth::requirePermission('lifecycle.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=log');
    $before = $lifecycleRp->findByOrder($orderId);
    $lcOrder = $woRepo->findById($orderId);
    try {
        // 1.11: certificate / extract values that أولاب (OLAP) has are taken from it (shown read-only, not posted); VAT typed (optional: empty = rule, 0 kept)
        $after = $lifecycleRp->save($orderId, LifecycleRepository::withSources($_POST, $lcOrder !== null ? $woRepo->findOlapJob($lcOrder) : null), $currentUser['id'], true, $auditLogger, Auth::role());
        $auditLogger->log($orderId, 'lifecycle.updated', $currentUser['id'], Auth::role(), $before, $after, 'تحديث بيانات الشهادة / المستخلص / التحصيل');
        Security::flash('success', 'تم حفظ بيانات الشهادة والمستخلص والتحصيل وحساب الصافي والضريبة.');
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage()); // bad number / date (Helpers::parseUserNumber / parseUserDate): nothing saved
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/lifecycle/save', 'ما اتحفظتش بيانات الشهادة: ');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=log');
}

// 12-Stage Post-Approval Operational Tracker Update (POST /orders/{id}/stage/update)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/stage/update$#', $routePath, $m)) {
    Auth::requirePermission('lifecycle.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=log');
    $stage = trim((string)($_POST['operational_stage'] ?? ''));
    $owner = trim((string)($_POST['stage_owner'] ?? ''));
    // 1.11: the current party (الجهة الحالية) comes from أولاب when OLAP has it — shown read-only, not typed
    $stOrder = $woRepo->findById($orderId);
    $stJob = $stOrder !== null ? $woRepo->findOlapJob($stOrder) : null;
    if (trim((string)($stJob['current_party'] ?? '')) !== '') {
        $owner = trim((string)$stJob['current_party']);
    }
    $payRef = trim((string)($_POST['payment_evidence_ref'] ?? ''));
    try {
        $lifecycleRp->updateOperationalStage($orderId, $stage, $owner, $payRef !== '' ? $payRef : null, $currentUser['id'], $auditLogger, Auth::role());
        Security::flash('success', 'تم تحديث مرحلة متابعة الأمر إلى: ' . LifecycleRepository::operationalStageLabel($stage));
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage());
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/stage/update', 'ما اتحدثتش مرحلة الأمر: ');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=log');
}

// SEC Collections Excel/CSV Importer (POST /collections/import)
if ($method === 'POST' && $routePath === '/collections/import') {
    Auth::requirePermission('lifecycle.edit');
    $requirePostCsrf('/dashboard');
    $file = $_FILES['collections_file'] ?? null;
    if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        Security::flash('error', 'يرجى اختيار ملف Excel أو CSV صالح للتحصيل.');
        Helpers::redirect('/dashboard');
    }
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true)) {
        Security::flash('error', 'الصيغ المدعومة لاستيراد التحصيل هي .xlsx و .csv فقط.');
        Helpers::redirect('/dashboard');
    }
    $res = $lifecycleRp->importCollectionsFile((string)$file['tmp_name'], $ext, $currentUser['id'], $auditLogger, Auth::role());
    $msg = "تم استيراد ملف التحصيل: تحديث {$res['updated']} أمر، تخطي {$res['skipped']} صف غير مطابق.";
    if ($res['conflicts'] !== []) {
        $msg .= ' تنبيه تعارضات/نقص سند SEC (' . count($res['conflicts']) . '): ' . implode(' · ', array_slice($res['conflicts'], 0, 3));
        Security::flash('error', $msg);
    } else {
        Security::flash('success', $msg);
    }
    Helpers::redirect('/dashboard');
}

// Drawing compare mode — run the reader on the order's uploaded drawing (POST /orders/{id}/drawing/read). Reads only:
// no BOQ line, drawing count or order field changes, so it is allowed on an approved order too.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/drawing/read$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    set_time_limit(180);
    $readResult = (new DrawingReader($docRepo, $rootDir))->read($order);
    $auditLogger->log($orderId, 'drawing.read', $currentUser['id'], Auth::role(), null, ['ok' => $readResult['ok']], $readResult['message']);
    Security::flash($readResult['ok'] ? 'success' : 'error', $readResult['message']);
    Helpers::redirect('/orders/' . $orderId . '?tab=compare#drawing-compare');
}

// HORUS port P6a (docs/horus_asbuilt_port_spec_2026-12-09.md §2.4): a person's feeder routes and the segments they pass
// through (migration 040, NetworkRepository). Proposals only: nothing reaches the BOQ, so an approved order allows it too.
//   POST /orders/{id}/network/routes                 save one of the reader's proposed runs as a route (form, redirect)
//   POST /orders/{id}/network/routes/{r}/archive     withdraw a route and its links (archived, never deleted)
//   POST /orders/{id}/network/routes/{r}/links       replace the route's links (the viewer's «ربط مقاطع», JSON answer)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/network/routes(?:/([0-9]+)/(archive|links))?$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $netBack = '/orders/' . $orderId . '?tab=compare#network-feeders';
    $netJson = ($m[3] ?? '') === 'links';
    $netFail = static function (string $msg, int $code = 422) use ($netJson, $netBack): never {
        if ($netJson) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'message' => Helpers::userText($msg, 'المسار ما اتحفظش — راجع تبويب المقارنة')], JSON_UNESCAPED_UNICODE); // batch 28b
            exit;
        }
        Security::flash('error', $msg);
        Helpers::redirect($netBack);
    };
    $netPost = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';   // review L2: an array is no value
    if (!Security::verifyCsrf($netPost('_csrf_token') === '' ? null : $netPost('_csrf_token'))) {
        $netFail('انتهت صلاحية رمز الحماية (CSRF). حدّث الصفحة وجرّب تاني.', 403);
    }
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        $netFail('الأمر مش موجود', 404);
    }
    if (!(new \MiPro\NetworkRepository($pdo))->tableExists()) {
        $netFail('جداول المسارات لسه مش موجودة على القاعدة دي', 503);
    }
    $netReader = new DrawingReader($docRepo, $rootDir);
    $netHorus = $netReader->latestHorus($order);
    $netData = $netReader->latest($order);
    if (($netHorus['status'] ?? '') !== 'done' || !is_array($netData['network_summary'] ?? null)) {
        $netFail('اقرا المخطط الأول (قارئ المخطط)، وبعدين احفظ أو اربط المسارات');
    }
    $netSha = (string)($netHorus['data']['source_sha'] ?? '');
    $netRepo = new \MiPro\NetworkRepository($pdo);
    try {
        if (($m[3] ?? '') === '') {
            $netRun = null;
            foreach ((array)$netData['network_summary']['runs'] as $run) {
                // the page + run id + ends signature the form sent (review H1: the run id restarts on every page)
                if (is_array($run) && trim((string)($run['id'] ?? '')) !== '' && \MiPro\FeederLinks::routeKey($run) === $netPost('route_key')) {
                    $netRun = $run;
                }
            }
            if ($netRun === null) {
                $netFail('المسار المقترح مش في قراءة المخطط الحالية');
            }
            $netCount = trim($netPost('cable_count'));
            if (!ctype_digit($netCount)) {
                $netFail('اكتب عدد كابلات المسار (رقم صحيح من 1 لـ 100)');
            }
            $saved = $netRepo->saveRoute($orderId, $netSha, $netRun, (int)$netCount, $currentUser['id']);
            Security::flash('success', 'المسار ' . \MiPro\FeederLinks::name($saved) . ' اتحفظ. اربط مقاطعه من عارض المخطط.');
            Helpers::redirect($netBack);
        }
        $netRoute = (int)$m[2];
        $netVersion = (int)$netPost('version');
        if ($m[3] === 'archive') {
            $netRepo->archiveRoute($orderId, $netRoute, $netVersion, $currentUser['id'], $netPost('reason'));
            Security::flash('success', 'المسار اتشال (اتأرشف، ومش اتمسح).');
            Helpers::redirect($netBack);
        }
        $netWanted = json_decode($netPost('links'), true);
        if (!is_array($netWanted) || count($netWanted) > 500) {
            $netFail('الربط المبعوت مش مفهوم');
        }
        $netClean = [];
        foreach ($netWanted as $oid => $count) {
            if (!is_string($oid) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $oid) || !is_int($count)) {
                $netFail('الربط المبعوت مش مفهوم');
            }
            $netClean[$oid] = $count;
        }
        $netSegments = [];
        foreach ((array)$netHorus['data']['extraction']['observations'] as $o) {
            if (is_array($o) && isset($o['source_id'])) {
                $netSegments[(string)$o['source_id']] = $o;
            }
        }
        $netNew = $netRepo->setLinks($orderId, $netRoute, $netVersion, $netClean, $netSegments, $netSha, $currentUser['id']);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'version' => $netNew, 'linked' => count($netClean), 'message' => 'الربط اتحفظ (' . count($netClean) . ' مقطع)'], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (\MiPro\NetworkConflict $e) {
        $netFail($e->getMessage(), 409);
    } catch (\PDOException $e) {
        // review M5: two people on the same route / segment at once (deadlock, lock wait, duplicate key) -> 409; never raw SQL
        error_log('network routes: ' . $e->getMessage());
        $netLock = in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205, 1062], true);   // deadlock, lock wait, duplicate key
        $netFail($netLock ? 'حد تاني بيعدّل نفس المسار دلوقتي؛ حدّث الصفحة وجرّب تاني' : 'حصل خطأ في الحفظ، ومفيش حاجة اتغيرت', $netLock ? 409 : 500);
    } catch (\RuntimeException $e) {
        $netFail($e->getMessage(), 422);
    }
}

// HORUS port P8 carry-over: carry the routes saved on the previous version of the drawing onto the current one, only on the
// segments the two versions share in the same spot (FeederCarryOver). The plan shown is the plan written (fingerprint).
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/network/carry-over$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $coBack = '/orders/' . $orderId . '?tab=compare#network-carry';
    $coToken = is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null;
    if (!Security::verifyCsrf($coToken)) {
        Security::flash('error', 'انتهت صلاحية رمز الحماية (CSRF). حدّث الصفحة وجرّب تاني.');
        Helpers::redirect($coBack);
    }
    $order = $woRepo->findById($orderId);
    $coReader = new DrawingReader($docRepo, $rootDir);
    $coNow = $order === null ? null : $coReader->latestHorus($order);
    $coPrev = ($coNow['status'] ?? '') === 'done' && is_array($coNow['data'] ?? null) ? $coReader->previousHorus($order) : null;
    $coRepo = new \MiPro\NetworkRepository($pdo);
    if ($coPrev === null || !$coRepo->tableExists()) {
        Security::flash('error', 'مفيش نسخة سابقة للمخطط عليها مسارات تتنقل');
        Helpers::redirect($coBack);
    }
    try {
        $coOut = (new \MiPro\FeederCarryOver($pdo, $coRepo))->apply($orderId, $coPrev['data'], $coNow['data'],
            is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '', $currentUser['id']);
        Security::flash('success', 'اتنقل ' . (int)$coOut['written'] . ' مسار من النسخة السابقة على المقاطع المطابقة، و' . count($coOut['questions']) . ' مقطع فضل سؤال للمراجع.');
    } catch (\PDOException $e) {
        error_log('network carry-over: ' . $e->getMessage());
        Security::flash('error', in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205, 1062], true) ? 'حد تاني بيعدّل نفس المسارات دلوقتي؛ حدّث الصفحة وجرّب تاني' : 'حصل خطأ في النقل، ومفيش حاجة اتغيرت');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect($coBack);
}

// HORUS port P6b (docs/horus_asbuilt_port_spec_2026-12-09.md §2.4, §4 P6): the drawing's devices, their ports and which port
// each saved feeder route connects (EquipmentTopology on migration 040). Display / review only: nothing reaches the BOQ, so
// an approved order allows it too. Every removal is an archive. Forms answer with a redirect to the block.
//   POST /orders/{id}/network/devices                     save (confirm) a device and its ports (id + version = edit)
//   POST /orders/{id}/network/devices/{d}/archive         withdraw a device (refused while a port carries a cable)
//   POST /orders/{id}/network/connections                 connect a saved route: route_id, from_port, to_port
//   POST /orders/{id}/network/connections/{c}/archive     disconnect it
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/network/(devices|connections)(?:/([0-9]+)/archive)?$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $eqBack = '/orders/' . $orderId . '?tab=compare#network-devices';
    $eqPost = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $eqFail = static function (string $msg) use ($eqBack): never {
        Security::flash('error', $msg);
        Helpers::redirect($eqBack);
    };
    if (!Security::verifyCsrf($eqPost('_csrf_token') === '' ? null : $eqPost('_csrf_token'))) {
        $eqFail('انتهت صلاحية رمز الحماية (CSRF). حدّث الصفحة وجرّب تاني.');
    }
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        $eqFail('الأمر مش موجود');
    }
    $eqTopo = new \MiPro\EquipmentTopology($pdo);
    if (!$eqTopo->tableExists()) {
        $eqFail('جداول المعدات لسه مش موجودة على القاعدة دي');
    }
    $eqHorus = (new DrawingReader($docRepo, $rootDir))->latestHorus($order);
    if (($eqHorus['status'] ?? '') !== 'done' || !is_array($eqHorus['data'] ?? null)) {
        $eqFail('اقرا المخطط الأول (قارئ المخطط)، وبعدين سجّل المعدات');
    }
    $eqSha = (string)($eqHorus['data']['source_sha'] ?? '');
    try {
        if ($m[2] === 'devices' && ($m[3] ?? '') === '') {
            $eqPorts = [];
            $eqCodes = is_array($_POST['port_code'] ?? null) ? array_values($_POST['port_code']) : [];
            $eqTypes = is_array($_POST['port_type'] ?? null) ? array_values($_POST['port_type']) : [];
            foreach ($eqCodes as $i => $code) {
                if (count($eqPorts) >= 24) {
                    break;
                }
                $eqPorts[] = ['code' => is_string($code) ? $code : '', 'type' => is_string($eqTypes[$i] ?? null) ? $eqTypes[$i] : ''];
            }
            $eqReadings = \MiPro\EquipmentTopology::readings((array)($eqHorus['data']['extraction']['observations'] ?? []));
            $eqTopo->saveDevice($orderId, $eqSha, ['id' => (int)$eqPost('id'), 'version' => (int)$eqPost('version'), 'name' => $eqPost('name'),
                'kind' => $eqPost('kind'), 'ports' => $eqPorts], $eqReadings, $currentUser['id']);
            Security::flash('success', 'المعدة «' . trim($eqPost('name')) . '» اتسجلت بمنافذها.');
        } elseif ($m[2] === 'devices') {
            $eqTopo->archiveDevice($orderId, $eqSha, (int)$m[3], (int)$eqPost('version'), $currentUser['id'], $eqPost('reason'));
            Security::flash('success', 'المعدة اتشالت (اتأرشفت، ومش اتمسحت).');
        } elseif (($m[3] ?? '') === '') {
            $eqTopo->connect($orderId, $eqSha, (int)$eqPost('route_id'), (int)$eqPost('from_port'), (int)$eqPost('to_port'), $currentUser['id']);
            Security::flash('success', 'المسار اتوصّل بالمنفذين.');
        } else {
            $eqTopo->disconnect($orderId, $eqSha, (int)$m[3], $currentUser['id']);
            Security::flash('success', 'التوصيل اتفصل (اتأرشف، ومش اتمسح).');
        }
    } catch (\PDOException $e) {
        error_log('network devices: ' . $e->getMessage());
        $eqFail(in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205, 1062], true) ? 'حد تاني بيعدّل نفس المعدات دلوقتي؛ حدّث الصفحة وجرّب تاني' : 'حصل خطأ في الحفظ، ومفيش حاجة اتغيرت');
    } catch (\RuntimeException $e) {
        $eqFail($e->getMessage());
    }
    Helpers::redirect($eqBack);
}

// HORUS port P4 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.9): the viewer's page — GET /orders/{id}/drawing/page/{n}.png
// (the page rendered) and .json (its cable paths + the new reader's readings on that page, display coordinates). Show only:
// rendered once beside the latest result (DrawingReader::pageView), no BOQ line, order or table changes.
if ($method === 'GET' && preg_match('#^/orders/([0-9]+)/drawing/page/([0-9]{1,2})\.(png|json)$#', $routePath, $m)) {
    $orderId = (int)$m[1];
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        http_response_code(404);
        exit;
    }
    set_time_limit(60);
    $viewReader = new DrawingReader($docRepo, $rootDir);
    $view = $viewReader->pageView($order, (int)$m[2]);
    if ($m[3] === 'png') {
        if (!$view['ok']) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo $view['message'];
            exit;
        }
        header('Content-Type: image/png');
        // the address carries ?v=<result> (the JSON's 'v'): a re-read is a new address, never an old cached image
        header('Cache-Control: private, max-age=3600');
        header('Content-Length: ' . (string)filesize($view['png']));
        readfile($view['png']);
        exit;
    }
    $viewHorus = $viewReader->latestHorus($order);
    $viewObs = [];
    if ($view['ok'] && ($viewHorus['status'] ?? '') === 'done') {
        foreach ((array)($viewHorus['data']['extraction']['observations'] ?? []) as $o) {
            if (is_array($o) && (int)($o['page'] ?? 0) === (int)$m[2] && is_array($o['bbox'] ?? null)
                && in_array((string)($o['kind'] ?? ''), ['segment', 'pipe', 'joint', 'termination', 'hdd_mark'], true)) {
                $viewObs[] = ['id' => (string)($o['source_id'] ?? ''), 'kind' => (string)$o['kind'], 'bbox' => array_map('floatval', array_slice($o['bbox'], 0, 4)),
                    'text' => (string)($o['raw_text'] ?? ''), 'length' => $o['length'] ?? null, 'surface' => $o['surface'] ?? null,
                    'boring' => ($o['proposal']['construction'] ?? null) === 'boring',
                    'warnings' => array_values(array_map('strval', (array)($o['proposal']['warnings'] ?? [])))];
            }
        }
        foreach ((array)($viewHorus['data']['equipment_inventory'] ?? []) as $e) {
            if (is_array($e) && (int)($e['page'] ?? 0) === (int)$m[2] && is_array($e['bbox'] ?? null)) {
                $viewObs[] = ['id' => '', 'kind' => 'equipment', 'bbox' => array_map('floatval', array_slice($e['bbox'], 0, 4)),
                    'text' => (string)($e['name'] ?? $e['type'] ?? ''), 'length' => null, 'surface' => null, 'boring' => false, 'warnings' => []];
            }
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($view['ok']
        ? ['ok' => true, 'page' => (int)$m[2], 'v' => substr((string)($view['meta']['source_sha'] ?? ''), 0, 12) . '-' . basename($view['png'], '.png'), 'width' => $view['meta']['width'], 'height' => $view['meta']['height'],
            'paths' => $view['meta']['paths'], 'readings' => $viewObs,
            'pages' => range(1, max(1, min(40, (int)($view['meta']['page_count'] ?? 1))))]
        : ['ok' => false, 'message' => $view['message']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Interactive As-Built Drawing Viewer — Proposal-Only Item Insertion (POST /orders/{id}/drawing/propose)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/drawing/propose$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً لإضافة مقترحات.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $itemCode = strtoupper(trim((string)($_POST['item_code'] ?? '')));
    $qty = (float)($_POST['quantity'] ?? 0);
    $entityTag = Helpers::strSub(trim((string)($_POST['entity_tag'] ?? 'رسم أزبلت')), 0, 120);
    if ($itemCode === '' || $qty <= 0) {
        Security::flash('error', 'كود البند أو الكمية غير صالحة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $pricingSvc = new PricingService($catalogRepo);
    $resolved = $pricingSvc->resolveItemForOrder($itemCode, $order, "مقترح من قارئ الرسم ({$entityTag})", 'EA');
    // ق-ط (2): a drawing proposal whose item is already on the order is never a second line nor summed onto it (the
    // existing line keeps its stronger source; the person changes it from the BOQ) — skipped and reported
    $drawExisting = $trenchCalc->existingLineFor($orderId, $resolved);
    if ($drawExisting !== null) {
        Security::flash('error', 'المقترح ما اتضافش: ' . $drawExisting['message'] . '.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    try {
        // codex review §1: this route adds a BOQ line too — previewed like the other single-line changes (B6)
        $guardedBoqAction('drawing.propose', $orderId, '/orders/' . $orderId . '?tab=quantities', static function () use ($boqRepo, $auditLogger, $orderId, $resolved, $itemCode, $qty, $entityTag, $currentUser): void {
            $boqRepo->addItem($orderId, [
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'] !== '' ? $resolved['target_code'] : $itemCode,
                'description'           => $resolved['description'] ?? "بند مقترح {$itemCode}",
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $resolved['contractor_price'],
                'consultant_unit_price' => $resolved['consultant_price'],
                'source'                => 'ocr',
                'confidence_tier'       => 'B',
                'verification_state'    => 'auto_extracted',
                'source_ref'            => 'قارئ الرسم التفاعلي (proposal_only) — ' . $entityTag,
                'notes'                 => "مقترح من رمز الكروكي [{$entityTag}] بانتظار تأكيدك البشري (D-09)",
            ], $currentUser['id']);
            $auditLogger->log($orderId, 'drawing.proposal_added', $currentUser['id'], Auth::role(), null, ['item_code' => $itemCode, 'qty' => $qty, 'entity' => $entityTag], "إضافة مقترح من قارئ الرسم ({$entityTag}) تحت بوابة D-09");
        });
        $rulesEngine->evaluate($orderId);
        Security::flash('success', "تمت إضافة المقترح {$itemCode} (كمية {$qty}) من رمز الكروكي [{$entityTag}] بحالة «مستخرج آلياً» بانتظار تأكيدك البشري (D-09).");
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
}

// Human Verification of Auto-Extracted BOQ Items (Principle 5 & Rule D-09)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/verify$#', $routePath, $m)) {
    Auth::requirePermission('orders.verify');
    $orderId = (int)$m[1];
    $itemId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');
    $boqRepo->verifyItem($orderId, $itemId, $currentUser['id']);
    $rulesEngine->evaluate($orderId);
    $auditLogger->log($orderId, 'boq.item_verified', $currentUser['id'], Auth::role(), ['item_id' => $itemId, 'state' => 'auto_extracted'], ['item_id' => $itemId, 'state' => 'user_reviewed'], 'تأكيد بشري لبند مستخرج آلياً');
    Security::flash('success', 'تم تأكيد البند البشري بنجاح وتحديث تقييم القواعد.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// decision D4 (panel 13a): «+» counts a line taken out of the totals (e.g. «مضافة سابقاً بدون شهادة») in them again
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/count-again$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $itemId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');
    // review M9: a money button — previewed and confirmed like the others (BoqChangeGuard: the order row is locked and
    // an approved order refused inside the transaction, on the preview and on the confirmation)
    try {
        $done = (bool)$guardedBoqAction('boq.count-again', $orderId, '/orders/' . $orderId . '?tab=boq',
            static fn(): bool => $boqRepo->setExcludedFromTotal($orderId, $itemId, null, (int)$currentUser['id']),
            ['on_noop' => static function () use ($orderId): void {
                Security::flash('info', 'السطر محسوب في الإجمالي أصلاً.');
                Helpers::redirect('/orders/' . $orderId . '?tab=boq');
            }]);
    } catch (\InvalidArgumentException $e) { // batch 25 review M-1: an imported 306010006 never counts by «+» (no evidence document)
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    if ($done) {
        $rulesEngine->evaluate($orderId);
    }
    Security::flash($done ? 'success' : 'info', $done ? 'السطر رجع للإجمالي.' : 'السطر محسوب في الإجمالي أصلاً.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/verify-all$#', $routePath, $m)) {
    Auth::requirePermission('orders.verify');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');
    // batch 29 (+ review M5): only the lines with a REAL source are confirmed; engine-derived lines («محسوبة من القواعد،
    // راجعها» — confirmed one by one) and lines with no source stay pending and are named in the message (no row ids)
    $cnt = $boqRepo->verifyAllAutoItems($orderId, $currentUser['id'], true);
    $left = BoqRepository::unverifiedBySource($boqRepo->listByOrder($orderId));
    $rulesEngine->evaluate($orderId);
    $auditLogger->log($orderId, 'boq.verify_all', $currentUser['id'], Auth::role(), null,
        ['verified_count' => $cnt, 'left_rules' => array_map(static fn(array $b): int => (int)$b['id'], $left['rules']),
            'left_auto_inferred' => array_map(static fn(array $b): int => (int)$b['id'], $left['infer']),
            'left_without_source' => array_map(static fn(array $b): int => (int)$b['id'], $left['without'])], 'تأكيد جماعي للبنود المستخرجة آلياً اللي ليها مصدر حقيقي بعد المراجعة');
    $leftMsg = '';
    foreach (['rules' => BoqRepository::RULES_REVIEW_NOTE, 'infer' => BoqRepository::AUTO_INFER_NOTE, 'without' => BoqRepository::NEEDS_SOURCE_NOTE] as $lk => $lNote) {
        if ($left[$lk] !== []) {
            $leftMsg .= ' — ' . count($left[$lk]) . ' سطر ' . $lNote . ': '
                . implode('، ', array_map(static fn(array $b): string => (string)$b['item_code'], array_slice($left[$lk], 0, 8))) . (count($left[$lk]) > 8 ? '…' : '');
        }
    }
    Security::flash($cnt > 0 ? 'success' : 'info', "تم تأكيد {$cnt} سطر بمصدر." . $leftMsg);
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Batch 29 review M3 «رجّع غير مؤكد» (POST /orders/{id}/boq/auto-source-revert): the lines the engine confirmed from their
// source (b-4) go back to «auto_extracted», audited (BoqRepository::revertAutoSource) — and stay there: the engine never
// confirms a reverted line again (BoqRepository::autoSourceRevertedIds), a person does. orders.verify + CSRF; refused on
// an approved order.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/auto-source-revert$#', $routePath, $m)) {
    Auth::requirePermission('orders.verify');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');
    try {
        $reverted = $boqRepo->revertAutoSource($orderId, (int)$currentUser['id'], Auth::role());
    } catch (\DomainException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    } catch (\PDOException $e) {
        error_log('auto-source-revert #' . $orderId . ': ' . $e->getMessage());
        Security::flash('error', 'ما قدرناش نرجّع السطور دلوقتي — ما اتغيرش حاجة، جرّب تاني.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    $rulesEngine->evaluate($orderId);
    Security::flash($reverted !== [] ? 'success' : 'info', $reverted !== [] ? 'رجعت ' . count($reverted) . ' سطر غير مؤكدة — مستنية مراجعتك.' : 'مفيش سطور النظام أكّدها لوحده على الأمر ده.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Trench Excavation Rows & Rules Calculation (R-04 .. R-11)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/add$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    try {
        // batch 35 (migration 090): a paver the employee marks on the add line is his choice (paver_source = 'user')
        $trenchCalc->addTrenchRow($orderId, $_POST, [], !empty($_POST['use_paver'])
            ? ['source' => 'user', 'by' => (int)$currentUser['id'], 'at' => date('Y-m-d H:i:s')] : []);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتضافش صف الحفرية.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/trench/add', 'ما اتضافش صف الحفرية: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    Security::flash('success', 'تمت إضافة صف الحفرية. اضغط «احسب المقايسة بقواعد العقد» لتحديث بيان الأعمال.');
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
}

// RN-043 §3 (row 237 on live was removed with no archive and no audit): removing a trench / BOQ row from the UI is an
// ARCHIVE — RowArchive copy (archived_by = the user, the reason typed in «سبب الحذف», else «حذف من الواجهة») + audit
// data.row_archived, one transaction. The approved-order lock is checked INSIDE that transaction (order row FOR UPDATE),
// so a concurrent approval cannot slip in between. There is no raw-delete path. Returns the archived row (null = the
// order or the row is not there); an approved order → RuntimeException($lockMessage), nothing archived.
// Review of track-ui M12 (batch 2, migration 017): the materials and quantity-calc rows go the same way
// (ExcelParserService::archiveMaterial / archiveQtyRow → wo_materials_archive / wo_qty_calc_rows_archive).
$uiDeleteReason = static function (): string {
    $reason = Helpers::strSub(trim((string)($_POST['reason'] ?? '')), 0, 500);
    return $reason !== '' ? $reason : 'حذف من الواجهة';
};
$archiveRowFromUi = static function (string $table, int $orderId, int $rowId, string $reason, string $lockMessage) use ($pdo, $auditLogger, $currentUser, $trenchCalc, $boqRepo, $excelParser): ?array {
    $userId = (int)$currentUser['id'];
    $snapKeys = match ($table) {
        'wo_trench_rows'   => ['id', 'street_layer', 'soil_type', 'lv_cables', 'mv_cables', 'length_m', 'notes', 'source_ref', 'confidence_tier', 'calc_excluded'],
        'wo_boq_items'     => ['id', 'item_code', 'description', 'unit', 'quantity', 'contractor_unit_price', 'consultant_unit_price', 'source', 'source_ref', 'verification_state'],
        'wo_materials'     => ['id', 'document_id', 'material_code', 'description', 'unit', 'disbursed_qty', 'returned_qty', 'net_qty', 'planned_qty', 'unit_cost', 'notes'],
        'wo_qty_calc_rows' => ['id', 'document_id', 'item_code', 'description', 'unit', 'sketch_qty', 'calc_qty', 'notes'],
    };
    // nested in the caller's transaction when there is one (the BOQ line removal runs inside the preview guard)
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $orderId]);
        $status = $st->fetchColumn();
        if ($status === false) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return null;
        }
        if ((string)$status === 'approved') {
            throw new \RuntimeException($lockMessage);
        }
        $row = match ($table) {
            'wo_trench_rows'   => $trenchCalc->archiveTrenchRow($orderId, $rowId, $reason, $userId),
            'wo_boq_items'     => $boqRepo->archiveItem($orderId, $rowId, $reason, $userId),
            'wo_materials'     => $excelParser->archiveMaterial($orderId, $rowId, $reason, $userId),
            'wo_qty_calc_rows' => $excelParser->archiveQtyRow($orderId, $rowId, $reason, $userId),
        };
        if ($row !== null) {
            $auditLogger->log($orderId, 'data.row_archived', $userId, Auth::role(), array_intersect_key($row, array_flip($snapKeys)),
                ['table' => $table, 'archived_to' => RowArchive::archiveTableOf($table), 'original_id' => $rowId], $reason);
        }
        if ($ownTx) {
            $pdo->commit();
        }
        return $row;
    } catch (\Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
};

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $rowId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Security::flash('error', 'أمر العمل مش موجود.');
        Helpers::redirect('/orders');
    }
    try {
        $archived = $archiveRowFromUi('wo_trench_rows', $orderId, $rowId, $uiDeleteReason(), TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/trench/delete', 'ما اتأرشفش صف الحفرية: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    if ($archived === null) {
        Security::flash('error', 'صف الحفرية مش موجود على الأمر ده (ممكن يكون اتأرشف قبل كده).');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    Security::flash('success', 'اتأرشف الصف (مش اتمسح نهائياً). اضغط «احسب المقايسة بقواعد العقد» لتحديث بيان الأعمال.');
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
}

// RN-031 (migration 015): an imported segment of tier B «بضغطة» (a duplicate group) counts only after the user includes
// it — one click includes / excludes it, the BOQ is recalculated (archive-first, review inheritance) and audited.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/([0-9]+)/include$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $rowId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Security::flash('error', 'أمر العمل مش موجود.');
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    $tRow = null;
    foreach ($trenchCalc->listTrenchRows($orderId) as $r) {
        if ((int)$r['id'] === $rowId) {
            $tRow = $r;
        }
    }
    if ($tRow === null || (string)($tRow['confidence_tier'] ?? '') !== 'B') {
        Security::flash('error', 'الصف ده مش مقطع مستورد من الفئة B «بضغطة» — ما اتغيرش حاجة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
    }
    $include = (string)($_POST['include'] ?? '') === '1';
    try {
        // one transaction = the preview guard's (spec A3: previewed, then confirmed)
        [$changed, $generated] = $guardedBoqAction('trench.include', $orderId, '/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table',
            static function () use ($trenchCalc, $rulesEngine, $auditLogger, $orderId, $rowId, $include, $tRow, $currentUser): array {
                $changed = $trenchCalc->setCalcExcluded($orderId, $rowId, !$include);
                $generated = 0;
                if ($changed) {
                    $generated = (int)$trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id'])['generated'];
                    $rulesEngine->evaluate($orderId);
                    $auditLogger->log($orderId, $include ? 'data.trench_row_included' : 'data.trench_row_excluded', $currentUser['id'], Auth::role(),
                        ['row_id' => $rowId, 'calc_excluded' => $include ? 1 : 0],
                        ['row_id' => $rowId, 'calc_excluded' => $include ? 0 : 1, 'length_m' => (float)$tRow['length_m'], 'source_ref' => $tRow['source_ref'] ?? null],
                        ($include ? 'RN-031: مقطع B اتضاف للحساب' : 'RN-031: مقطع B اتشال من الحساب') . ' — ' . Helpers::strSub((string)($tRow['notes'] ?? ''), 0, 200));
                }
                return [$changed, $generated];
            },
            ['on_noop' => static function () use ($orderId, $include): void {
                Security::flash('success', 'الصف كان بالفعل ' . ($include ? 'داخل في الحساب.' : 'برّه الحساب.'));
                Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
            }]);
        Security::flash('success', !$changed ? 'الصف كان بالفعل ' . ($include ? 'داخل في الحساب.' : 'برّه الحساب.')
            : ($include ? 'المقطع دخل في الحساب' : 'المقطع اتشال من الحساب') . " واتعاد حساب المقايسة ({$generated} بند من صفوف الحفر).");
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashDbError($e, 'orders/trench/include', 'ما اتغيرش الصف (ولا حاجة اتغيرت): ');
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Security::flash('error', 'ما اتغيرش الصف (ولا حاجة اتغيرت): ' . $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
}

// RN-061 §1/§4: the excavation frame is the place of editing. One save for every changed row: the changed cells only,
// the BOQ recalculated when its trench lines were already generated by the engine, old and new values in the audit trail.
// The approved lock is checked inside the transaction (order row FOR UPDATE), as for the archive.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/save$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $back = '/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table';
    $requirePostCsrf($back);
    $posted = is_array($_POST['rows'] ?? null) ? $_POST['rows'] : [];
    if ((string)($_POST['complete'] ?? '') !== '1') {
        Security::flash('error', 'التعديلات أكتر من المسموح في مرة واحدة — احفظ على دفعات. ما اتغيرش حاجة.');
        Helpers::redirect($back);
    }
    try {
        // one transaction = the preview guard's (spec A2: previewed, then confirmed); the lock check below stays
        [$after, $generated] = $guardedBoqAction('trench.save', $orderId, $back, static function () use ($pdo, $trenchCalc, $rulesEngine, $auditLogger, $orderId, $posted, $currentUser): array {
            $st = $pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $orderId]);
            $status = $st->fetchColumn();
            if ($status === false) {
                throw new RuntimeException('أمر العمل مش موجود.');
            }
            if ((string)$status === 'approved') {
                throw new RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
            }
            $before = [];
            $after = [];
            foreach ($posted as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $changes = [];
                foreach (array_keys(TrenchCalcEngine::EDITABLE_FIELDS) as $f) {
                    if (isset($line[$f]) && is_string($line[$f]) && $line[$f] !== (string)($line['was_' . $f] ?? '')) {
                        $changes[$f] = $line[$f];
                    }
                }
                if ($changes === []) {
                    continue;
                }
                $res = $trenchCalc->editTrenchRows($orderId, array_filter(explode(',', (string)($line['ids'] ?? ''))), $changes, (int)$currentUser['id']);
                foreach ($res['after'] as $id => $cells) {
                    $before[$id] = ($before[$id] ?? []) + $res['before'][$id];
                    $after[$id] = array_merge($after[$id] ?? [], $cells);
                }
            }
            $generated = null;
            if ($after !== []) {
                $counted = array_filter($trenchCalc->listTrenchRows($orderId),
                    static fn(array $r): bool => isset($after[(int)$r['id']]) && !TrenchCalcEngine::isCalcExcluded($r));
                $has = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :id AND source_ref LIKE :ref');
                $has->execute([':id' => $orderId, ':ref' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
                if ($counted !== [] && (int)$has->fetchColumn() > 0) {
                    $generated = (int)$trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id'])['generated'];
                    $rulesEngine->evaluate($orderId);
                }
                $auditLogger->log($orderId, TrenchCalcEngine::EDIT_AUDIT_EVENT, $currentUser['id'], Auth::role(),
                    ['rows' => $before], ['row_ids' => array_keys($after), 'rows' => $after], 'تعديل من فريم الحفريات');
            }
            return [$after, $generated];
        }, ['on_noop' => static function () use ($back): void {
            Security::flash('success', 'مفيش خانة اتغيرت.');
            Helpers::redirect($back);
        }]);
        Security::flash('success', $after === [] ? 'مفيش خانة اتغيرت.'
            : 'اتحفظ التعديل على ' . count($after) . ' مقطع' . ($generated === null
                ? '. اضغط «احسب المقايسة بقواعد العقد» لتحديث بيان الأعمال.'
                : " واتعاد حساب المقايسة ({$generated} بند من صفوف الحفر)."));
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashDbError($e, 'orders/trench/save', 'ما اتحفظش التعديل (ولا حاجة اتغيرت): ');
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Security::flash('error', $e->getMessage() . ' — ما اتحفظش حاجة.');
    }
    Helpers::redirect($back);
}

// Batch 36 (coordinator 2026-12-11, option b): the employee answers a «راجع» surface of a scanned sketch (V-62 — the marks
// and the table under the drawing differ above 2 %): «خد مجموع علامات الرسم (X)» (only when every segment of that surface
// has its written length) or «خد الجدول (Y)». Same checks as /trench/save: orders.edit, CSRF, the preview guard, the
// approved lock inside the transaction (order row FOR UPDATE); the choice = a wo_decisions row (who / when), the surface's
// auto rows of that drawing replaced by the drawing's segments (marks) or noted (table), the audit trail; the BOQ is
// recalculated the same way as after a frame edit (when the engine's trench lines were already generated).
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/surface-choice$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $back = '/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table';
    $requirePostCsrf($back);
    $scDoc = (int)($_POST['doc_id'] ?? 0);
    $scPage = (int)($_POST['page'] ?? 0);
    $scSurface = (string)($_POST['surface'] ?? '');
    $scChoice = (string)($_POST['choice'] ?? '');
    if ($scDoc <= 0 || $scPage <= 0 || !in_array($scSurface, OcrService::SURFACE_CHOICE_SURFACES, true)
        || !in_array($scChoice, [OcrService::SURFACE_CHOICE_MARKS, OcrService::SURFACE_CHOICE_TABLE], true)) {
        Security::flash('error', 'الاختيار مش واضح — ما اتغيرش حاجة.');
        Helpers::redirect($back);
    }
    $scOrder = $woRepo->findById($orderId);
    $scReader = $scOrder !== null ? (new DrawingReader($docRepo, $rootDir))->latest($scOrder) : null;
    try {
        $scRes = $guardedBoqAction('trench.surface-choice', $orderId, $back, static function () use ($pdo, $trenchCalc, $rulesEngine, $auditLogger, $scReader, $orderId, $scDoc, $scPage, $scSurface, $scChoice, $currentUser): array {
            $st = $pdo->prepare('SELECT status, wo_type FROM work_orders WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $orderId]);
            $wo = $st->fetch();
            if ($wo === false) {
                throw new RuntimeException('أمر العمل مش موجود.');
            }
            if ((string)$wo['status'] === 'approved') {
                throw new RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
            }
            $res = $trenchCalc->applySurfaceChoice($orderId, $scDoc, $scPage, $scSurface, $scChoice, (int)$currentUser['id'], (string)($wo['wo_type'] ?? ''), $scReader);
            $res['generated'] = null;
            $has = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :id AND source_ref LIKE :ref');
            $has->execute([':id' => $orderId, ':ref' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
            if ($res['added'] > 0 && (int)$has->fetchColumn() > 0) {
                $res['generated'] = (int)$trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id'])['generated'];
            }
            $rulesEngine->evaluate($orderId);
            $auditLogger->log($orderId, 'data.trench_surface_choice', $currentUser['id'], Auth::role(),
                ['rows' => array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'length_m' => (float)$r['length_m'], 'notes' => $r['notes']], $res['rows_before'])],
                ['doc_id' => $scDoc, 'page' => $scPage, 'surface' => $scSurface, 'choice' => $scChoice, 'decision_id' => $res['decision_id'],
                    'archived' => $res['archived'], 'added' => $res['added'], 'noted' => $res['noted']],
                $res['note']);
            unset($res['rows_before']);
            return $res;
        });
        Security::flash('success', 'اتسجل اختيارك: ' . $scRes['note'] . ($scRes['added'] > 0 ? ' — اتقسم لـ ' . $scRes['added'] . ' مقطع (اكتب عدد كابلات كل مقطع)' : '')
            . ($scRes['generated'] !== null ? " واتعاد حساب المقايسة ({$scRes['generated']} بند من صفوف الحفر)." : '.'));
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashDbError($e, 'orders/trench/surface-choice', 'ما اتسجلش الاختيار (ولا حاجة اتغيرت): ');
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect($back);
}

// b21: the joint boxes «مربع اللحام» (wo_trench_boxes, migration 074; the official 2021 model rows 33–37) are entered in
// the excavation frame: op = add / edit / archive (archive = RowArchive → wo_trench_boxes_archive, migration 076, never a
// delete). Same checks as /trench/save: orders.edit, CSRF, the preview guard, the approved lock inside the transaction
// (order row FOR UPDATE); a box needs its source (source_ref), no default box. The BOQ is recalculated the same way as
// after a trench-row edit: when the engine's trench lines were already generated (TrenchCalcEngine::accumulateBoxes).
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/box$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $back = '/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table';
    $requirePostCsrf($back);
    $op = (string)($_POST['op'] ?? '');
    $boxId = (int)($_POST['box_id'] ?? 0);
    if (!in_array($op, ['add', 'edit', 'archive'], true) || ($op !== 'add' && $boxId <= 0)) {
        Security::flash('error', 'طلب مربع اللحام مش مفهوم — ما اتغيرش حاجة.');
        Helpers::redirect($back);
    }
    $boxInput = array_intersect_key($_POST, TrenchCalcEngine::BOX_FIELDS);
    try {
        [$boxRes, $generated] = $guardedBoqAction('trench.box', $orderId, $back, static function () use ($pdo, $trenchCalc, $rulesEngine, $auditLogger, $orderId, $op, $boxId, $boxInput, $uiDeleteReason, $currentUser): array {
            $st = $pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $orderId]);
            $status = $st->fetchColumn();
            if ($status === false) {
                throw new RuntimeException('أمر العمل مش موجود.');
            }
            if ((string)$status === 'approved') {
                throw new RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
            }
            $before = null;
            $after = null;
            $reason = 'فريم الحفريات: مربع اللحام';
            if ($op === 'add') {
                $newId = $trenchCalc->addTrenchBox($orderId, $boxInput);
                $after = ['id' => $newId] + TrenchCalcEngine::normalizeBox($boxInput);
                $reason .= ' اتضاف';
            } elseif ($op === 'edit') {
                $res = $trenchCalc->updateTrenchBox($orderId, $boxId, $boxInput);
                if ($res['after'] === []) {
                    return [null, null];
                }
                $before = ['id' => $boxId] + $res['before'];
                $after = ['id' => $boxId] + $res['after'];
                $reason .= ' اتعدّل';
            } else {
                $reason = $uiDeleteReason();
                $row = $trenchCalc->archiveTrenchBox($orderId, $boxId, $reason, (int)$currentUser['id']);
                if ($row === null) {
                    throw new RuntimeException('مربع اللحام مش موجود على الأمر ده (ممكن يكون اتأرشف قبل كده).');
                }
                $before = $row;
                $after = ['archived_to' => 'wo_trench_boxes_archive', 'original_id' => $boxId];
            }
            $generated = null;
            $has = $pdo->prepare('SELECT COUNT(*) FROM wo_boq_items WHERE work_order_id = :id AND source_ref LIKE :ref');
            $has->execute([':id' => $orderId, ':ref' => TrenchCalcEngine::TRENCH_ROWS_SOURCE_REF . '%']);
            if ((int)$has->fetchColumn() > 0) {
                $generated = (int)$trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id'])['generated'];
                $rulesEngine->evaluate($orderId);
            }
            $auditLogger->log($orderId, $op === 'archive' ? 'data.row_archived' : TrenchCalcEngine::BOX_AUDIT_EVENT, $currentUser['id'], Auth::role(),
                $before, ['op' => $op, 'table' => 'wo_trench_boxes'] + ($after ?? []), $reason);
            return [$op, $generated];
        }, ['on_noop' => static function () use ($back): void {
            Security::flash('success', 'مفيش خانة اتغيرت في مربع اللحام.');
            Helpers::redirect($back);
        }]);
        $what = ['add' => 'اتضاف مربع اللحام', 'edit' => 'اتحفظ تعديل مربع اللحام', 'archive' => 'اتأرشف مربع اللحام (مش اتمسح نهائياً)'];
        Security::flash('success', $boxRes === null ? 'مفيش خانة اتغيرت في مربع اللحام.'
            : $what[$boxRes] . ($generated === null ? '. اضغط «احسب المقايسة بقواعد العقد» لتحديث بيان الأعمال.' : " واتعاد حساب المقايسة ({$generated} بند من صفوف الحفر)."));
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashDbError($e, 'orders/trench/box', 'ما اتحفظش مربع اللحام (ولا حاجة اتغيرت): ');
    } catch (InvalidArgumentException | RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Security::flash('error', $e->getMessage() . ' — ما اتحفظش حاجة.');
    }
    Helpers::redirect($back);
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/trench/calculate$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    try {
        $res = $guardedBoqAction('trench.calculate', $orderId, '/orders/' . $orderId . '?tab=boq',
            static fn() => $trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id']), ['lock_message' => 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.']);
        $rulesEngine->evaluate($orderId);
        Security::flash('success', "تم حساب المقايسة بقواعد العقد الموحد (R-04..R-11) وتوليد {$res['generated']} بند مسعّر في بيان الأعمال.");
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/trench/calculate', 'ما اتحسبتش المقايسة (ولا صف اتغير): ');
    } catch (RuntimeException $e) {
        Security::flash('error', 'ما اتحسبتش المقايسة (ولا صف اتغير): ' . $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Site Questions Answers (أسئلة الموقع Q-01..Q-15)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/site-questions/answer$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $qKey = trim((string)($_POST['question_key'] ?? ''));
    $code = trim((string)($_POST['item_code'] ?? ''));
    $ans  = trim((string)($_POST['answer'] ?? 'no'));
    $qty  = (float)$postNumber('quantity', 'الكمية', '/orders/' . $orderId . '?tab=review', 0.0);
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    // The code is resolved server-side from site_questions: an empty posted code is valid for a known question whose
    // contract-year code is empty (Q-13, Q-03B on a 2021 order, any question on an unknown-year order).
    if ($qKey !== '' && ($code !== '' || $siteQService->findQuestion($qKey) !== null)) {
        try {
            $res = $guardedBoqAction('site-questions.answer', $orderId, '/orders/' . $orderId . '?tab=review',
                static fn() => $siteQService->saveAnswer($orderId, $qKey, $code, $ans, $qty, (int)$currentUser['id'], Auth::role()),
                ['on_noop' => static function ($r) use ($orderId): void {
                    Security::flash(is_array($r) && in_array($r['action'] ?? '', ['unknown_year', 'unresolved', 'kept_no_archive'], true) ? 'error' : 'info',
                        is_array($r) ? (string)($r['message'] ?? '') . ' (مفيش أي تغيير)' : 'مفيش أي تغيير.');
                    Helpers::redirect('/orders/' . $orderId . '?tab=review');
                }]);
            $rulesEngine->evaluate($orderId);
            Security::flash(in_array($res['action'], ['unknown_year', 'unresolved', 'kept_no_archive'], true) ? 'error' : 'success', (string)$res['message']);
        } catch (PDOException $e) {
            $flashDbError($e, 'orders/site-questions/answer');
        } catch (RuntimeException $e) {
            Security::flash('error', $e->getMessage()); // order approved / missing (row lock check) — nothing saved
        }
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/site-questions/accept-suggested$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $lockedOrder = $woRepo->findById($orderId);
    if ($lockedOrder !== null && (string)$lockedOrder['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    try {
        $accepted = $guardedBoqAction('site-questions.accept', $orderId, '/orders/' . $orderId . '?tab=review',
            static fn() => $siteQService->acceptAllSuggested($orderId, (int)$currentUser['id'], Auth::role()),
            ['on_noop' => static function () use ($orderId): void {
                Security::flash('success', 'لا توجد أسئلة مفتوحة ذات إجابات مقترحة A/B.');
                Helpers::redirect('/orders/' . $orderId . '?tab=review');
            }]);
        $rulesEngine->evaluate($orderId);
        Security::flash('success', $accepted > 0 ? "تم قبول {$accepted} إجابة مقترحة من المستندات (الفئة A/B)." : 'لا توجد أسئلة مفتوحة ذات إجابات مقترحة A/B.');
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/site-questions/accept-suggested');
    } catch (RuntimeException $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/site-questions/bulk-no$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $lockedOrder = $woRepo->findById($orderId);
    if ($lockedOrder !== null && (string)$lockedOrder['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $onlyNoSugg = ((string)($_POST['all_remaining'] ?? '0') !== '1');
    try {
        $cnt = $guardedBoqAction('site-questions.bulk-no', $orderId, '/orders/' . $orderId . '?tab=review',
            static fn() => $siteQService->bulkAnswerNo($orderId, (int)$currentUser['id'], Auth::role(), $onlyNoSugg, true),
            ['on_noop' => static function () use ($orderId): void {
                Security::flash('success', 'تم تسجيل «لا» لعدد 0 سؤال موقع بلا كمية مقترحة.');
                Helpers::redirect('/orders/' . $orderId . '?tab=review');
            }]);
        $rulesEngine->evaluate($orderId);
        Security::flash('success', "تم تسجيل «لا» لعدد {$cnt} سؤال موقع بلا كمية مقترحة.");
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/site-questions/bulk-no');
    } catch (RuntimeException $e) {
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Order Metadata Update (POST /orders/{id}/meta/update)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/meta/update$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $before = $woRepo->findById($orderId);
    if ($before !== null && (string)$before['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    try {
        // spec A12: the header save and the automatic repricing are previewed / confirmed as one transaction
        $rp = $guardedBoqAction('meta.update', $orderId, '/orders/' . $orderId . '?tab=quantities', static function () use ($woRepo, $boqRepo, $auditLogger, $orderId, $before, $currentUser): ?array {
            // «الاستشاري» (migration 034) only when the form sent it: a post without the field keeps the stored name
            $woRepo->updateMetadata($orderId, (isset($_POST['consultant_name']) ? ['consultant_name' => (string)$_POST['consultant_name']] : []) + [
                'wo_type'       => (string)($_POST['wo_type'] ?? ''),
                'contract_no'   => (string)($_POST['contract_no'] ?? ''),
                'price_year'    => (string)($_POST['price_year'] ?? '2026'),
                'location'      => (string)($_POST['location'] ?? ''),
                'project_name'  => (string)($_POST['project_name'] ?? ''),
                'station_no'    => (string)($_POST['station_no'] ?? ''),
                'region'        => (string)($_POST['region'] ?? 'جدة'),
                'delivery_date' => (string)($_POST['delivery_date'] ?? ''),
            ]);
            $after = $woRepo->findById($orderId);
            $auditLogger->log($orderId, 'order.meta_updated', $currentUser['id'], Auth::role(), $before, $after, 'تحديث بيانات أمر العمل والعقد وسنة الأسعار');
            // إعادة تسعير تلقائية حسب عقد الأمر وقائمة أسعاره عند تغيّر العقد أو السنة (لا اختيار يدوي)
            $rp = null;
            if ($after !== null && $before !== null && (string)$after['status'] !== 'approved'
                && ((string)($before['contract_no'] ?? '') !== (string)($after['contract_no'] ?? '') || (int)($before['price_year'] ?? 0) !== (int)($after['price_year'] ?? 0))) {
                $rp = $boqRepo->repriceForOrderContract($orderId, $after);
                $auditLogger->log($orderId, 'boq.repriced', $currentUser['id'], Auth::role(), null, $rp, "إعادة تسعير تلقائية بعد تغيير العقد إلى قائمة أسعار {$rp['year']}");
            }
            return $rp;
        }, ['on_noop' => static function () use ($orderId): void {
            Security::flash('success', 'تم تحديث بيانات أمر العمل والعقد بنجاح (مفيش أي حقل اتغير).');
            Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
        }]);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتحفظتش بيانات الأمر.'); // invalid date (Helpers::parseUserDate)
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/meta/update', 'ما اتحفظتش بيانات الأمر: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $repricedMsg = $rp !== null ? " وأُعيد تسعير {$rp['updated']} بند تلقائياً حسب قائمة أسعار عقد الأمر ({$rp['year']})." : '';
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تم تحديث بيانات أمر العمل والعقد بنجاح.' . $repricedMsg);
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
}

// Reprice Order BOQ according to Bound Contract Year 2026 vs 2021 (POST /orders/{id}/boq/reprice)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/reprice$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً لإعادة التسعير.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    $res = $guardedBoqAction('boq.reprice', $orderId, '/orders/' . $orderId . '?tab=boq', static function () use ($boqRepo, $auditLogger, $orderId, $order, $currentUser): array {
        $res = $boqRepo->repriceForOrderContract($orderId, $order);
        $auditLogger->log($orderId, 'boq.repriced', $currentUser['id'], Auth::role(), null, $res, "إعادة تسعير المقايسة حسب قائمة أسعار {$res['year']}");
        return $res;
    }, ['lock_message' => 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً لإعادة التسعير.', 'on_noop' => static function ($r) use ($orderId): void {
        Security::flash('info', 'كل البنود على سعر قائمة ' . (is_array($r) ? (string)($r['year'] ?? '') : '') . ' بالفعل — ما اتغيرش أي سعر.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }]);
    $rulesEngine->evaluate($orderId);
    $msg = "تمت إعادة تسعير {$res['updated']} بند حسب قائمة أسعار {$res['year']}.";
    if ($res['missing_price'] > 0) {
        $msg .= " (تنبيه: {$res['missing_price']} بند غير مسعّر في قائمة {$res['year']} وأُبقي فارغاً).";
    }
    Security::flash('success', $msg);
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Drawing Counts Rules D-01..D-07 (POST /orders/{id}/drawing-counts/save)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/drawing-counts/save$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    try {
        // spec A4: previewed (the zero-save rule of batch 9 still refuses first, with its message), then confirmed
        $res = $guardedBoqAction('drawing-counts.save', $orderId, '/orders/' . $orderId . '?tab=review',
            static fn() => $trenchCalc->saveAndApplyDrawingCounts($orderId, $_POST, $currentUser['id']),
            ['on_noop' => static function () use ($orderId): void {
                Security::flash('info', 'أعداد الكروكي هي هي، وبنود قواعد D-02..D-07 هي هي من غير تغيير (ما اتأرشفش ولا اتضاف أي بند).');
                Helpers::redirect('/orders/' . $orderId . '?tab=review');
            }]);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتحفظتش أعداد الكروكي.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/drawing-counts/save', 'ما اتحفظتش أعداد الكروكي: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتحفظتش أعداد الكروكي (ما اتغيرش أي بند).');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $rulesEngine->evaluate($orderId);
    // rule (a): the human-decided lines of a rule code stay as they are (not archived, no second line on top)
    $keptMsg = '';
    if (!empty($res['kept'])) {
        $keptMsg = ' البنود دي فضلت زي ما هي لأنها متراجعة من إنسان (ما اتأرشفتش وما اتضافش فوقها سطر تاني — لو عايز تغيّرها، عدّلها من المقايسة): '
            . implode('، ', array_map(static fn(array $k): string => $k['item_code'] . ' (الموجود ' . implode(' + ', array_map(static fn(array $r): string => rtrim(rtrim(number_format((float)$r['quantity'], 3, '.', ''), '0'), '.'), $k['rows']))
                . '، من الكروكي ' . rtrim(rtrim(number_format((float)$k['derived_qty'], 3, '.', ''), '0'), '.') . ')', $res['kept'])) . '.';
    }
    if (!empty($res['unchanged'])) {
        Security::flash('info', 'تم حفظ أعداد الكروكي. بنود قواعد D-02..D-07 هي هي من غير تغيير (ما اتأرشفش ولا اتضاف أي بند).' . $keptMsg);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    Security::flash('success', "تم حفظ أعداد الكروكي وتطبيق قواعد D-02..D-07 ({$res['applied']} بند مضاف إلى بيان الأعمال)." . $keptMsg);
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Quick SEC Extras: Micro-trenching, HDD, Cables, Joints (POST /orders/{id}/extras/save)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/extras/save$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    try {
        $res = $guardedBoqAction('extras.save', $orderId, '/orders/' . $orderId . '?tab=quantities',
            static fn() => $trenchCalc->addQuickSecExtras($orderId, $_POST, $currentUser['id']),
            ['lock_message' => 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.', 'on_noop' => static function ($r) use ($orderId): void {
                // review of 851eee5 (M): every item already on the order → added 0 = noop; name the existing lines
                $exMsg = implode(' · ', array_column(is_array($r) ? ($r['existing'] ?? []) : [], 'message'));
                Security::flash($exMsg !== '' ? 'info' : 'success', $exMsg !== '' ? $exMsg : 'لم يتم إدخال أي كميات موجبة.');
                Helpers::redirect('/orders/' . $orderId . '?tab=boq');
            }]);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتضافش أي بند.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $rulesEngine->evaluate($orderId);
    // ق-ط (2): an item already on the order is not added nor summed — its line is named, the person edits it from the BOQ
    $existingMsg = implode(' · ', array_column($res['existing'] ?? [], 'message'));
    if ($res['added'] > 0) {
        Security::flash('success', "تمت إضافة {$res['added']} بند تمديد/حفر أفقي إلى بيان الأعمال." . ($existingMsg !== '' ? ' ' . $existingMsg : ''));
    } else {
        Security::flash('info', $existingMsg !== '' ? $existingMsg : 'لم يتم إدخال أي كميات موجبة.');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Lab Test Certificate Items: Soil / Asphalt / Compaction (POST /orders/{id}/lab-tests/save)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/lab-tests/save$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    try {
        $res = $guardedBoqAction('lab-tests.save', $orderId, '/orders/' . $orderId . '?tab=quantities', static function () use ($trenchCalc, $auditLogger, $orderId, $currentUser): array {
            $res = $trenchCalc->addLabTestItems($orderId, $_POST, $currentUser['id']);
            if ($res['added'] > 0) {
                $auditLogger->log($orderId, 'boq.lab_tests_added', $currentUser['id'], Auth::role(), null, $res, 'إضافة بنود شهادة اختبارات التربة والإسفلت والدك');
            }
            return $res;
        }, ['lock_message' => 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.', 'on_noop' => static function ($r) use ($orderId): void {
            // review of 851eee5 (M): every lab item already on the order → added 0 = noop; name the existing lines
            $exMsg = implode(' · ', array_column(is_array($r) ? ($r['existing'] ?? []) : [], 'message'));
            Security::flash('info', $exMsg !== '' ? $exMsg : 'لم يتم إدخال أي كميات موجبة لبنود المختبر.');
            Helpers::redirect('/orders/' . $orderId . '?tab=boq');
        }]);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage() . ' — ما اتضافش أي بند.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $rulesEngine->evaluate($orderId);
    // ق-ط (2): a lab item already on the order is not added nor summed — its line is named
    $existingMsg = implode(' · ', array_column($res['existing'] ?? [], 'message'));
    if ($res['added'] > 0) {
        Security::flash('success', "تمت إضافة {$res['added']} بند من شهادة اختبارات التربة والإسفلت إلى بيان الأعمال." . ($existingMsg !== '' ? ' ' . $existingMsg : ''));
    } else {
        Security::flash('info', $existingMsg !== '' ? $existingMsg : 'لم يتم إدخال أي كميات موجبة لبنود المختبر.');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Delete Work Order (POST /orders/{id}/delete — Admin only)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.delete');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=log');
    $before = $woRepo->findById($orderId);
    $delReason = trim((string)($_POST['delete_reason'] ?? 'حذف ناعم بواسطة مدير النظام'));
    try {
        $woRepo->deleteOrder($orderId, $rootDir, (int)$currentUser['id'], $delReason);
        $auditLogger->log($orderId, 'order.soft_deleted', $currentUser['id'], Auth::role(), $before, ['deleted_at' => date('Y-m-d H:i:s')], $delReason);
        Security::flash('success', 'تم أرشفة أمر العمل (حذف ناعم محمي) بنجاح.');
        Helpers::redirect('/orders');
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/delete');
        Helpers::redirect('/orders/' . $orderId . '?tab=log');
    } catch (Throwable $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=log');
    }
}

// Rule Recalculation Proposal Decision (POST /orders/{id}/proposals/{pid}/decide)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/proposals/([0-9]+)/decide$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $propId  = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $decision = trim((string)($_POST['decision'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    if ($ruleRegistry->decideProposal($propId, $orderId, $decision, (int)$currentUser['id'], Auth::role(), $note, $auditLogger)) {
        Security::flash('success', $decision === 'accepted' ? 'تم قبول اقتراح إعادة الحساب وتحديث التقييم.' : 'تم رفض اقتراح إعادة الحساب وتوثيق القرار.');
    } else {
        Security::flash('error', 'تعذر تحديث اقتراح إعادة الحساب.');
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Recorded Audit Decisions (سجّل قراراً)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/decisions/add$#', $routePath, $m)) {
    // review of batch 2 (H-1): orders.edit + the approved lock; an RN-061 frame-marker code is refused here — a frame
    // decision is recorded only through POST /orders/{id}/frame-decisions (bound to the marker, audited)
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $ruleCode = trim((string)($_POST['rule_code'] ?? ''));
    $note     = trim((string)($_POST['decision_note'] ?? ''));
    if (str_starts_with(strtoupper($ruleCode), TrenchCalcEngine::SURFACE_CHOICE_PREFIX)) { // batch 36 review M5
        Security::flash('error', 'القرار ما اتسجلش: اختيار السطح «راجع» من الزرار في تبويب الكميات بس.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    if (str_starts_with(strtoupper($ruleCode), OrderFrameChecks::CODE_PREFIX)) {
        Security::flash('error', "القرار ما اتسجلش: علامات الفريم ({$ruleCode}) قرارها من خانة «علامات المراجعة على الفريمات» في بطاقة الاعتماد بس.");
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    $lockedOrder = $woRepo->findById($orderId);
    if ($lockedOrder !== null && (string)$lockedOrder['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    // batch 29 review M8: a V-25 decision lets a >20% length gap be approved — it needs «اعتماد» rights and its audit
    // keeps the lengths as they are at the decision (RulesEngine::v25Snapshot)
    $isV25 = strtoupper($ruleCode) === RulesEngine::V25_DECISION_CODE;
    if ($isV25 && !Auth::can(RulesEngine::V25_DECISION_PERMISSION)) {
        Security::flash('error', 'القرار ده محتاج صلاحية الاعتماد — اطلبه من المسؤول.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    if ($ruleCode !== '' && $note !== '') {
        $decisionId = $trenchCalc->recordDecision($orderId, $ruleCode, $note, $currentUser['id']);
        if ($isV25) {
            $auditLogger->log($orderId, RulesEngine::V25_DECISION_EVENT, $currentUser['id'], Auth::role(), null,
                ['decision_id' => $decisionId, 'note' => $note] + $rulesEngine->v25Snapshot($orderId), $note);
        }
        Security::flash('success', "تم توثيق قرارك على التنبيه ({$ruleCode}) في سجل التدقيق.");
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// RN-061 §5 amber marker decision (POST /orders/{id}/frame-decisions): code + decision + reason → wo_decisions (rule_code
// = the marker code, decision_note = «القرار — السبب») + audit frame.decision_recorded. orders.edit + CSRF; the order row
// is locked (FOR UPDATE) and an approved order is refused inside the transaction; only a CURRENT amber marker's code.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/frame-decisions$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');
    $code = strtoupper(trim((string)($_POST['code'] ?? '')));
    $decision = Helpers::strSub(trim((string)($_POST['decision'] ?? '')), 0, 400);
    $reason = Helpers::strSub(trim((string)($_POST['reason'] ?? '')), 0, 500);
    if (!in_array($code, OrderFrameChecks::DECISION_CODES, true) || $decision === '' || $reason === '') {
        Security::flash('error', 'القرار ما اتسجلش: لازم كود علامة عنبري (' . implode(' / ', OrderFrameChecks::DECISION_CODES) . ') + نص القرار + السبب.');
        Helpers::redirect('/orders/' . $orderId . '?tab=review');
    }
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT status FROM work_orders WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $orderId]);
        $status = $st->fetchColumn();
        if ($status === false) {
            throw new \RuntimeException('أمر العمل مش موجود.');
        }
        if ((string)$status === 'approved') {
            throw new \RuntimeException(TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        }
        // only an OPEN amber marker shown now (no decision yet, or its decision no longer holds - review M-2); with two
        // markers of one code (3W per milling item) the posted key picks the one
        $postedKey = trim((string)($_POST['key'] ?? ''));
        $open = array_values(array_filter($frameChecks->evaluate($orderId)['markers'], static fn(array $mk): bool => $mk['tone'] === 'amber'
            && $mk['code'] === $code && $mk['decision'] === null && ($postedKey === '' || (string)$mk['key'] === $postedKey)));
        if ($open === []) {
            throw new \RuntimeException("مفيش علامة عنبري {$code} مفتوحة على الأمر ده دلوقتي — ما اتسجلش قرار.");
        }
        if (count($open) > 1) {
            throw new \RuntimeException("فيه أكتر من علامة {$code} مفتوحة — القرار لازم يتسجل من الفورم بتاع كل علامة (البند).");
        }
        $marker = $open[0];
        $note = 'القرار: ' . $decision . ' — السبب: ' . $reason;
        $decId = $trenchCalc->recordDecision($orderId, $code, $note, (int)$currentUser['id']);
        // review H-1 / M-2: the audit event names the wo_decisions id and binds the decision to the marker's key / value
        $auditLogger->log($orderId, OrderFrameChecks::DECISION_AUDIT_EVENT, (int)$currentUser['id'], Auth::role(),
            ['code' => $code, 'marker' => $marker['text'], 'key' => $marker['key'], 'value' => $marker['value'], 'previous_decision' => $marker['stale_decision']['decision_note'] ?? null],
            OrderFrameChecks::decisionPayload($decId, $marker, $decision, $reason), 'RN-061 §5: قرار على علامة عنبري');
        $pdo->commit();
        Security::flash('success', "اتسجل قرارك على العلامة {$code}.");
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashDbError($e, 'orders/frame-decisions', 'ما اتسجلش القرار: ');
    } catch (\RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Security::flash('error', $e->getMessage());
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// New Version / Unlock Approved Work Order (POST /orders/{id}/new-version)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/new-version$#', $routePath, $m)) {
    Auth::requirePermission('orders.reopen');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId);

    $order = $woRepo->findById($orderId);
    if ($order === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
        exit;
    }

    $reason = Helpers::strSub(trim((string)($_POST['reason'] ?? '')), 0, 500);
    $newVer = $woRepo->createNewVersion($orderId, $currentUser['id'], $reason);
    $boqRepo->unlockForNewVersion($orderId);
    $rulesEngine->evaluate($orderId);
    $auditLogger->log($orderId, 'version.opened', $currentUser['id'], Auth::role(), ['version' => $order['version_no'] ?? 1], ['version' => $newVer], $reason);
    Security::flash('success', "تم فتح الإصدار الجديد v{$newVer} وإعادة الأمر لحالة المراجعة للتعديل.");
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Task 3: BOQ Add / Update / Delete (locked when approved)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/add$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // G2: as boq/{id}/delete
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');

    $order = $woRepo->findById($orderId);
    if ($order === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
        exit;
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }

    $catalogId = (int)($_POST['contract_item_id'] ?? 0);
    $qty = (float)$postNumber('quantity', 'الكمية', '/orders/' . $orderId . '?tab=boq', 0.0);
    $notes = Helpers::strSub(trim((string)($_POST['notes'] ?? '')), 0, 500);

    if ($qty <= 0) {
        Security::flash('error', 'يرجى إدخال كمية موجبة أكبر من صفر.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }

    // batch 25 (L-01): the evidence of a manual 306010006 line (other agency's milling) — the document + the segments it
    // covers; BoqRepository::addItem refuses that item without them (other items ignore it)
    $millingEvidence = ['doc_id' => (int)($_POST['milling_doc_id'] ?? 0), 'row_ids' => (string)($_POST['milling_row_ids'] ?? '')];
    // review M-2: a 306010006 line with its segments → the order's 306010004 / 306010005 on them drop in the SAME run
    // (TrenchCalcEngine::resyncMillingByOther = calculateAndSyncBoq), previewed with the line — never both billed
    $addManualLine = static fn(array $data): int => $trenchCalc->addLineAndResyncMilling($orderId, $data, (int)$currentUser['id']);
    if ($catalogId > 0) {
        $resolved = $pricingSvc->resolveCatalogIdForOrder($catalogId, $order);
        if (!$resolved['found']) {
            Security::flash('error', 'البند المختار غير موجود في الكتالوج.');
            Helpers::redirect('/orders/' . $orderId . '?tab=boq');
        }

        $cOverride = $postNumber('contractor_unit_price', 'سعر المقاول', '/orders/' . $orderId . '?tab=boq');
        $sOverride = $postNumber('consultant_unit_price', 'سعر الاستشاري', '/orders/' . $orderId . '?tab=boq');
        $resolvedCPrice = $cOverride ?? $resolved['contractor_price'];
        $resolvedSPrice = $sOverride ?? $resolved['consultant_price'];

        try {
            $guardedBoqAction('boq.add', $orderId, '/orders/' . $orderId . '?tab=boq', static fn() => $addManualLine([
                'contract_item_id'      => $resolved['catalog_id'],
                'item_code'             => $resolved['target_code'],
                'description'           => $resolved['description'] ?? '',
                'unit'                  => $resolved['unit'] ?? 'EA',
                'quantity'              => $qty,
                'contractor_unit_price' => $resolvedCPrice,
                'consultant_unit_price' => $resolvedSPrice,
                'source'                => 'manual',
                'notes'                 => $notes,
                'milling_evidence'      => $millingEvidence,
            ]), ['lock_message' => 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.']); // spec B1: previewed
        } catch (\InvalidArgumentException $e) {
            Security::flash('error', $e->getMessage());
            Helpers::redirect('/orders/' . $orderId . '?tab=boq');
        }
    } else {
        $code = trim((string)($_POST['custom_code'] ?? ''));
        $desc = trim((string)($_POST['custom_description'] ?? ''));
        $unit = trim((string)($_POST['custom_unit'] ?? '')) ?: 'عدد';
        $cPrice = (float)$postNumber('contractor_unit_price', 'سعر المقاول', '/orders/' . $orderId . '?tab=boq', 0.0);
        $sPrice = (float)$postNumber('consultant_unit_price', 'سعر الاستشاري', '/orders/' . $orderId . '?tab=boq', $cPrice);

        if ($code === '' || $desc === '') {
            Security::flash('error', 'اختر بنداً من كتالوج العقد الموحد أو أدخل كود ووصف البند المخصص.');
            Helpers::redirect('/orders/' . $orderId . '?tab=boq');
        }

        try {
            $guardedBoqAction('boq.add', $orderId, '/orders/' . $orderId . '?tab=boq', static fn() => $addManualLine([
                'contract_item_id'      => null,
                'item_code'             => Helpers::strSub($code, 0, 40),
                'description'           => Helpers::strSub($desc, 0, 500),
                'unit'                  => Helpers::strSub($unit, 0, 40),
                'quantity'              => $qty,
                'contractor_unit_price' => max(0.0, $cPrice),
                'consultant_unit_price' => max(0.0, $sPrice),
                'source'                => 'manual',
                'price_source'          => 'external_supplier',
                'notes'                 => $notes,
                'milling_evidence'      => $millingEvidence,
            ]), ['lock_message' => 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.']); // spec B1: previewed
        } catch (\InvalidArgumentException $e) {
            Security::flash('error', $e->getMessage());
            Helpers::redirect('/orders/' . $orderId . '?tab=boq');
        }
    }

    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تمت إضافة البند إلى بيان الأعمال وتحديث الإجماليات.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// RN-020 #2: the LV allowance is a fixed owner rule (5 m per joint = 2.5 m per end, K-08) — no per-order rate any more.
// The route stays (old forms / bookmarks) but changes nothing: it only redirects to the review tab with the rule.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/allowances/rate$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    Security::flash('info', 'السماح بقى قاعدة ثابتة 5 م (2.5 م لكل طرف) — K-08');
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/update$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // G2: as boq/{id}/delete
    $orderId = (int)$m[1];
    $itemId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');

    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }

    $qty = (float)$postNumber('quantity', 'الكمية', '/orders/' . $orderId . '?tab=boq', 0.0);
    $cPrice = (float)$postNumber('contractor_unit_price', 'سعر المقاول', '/orders/' . $orderId . '?tab=boq', 0.0);
    $sPrice = (float)$postNumber('consultant_unit_price', 'سعر الاستشاري', '/orders/' . $orderId . '?tab=boq', 0.0);
    $notes = Helpers::strSub(trim((string)($_POST['notes'] ?? '')), 0, 500);

    if ($qty <= 0) {
        Security::flash('error', 'الكمية يجب أن تكون أكبر من صفر.');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }

    try {
        $guardedBoqAction('boq.update', $orderId, '/orders/' . $orderId . '?tab=boq', // spec B2: previewed
            static fn() => $boqRepo->updateItem($orderId, $itemId, $qty, max(0.0, $cPrice), max(0.0, $sPrice), $notes, $currentUser['id']),
            ['lock_message' => 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.', 'on_noop' => static function () use ($orderId): void {
                Security::flash('info', 'البند هو هو من غير تغيير.');
                Helpers::redirect('/orders/' . $orderId . '?tab=boq');
            }]);
    } catch (\InvalidArgumentException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تم تحديث البند وإعادة حساب الإجماليات.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/boq/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $itemId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=boq');

    try {
        // totals recalculated inside; the approved lock is checked inside the transaction (spec B3: previewed first)
        $delReason = $uiDeleteReason();
        // review M-2: removing a 306010006 line with its segments gives them back their 306010004 / 306010005 in the same run
        $archived = $guardedBoqAction('boq.delete', $orderId, '/orders/' . $orderId . '?tab=boq',
            static function () use ($archiveRowFromUi, $trenchCalc, $orderId, $itemId, $delReason, $currentUser): ?array {
                $row = $archiveRowFromUi('wo_boq_items', $orderId, $itemId, $delReason, 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.');
                $trenchCalc->resyncMillingByOther($orderId, $row, (int)$currentUser['id']);
                return $row;
            },
            ['lock_message' => 'النسخة معتمدة ومقفلة ضد التعديل المباشر. افتح إصداراً جديداً أولاً.', 'on_noop' => static function () use ($orderId): void {
                Security::flash('error', 'البند مش موجود على الأمر ده (ممكن يكون اتأرشف قبل كده).');
                Helpers::redirect('/orders/' . $orderId . '?tab=boq');
            }]);
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/boq/delete', 'ما اتأرشفش البند: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    if ($archived === null) {
        Security::flash('error', 'البند مش موجود على الأمر ده (ممكن يكون اتأرشف قبل كده).');
        Helpers::redirect('/orders/' . $orderId . '?tab=boq');
    }
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'اتأرشف الصف (مش اتمسح نهائياً). البند اتشال من بيان الأعمال واتعاد حساب الإجماليات.');
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Task 4, 5 & 8: Documents Upload, Download, Parse/OCR, Delete
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/upload$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');

    if ($woRepo->findById($orderId) === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
        exit;
    }

    $docType = trim((string)($_POST['doc_type'] ?? 'other'));
    $file = $_FILES['document_file'] ?? [];

    try {
        $doc = $docRepo->storeUpload($orderId, $docType, is_array($file) ? $file : [], $currentUser['id']);
        $filePath = $docRepo->getFilePath($doc);
        $ext = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));
        $extraMsg = '';
        $labWarning = '';

        // Auto-parse SAP or Quantity Calc Excel/CSV immediately on upload
        if ($docType === 'sap_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
            $res = $excelParser->parseSapFile($orderId, (int)$doc['id'], $filePath, $ext);
            $summary = ExcelParserService::sapImportSummary($res);
            $docRepo->updateParseStatus((int)$doc['id'], ExcelParserService::sapImportStatus($res), $summary);
            $extraMsg = ' ' . $summary;
        } elseif ($docType === 'qty_calc_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
            $res = $excelParser->parseQtyCalcFile($orderId, (int)$doc['id'], $filePath, $ext);
            $summary = "تم استخراج {$res['imported']} بند من نموذج حساب الكميات.";
            $docRepo->updateParseStatus((int)$doc['id'], 'parsed', $summary);
            $extraMsg = ' ' . $summary;
        } elseif (($docType === 'sketch' || $docType === 'materials_list') && in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            $ocr = $ocrService->processDocument($orderId, $doc, $filePath);
            $summary = 'OCR (' . $ocr['engine'] . '): '
                . ($ocr['detected_wo_number'] ? 'أمر العمل ' . $ocr['detected_wo_number'] : 'لم يُلتقط رقم أمر العمل تلقائياً');
            $docRepo->updateParseStatus((int)$doc['id'], 'ocr_done', $summary);
            $extraMsg = ' تم تشغيل قراءة ' . ($docType === 'sketch' ? 'الكروكي' : 'قائمة المواد') . ' تلقائياً.';
            // the person picked «الكروكي»: a lab certificate is only warned about, the type stays
            $lab = $docType === 'sketch' ? $intakeSvc->checkLabCertificate($orderId, $doc, (string)($ocr['extracted_text'] ?? ''), true, (int)$currentUser['id']) : null;
            $labWarning = $lab['action'] ?? '';
        }

        $rulesEngine->evaluate($orderId);
        Security::flash('success', 'تم رفع الملف «' . $doc['original_name'] . '» بنجاح.' . $extraMsg);
        if ($labWarning !== '') {
            Security::flash('warning', $labWarning);
        }
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/documents/upload');
    } catch (Throwable $e) {
        Security::flash('error', $e->getMessage());
    }

    Helpers::redirect('/orders/' . $orderId . '?tab=documents');
}

if ($method === 'GET' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/(download|view)$#', $routePath, $m)) {
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $mode = $m[3];
    $doc = $docRepo->findById($orderId, $docId);
    if ($doc === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'المستند غير موجود']);
        exit;
    }

    $path = $docRepo->getFilePath($doc);
    if (!is_file($path)) {
        Security::flash('error', 'الملف غير موجود على القرص.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }

    $origName = (string)$doc['original_name'];
    // B1 (UI_UX_AUDIT): the sketch/document preview is an <iframe> on the order page. The global X-Frame-Options: DENY
    // blocked it (blocked icon). Only previewable types (PDF / images, MIME by extension) are served inline, framable by
    // this same origin only; every other type is a download.
    $previewMime = $mode === 'view' ? DocumentRepository::previewMime($origName) : null;
    $disp = $previewMime !== null ? 'inline' : 'attachment';
    if ($previewMime !== null) {
        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: frame-ancestors 'self'");
    }
    header('Content-Type: ' . ($previewMime ?? (string)$doc['mime_type']));
    header('Content-Disposition: ' . $disp . '; filename="' . rawurlencode($origName) . '"; filename*=UTF-8\'\'' . rawurlencode($origName));
    header('Content-Length: ' . (string)filesize($path));
    readfile($path);
    exit;
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/parse$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');

    $doc = $docRepo->findById($orderId, $docId);
    if ($doc === null) {
        Security::flash('error', 'المستند غير موجود.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }

    if ((string)$doc['parse_status'] === 'split') {
        // batch 30: a split bundle is read through its sections — reading it again would read its pages twice
        Security::flash('error', 'الحزمة دي اتقسمت لأقسام: كل قسم بيتقري لوحده. عشان تعيد التقسيم احذف الأقسام الأول.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }
    $path = $docRepo->getFilePath($doc);
    $ext = strtolower(pathinfo((string)$doc['original_name'], PATHINFO_EXTENSION));

    try {
        if ($doc['doc_type'] === 'sap_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
            $res = $excelParser->parseSapFile($orderId, $docId, $path, $ext);
            $summary = ExcelParserService::sapImportSummary($res);
            $docRepo->updateParseStatus($docId, ExcelParserService::sapImportStatus($res), $summary);
            Security::flash(empty($res['failed']) ? 'success' : 'error', $summary);
        } elseif ($doc['doc_type'] === 'qty_calc_excel' && in_array($ext, ['xlsx', 'csv'], true)) {
            $res = $excelParser->parseQtyCalcFile($orderId, $docId, $path, $ext);
            $summary = "تم استخراج {$res['imported']} بند من نموذج حساب الكميات.";
            $docRepo->updateParseStatus($docId, 'parsed', $summary);
            Security::flash('success', $summary);
        } elseif (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            $ocr = $ocrService->processDocument($orderId, $doc, $path);
            $summary = 'OCR (' . $ocr['engine'] . '): '
                . ($ocr['detected_wo_number'] ? 'رقم الأمر ' . $ocr['detected_wo_number'] : 'جاهز للمراجعة اليدوية');
            $docRepo->updateParseStatus($docId, 'ocr_done', $summary);
            Security::flash('success', 'تم تشغيل قراءة OCR للمستند بنجاح.');
        } else {
            Security::flash('info', 'نوع هذا المستند لا يدعم القراءة التلقائية.');
        }
        $rulesEngine->evaluate($orderId);
    } catch (PDOException $e) {
        $docRepo->updateParseStatus($docId, 'failed', 'خطأ في قاعدة البيانات (التفاصيل في سجل الأخطاء)');
        $flashDbError($e, 'orders/documents/parse', 'تعذرت القراءة: ');
    } catch (Throwable $e) {
        $docRepo->updateParseStatus($docId, 'failed', $e->getMessage());
        Security::flash('error', 'تعذرت القراءة: ' . $e->getMessage());
    }

    Helpers::redirect('/orders/' . $orderId . '?tab=documents');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/ocr-manual$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');

    $text = (string)($_POST['ocr_text'] ?? '');
    $ocrDoc = $docRepo->findById($orderId, $docId);
    if ($ocrDoc === null || (string)$ocrDoc['parse_status'] === 'split') { // batch 30: a split bundle keeps its stored text
        Security::flash('error', $ocrDoc === null ? 'المستند غير موجود.' : 'الحزمة دي اتقسمت لأقسام: عدّل نص القسم نفسه.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }
    $ocr = $ocrService->saveManualText($orderId, $docId, $text);
    $summary = 'نص OCR مراجع يدوياً' . ($ocr['detected_wo_number'] ? ' — أمر العمل: ' . $ocr['detected_wo_number'] : '');
    $docRepo->updateParseStatus($docId, 'ocr_done', $summary);
    $rulesEngine->evaluate($orderId);

    Security::flash('success', 'تم حفظ نص الـ OCR وإعادة تحليل البيانات المستخرجة.');
    Helpers::redirect('/orders/' . $orderId . '?tab=documents');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/ocr-to-trench$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');

    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }
    // batch 27b (coordinator 2026-12-10): an approved / delivered order never takes a move
    if ($trenchCalc->isApprovedOrDelivered($orderId)) {
        Security::flash('error', TrenchCalcEngine::MOVE_LOCKED_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }

    // decision D5: an active attachment only; its name gives the drawing voltage (L.T / H.T, decision D2)
    // batch 30: never the stored text of a split bundle (its sections carry the pages)
    $ocrStmt = $pdo->prepare("SELECT o.*, d.original_name FROM wo_ocr_results o INNER JOIN wo_documents d ON d.id = o.document_id AND d.deleted_at IS NULL AND d.parse_status <> 'split' WHERE o.work_order_id = :wo AND o.document_id = :doc ORDER BY o.id DESC LIMIT 1");
    $ocrStmt->execute([':wo' => $orderId, ':doc' => $docId]);
    $ocrRow = $ocrStmt->fetch();
    $addedRows = 0;
    $skippedDup = 0;
    $rejectedLen = [];
    $archivedRows = 0;

    if (is_array($ocrRow)) {
        // Phase 1 (decisions D1 / D2): the stored text read again with the current rules — the drawing table governs the
        // asphalt length, the voltage from the drawing name, never a default «1 MV cable»
        // batch 27 (guide v2 p3 check 1): the drawing reader's saved table of this document splits the surfaces
        // batch 31 (C): the employee's re-read — each row's cable count only from its segments' marks («3-300LT»), no default
        // batch 36: the employee's choices on this drawing's «راجع» surfaces (none = the table, as before)
        $ocrRow['surface_choices'] = $trenchCalc->surfaceChoices($orderId)[$docId] ?? [];
        $suggested = OcrService::trenchRowsFromOcr($ocrRow, (string)($order['wo_type'] ?? ''), 0,
            OcrService::readerLengthTable($order !== null ? (new DrawingReader($docRepo, $rootDir))->latest($order) : null, $docId), true);
        // batch 27b (coordinator 2026-12-10, «the user decides»): an order that already has trench rows never takes the
        // drawing's rows on its own — the choice screen first («استبدال» / «إضافة مسار جديد» with the route's name)
        // an order with detailed drawing segments / the owner's table refuses ANY push first — the reasoned refusal as info,
        // whatever this drawing reads (m50: on 74 the «no lengths» message of L1 below had taken its place)
        $moveDetailed = $trenchCalc->detailedSegmentCount($orderId);
        if ($moveDetailed > 0) {
            Security::flash('info', TrenchCalcEngine::detailedSegmentsRefusal($moveDetailed, $trenchCalc->ownerDocSegmentCount($orderId)));
            Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
        }
        if ($suggested['rows'] === []) {   // review L1 of 0f3f2b89: a drawing with no lengths = that message, never the choice
            Security::flash('info', 'لم تُوجد أطوال حفريات كروكي (AS/NG/T/CP) لنقلها.');
            Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
        }
        $moveChoice = trim((string)($_POST['trench_choice'] ?? ''));
        $moveNote = TrenchCalcEngine::cleanRouteNote((string)($_POST['route_note'] ?? ''));   // one line, ≤ 120 (L3)
        $moveDocName = (string)($ocrRow['original_name'] ?? '');
        $moveSummary = $trenchCalc->moveSummary($orderId, $suggested['rows'], $docId);
        if ($moveSummary['existing_rows'] > 0) {
            if ($moveChoice === '') {
                $renderPage('orders/trench_move_choice', [
                    'pageTitle' => 'نقل أطوال المخطط', 'order' => $order, 'orderId' => $orderId, 'route' => $routePath,
                    'back' => '/orders/' . $orderId . '?tab=documents', 'summary' => $moveSummary,
                    // review L5 of 0f3f2b89: the employee sees «المخطط المرفوع», the file name is for the owner / tech roles
                    'docName' => $moveDocName, 'showFileName' => Helpers::canSeeTech(),
                ], 'orders');
                exit;
            }
            if ($moveChoice === TrenchCalcEngine::MOVE_ADD_ROUTE && $moveNote === '') {
                Security::flash('error', TrenchCalcEngine::MOVE_NOTE_REQUIRED);
                Helpers::redirect('/orders/' . $orderId . '?tab=documents');
            }
        }
        // spec A15 (incident 19:22): previewed — the change itself is trench rows only (that is what is confirmed);
        // the preview ALSO shows, for display only, what «احسب المقايسة» would do right after the push (projection)
        $pushRun = static function () use ($trenchCalc, $auditLogger, $orderId, $docId, $suggested, $currentUser, $moveChoice, $moveNote, $moveDocName): array {
            // P0-1: plausibility check against the cable pulled; an order with trench rows takes the move only by the
            // user's choice (replace = archive all then insert / a new route with its name), one transaction
            $ext = $trenchCalc->addExtractedRows($orderId, $suggested['rows'], $docId, $moveChoice !== '' ? $moveChoice : null, $moveNote,
                (int)$currentUser['id'], $moveDocName, (string)($currentUser['name'] ?? ''));
            if ($ext['refused'] !== null) { // detailed drawing segments / approved order / no route name: nothing written
                throw new \DomainException($ext['refused'], 409); // 409 = a reasoned refusal, shown as info (not an error)
            }
            if ($ext['needs_choice'] !== null) { // the order got trench rows meanwhile: nothing written, choose again
                throw new \DomainException('جدول الحفر اتغيّر. انقل تاني واختار «استبدال» أو «إضافة مسار جديد».', 409);
            }
            $auditLogger->log($orderId, 'ocr.pushed_to_trench', $currentUser['id'], Auth::role(), ['existing_m' => $ext['existing_m']],
                ['doc_id' => $docId, 'existing_m' => $ext['existing_m'], 'new_m' => $ext['new_m'], 'choice' => $ext['choice'], 'route_note' => $moveNote !== '' ? $moveNote : null,
                    'archived_rows' => $ext['archived'], 'rows' => $ext['added'], 'duplicates_skipped' => $ext['duplicates'], 'rejected_lengths' => $ext['implausible'], 'sp_count' => $suggested['sp_count']],
                $ext['choice'] === TrenchCalcEngine::MOVE_REPLACE ? 'نقل أطوال الكروكي لجدول الحفر — استبدال الأطوال الموجودة'
                    : ($ext['choice'] === TrenchCalcEngine::MOVE_ADD_ROUTE ? 'نقل أطوال الكروكي لجدول الحفر — مسار جديد: ' . $moveNote : 'نقل أطوال ورموز الكروكي (9X/6X وعرض المصان) إلى جدول الحفريات'));
            return $ext;
        };
        $noopMsg = static function ($ext) use ($orderId): void {
            $dup = is_array($ext) ? (int)$ext['duplicates'] : 0;
            $rej = is_array($ext) ? (array)$ext['implausible'] : [];
            Security::flash($rej !== [] ? 'error' : 'info', ($dup > 0 || $rej !== [] ? 'لم يُضف أي صف جديد.' : 'لم تُوجد أطوال حفريات كروكي (AS/NG/T/CP) لنقلها.')
                . ($dup > 0 ? " · تم تجاهل {$dup} صف موجود مسبقاً (منع التكرار)" : '')
                . ($rej !== [] ? ' · ⚠ أطوال مرفوضة لأنها أطول من الكابل المسحوب — راجعها من المستند وأدخلها يدوياً: ' . implode('، ', $rej) : ''));
            Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
        };
        try {
            $ext = $guardedBoqAction('ocr-to-trench', $orderId, '/orders/' . $orderId . '?tab=documents', $pushRun, [
                'lock_message' => 'النسخة معتمدة ومقفلة.',
                'on_noop'      => $noopMsg,
                'projection'   => static fn() => $trenchCalc->calculateAndSyncBoq($orderId, $currentUser['id']),
            ]);
        } catch (\DomainException $e) {
            Security::flash($e->getCode() === 409 ? 'info' : 'error', $e->getMessage());
            Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
        }
        $addedRows = $ext['added'];
        $skippedDup = $ext['duplicates'];
        $rejectedLen = $ext['implausible'];
        $archivedRows = (int)($ext['archived'] ?? 0);
    }

    $extraMsg = ($archivedRows > 0 ? " · اتأرشف {$archivedRows} صف قديم (استبدال)" : '') . ($skippedDup > 0 ? " · تم تجاهل {$skippedDup} صف موجود مسبقاً (منع التكرار)" : '')
        . ($rejectedLen !== [] ? ' · ⚠ أطوال مرفوضة لأنها أطول من الكابل المسحوب — راجعها من المستند وأدخلها يدوياً: ' . implode('، ', $rejectedLen) : '');
    Security::flash($addedRows > 0 ? 'success' : ($rejectedLen !== [] ? 'error' : 'info'), ($addedRows > 0 ? "تم نقل {$addedRows} صف حفرية من الكروكي إلى جدول «حساب الكميات». راجع عدد الكابلات واضغط «احسب المقايسة بقواعد العقد»." : ($skippedDup > 0 || $rejectedLen !== [] ? 'لم يُضف أي صف جديد.' : 'لم تُوجد أطوال حفريات كروكي (AS/NG/T/CP) لنقلها.')) . $extraMsg);
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities&edit=1#rn061-excavation-table');
}

// Batch 30: the kind of one section of a split bundle, picked by the employee («حدّد النوع»), and «أعد التقسيم» of a bundle
// from its existing reading (IntakeService::changeSectionKind / resplit; both write audit_events)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/(kind|resplit)$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');
    $kindOrder = $woRepo->findById($orderId);
    if ($kindOrder === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$kindOrder['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=documents');
    }
    try {
        $kindRes = $m[3] === 'kind'
            ? $intakeSvc->changeSectionKind($orderId, $docId, trim((string)($_POST['doc_type'] ?? '')), (int)$currentUser['id'], Auth::role())
            : $intakeSvc->resplit($orderId, $docId, (int)$currentUser['id'], Auth::role());
        if ($kindRes['ok']) {
            $rulesEngine->evaluate($orderId);
        }
        Security::flash($kindRes['ok'] ? 'success' : 'error', (string)$kindRes['message']
            . (!$kindRes['ok'] && ($kindRes['tech'] ?? '') !== '' && Helpers::canSeeTech() ? ' (' . $kindRes['tech'] . ')' : ''));
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/documents/' . $m[3]);
    } catch (Throwable $e) {
        error_log('[MI PRO] /orders/' . $orderId . '/documents/' . $docId . '/' . $m[3] . ': ' . get_class($e) . ': ' . $e->getMessage());
        // review L3: the employee reads a plain sentence; the raw text only for whoever sees the technical details
        Security::flash('error', 'ما اتنفذش: ' . Helpers::userText($e->getMessage(), 'حصل خطأ، والتفاصيل في سجل النظام.'));
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=documents');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/documents/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $docId = (int)$m[2];
    $requirePostCsrf('/orders/' . $orderId . '?tab=documents');

    $docBefore = $docRepo->findById($orderId, $docId);
    $delReason = trim((string)($_POST['delete_reason'] ?? 'حذف ناعم من تبويب المستندات'));
    $docRepo->delete($orderId, $docId, (int)$currentUser['id'], $delReason, Auth::role());
    $auditLogger->log($orderId, 'document.soft_deleted', (int)$currentUser['id'], Auth::role(), $docBefore, ['deleted_at' => date('Y-m-d H:i:s')], $delReason);
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تم أرشفة المستند (حذف ناعم — محفوظ في الأرشيف والعداد يحتسب النشط فقط).');
    Helpers::redirect('/orders/' . $orderId . '?tab=documents');
}

// Task 5: Manual Materials & Qty Calc + Sync to BOQ
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/materials/add$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=materials');

    $code = trim((string)($_POST['material_code'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $unit = trim((string)($_POST['unit'] ?? '')) ?: 'عدد';
    $disbursed = (float)$postNumber('disbursed_qty', 'الكمية المصروفة', '/orders/' . $orderId . '?tab=materials', 0.0);
    $returned = (float)$postNumber('returned_qty', 'الكمية المرتجعة', '/orders/' . $orderId . '?tab=materials', 0.0);
    $cost = (float)$postNumber('unit_cost', 'تكلفة الوحدة', '/orders/' . $orderId . '?tab=materials', 0.0);
    $notes = trim((string)($_POST['notes'] ?? ''));

    if ($code === '' || $desc === '') {
        Security::flash('error', 'رقم المادة والوصف حقول مطلوبة.');
        Helpers::redirect('/orders/' . $orderId . '?tab=materials');
    }

    $excelParser->addManualMaterial($orderId, $code, $desc, $unit, $disbursed, $returned, $cost, $notes);
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تمت إضافة المادة إلى جدول صرفية SAP.');
    Helpers::redirect('/orders/' . $orderId . '?tab=materials');
}

// Review of track-ui M12 (batch 2): «حذف» a material = ARCHIVE with a reason (orders.edit, approved order locked inside
// the transaction, audit data.row_archived) — same path as the trench / BOQ rows ($archiveRowFromUi). No raw DELETE.
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/materials/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=materials');
    try {
        $archived = $archiveRowFromUi('wo_materials', $orderId, (int)$m[2], $uiDeleteReason(), TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/materials/delete', 'ما اتأرشفتش المادة: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=materials');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=materials');
    }
    if ($archived === null) {
        Security::flash('error', 'المادة مش موجودة على الأمر ده (ممكن تكون اتأرشفت قبل كده).');
        Helpers::redirect('/orders/' . $orderId . '?tab=materials');
    }
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'اتأرشفت المادة (مش اتمسحت نهائياً).');
    Helpers::redirect('/orders/' . $orderId . '?tab=materials');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/quantities/add$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }

    $code = trim((string)($_POST['item_code'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $unit = trim((string)($_POST['unit'] ?? '')) ?: 'م.ط';
    $sketchQty = (float)$postNumber('sketch_qty', 'كمية الكروكي', '/orders/' . $orderId . '?tab=quantities', 0.0);
    $calcQty = (float)$postNumber('calc_qty', 'الكمية المحسوبة', '/orders/' . $orderId . '?tab=quantities', 0.0);
    $notes = trim((string)($_POST['notes'] ?? ''));

    if ($code === '') {
        Security::flash('error', 'رقم البند مطلوب.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }

    if ($desc === '') {
        $cat = $catalogRepo->findByCode($code);
        $desc = $cat !== null ? (string)$cat['description'] : $code;
        if ($cat !== null) {
            $unit = (string)$cat['unit'];
        }
    }

    $excelParser->addManualQtyRow($orderId, $code, $desc, $unit, $sketchQty, $calcQty, $notes);
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'تمت إضافة سطر حساب الكميات.');
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
}

// Review of track-ui M12 (batch 2): «حذف» a quantity-calc row = ARCHIVE with a reason (same as materials above).
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/quantities/([0-9]+)/delete$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    try {
        $archived = $archiveRowFromUi('wo_qty_calc_rows', $orderId, (int)$m[2], $uiDeleteReason(), TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/quantities/delete', 'ما اتأرشفش السطر: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    } catch (\RuntimeException $e) {
        Security::flash('error', $e->getMessage());
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    if ($archived === null) {
        Security::flash('error', 'السطر مش موجود على الأمر ده (ممكن يكون اتأرشف قبل كده).');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $rulesEngine->evaluate($orderId);
    Security::flash('success', 'اتأرشف السطر من حساب الكميات (مش اتمسح نهائياً).');
    Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
}

if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/quantities/sync-boq$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order !== null && (string)$order['status'] === 'approved') {
        Security::flash('error', TrenchCalcEngine::APPROVED_LOCK_MESSAGE);
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }

    try {
        $res = $guardedBoqAction('quantities.sync-boq', $orderId, '/orders/' . $orderId . '?tab=quantities',
            static fn() => $excelParser->syncQtyCalcToBoq($orderId, $currentUser['id']),
            ['on_noop' => static function ($r) use ($orderId): void {
                Security::flash('info', is_array($r) && empty($r['unchanged']) && (int)($r['added'] ?? 0) === 0
                    ? 'لا توجد سطور بكميات موجبة لترحيلها إلى بيان الأعمال.'
                    : 'بنود نموذج حساب الكميات المرحّلة هي هي من غير تغيير (ما اتأرشفش ولا اتضاف أي بند).');
                Helpers::redirect('/orders/' . $orderId . '?tab=boq');
            }]);
    } catch (PDOException $e) {
        $flashDbError($e, 'orders/quantities/sync-boq', 'ما اترحّلش نموذج حساب الكميات: ');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    } catch (\RuntimeException | \InvalidArgumentException $e) { // batch 25 review M-1: a refused line too — a message, never a 500
        Security::flash('error', $e->getMessage() . ' — ما اترحّلش نموذج حساب الكميات (ما اتغيرش أي بند).');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    $rulesEngine->evaluate($orderId);
    // batch 25 review M-1: the sheet's 306010006 rows were kept for comparison only (out of the totals) — said here
    $millCmp = array_values(array_filter((array)($res['comparison_only'] ?? []), static fn(array $c): bool => ($c['reason'] ?? '') === \MiPro\BoqRepository::MILLING_COMPARISON_ONLY));
    if ($millCmp !== []) {
        Security::flash('warning', 'سطر ' . implode('، ', array_unique(array_column($millCmp, 'item_code'))) . ' في نموذج الكميات اتسجل برّه الإجمالي — '
            . \MiPro\BoqRepository::MILLING_COMPARISON_ONLY . '.');
    }

    $labCmp = array_values(array_filter((array)($res['comparison_only'] ?? []),
        static fn(array $c): bool => in_array((string)($c['item_code'] ?? ''), \MiPro\PricingService::LAB_CERTIFICATE_CODES, true)));
    if ($labCmp !== []) {
        Security::flash('warning', implode(' · ', array_unique(array_map(static fn(array $c): string => 'سطر ' . $c['item_code'] . ' في نموذج الكميات: '
            . ($c['reason'] ?? ''), $labCmp))));
    }

    if (!empty($res['unchanged'])) {
        Security::flash('info', 'بنود نموذج حساب الكميات المرحّلة هي هي من غير تغيير (ما اتأرشفش ولا اتضاف أي بند).');
    } elseif ($res['added'] === 0) {
        Security::flash('info', 'لا توجد سطور بكميات موجبة لترحيلها إلى بيان الأعمال.');
    } else {
        $msg = "تم ترحيل {$res['added']} بند إلى بيان الأعمال وتسعيرها من كتالوج العقد الموحد.";
        if ($res['unmatched'] > 0) {
            $msg .= " (منها {$res['unmatched']} بند غير مسجل في الكتالوج ويحتاج تسعيراً يدوياً).";
        }
        Security::flash('success', $msg);
    }
    Helpers::redirect('/orders/' . $orderId . '?tab=boq');
}

// Task 6: Re-run Rules Engine
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/review/run$#', $routePath, $m)) {
    Auth::requirePermission('orders.verify'); // review of batch 2: not login only (Auth::PERMISSIONS)
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=review');

    $eval = $rulesEngine->evaluate($orderId);
    Security::flash('success', "تم إعادة فحص قواعد العقد الموحد بنجاح — نسبة الجاهزية: {$eval['score']}%.");
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Task 7: Delegated Order Export Controller (/xlsx, /full-pack, /print, /form155, /certificate)
if (\MiPro\Http\OrderExportController::handle($routePath, $method, $woRepo, $boqRepo, $excelParser, $rulesEngine, $docRepo, $lifecycleRp, $trenchCalc, $sendXlsxDownload, $frameChecks, $sapRepo, $siteQService, new \MiPro\MaterialLinkRepository($pdo))) {
    exit;
}

// One-Click Smart Scenario Preset Builder (POST /orders/{id}/scenario/apply)
if ($method === 'POST' && preg_match('#^/orders/([0-9]+)/scenario/apply$#', $routePath, $m)) {
    Auth::requirePermission('orders.edit');
    $orderId = (int)$m[1];
    $requirePostCsrf('/orders/' . $orderId . '?tab=quantities');
    $order = $woRepo->findById($orderId);
    if ($order === null) {
        Helpers::redirect('/orders');
    }
    if ((string)$order['status'] === 'approved') {
        Security::flash('error', 'النسخة معتمدة ومقفلة. افتح إصداراً جديداً أولاً.');
        Helpers::redirect('/orders/' . $orderId . '?tab=quantities');
    }
    // ق-ز: an alias of the scenario half of «جهّز المقايسة» (old links / forms keep working; the page posts /auto-prepare)
    $res = $scenarioBuild($orderId, $order, '/orders/' . $orderId . '?tab=quantities');
    Security::flash(
        'success',
        "تم بناء المقايسة تلقائياً بقالب السيناريو الذكي: {$res['trench_items']} بنود حفريات وإعادة + {$res['work_items']} بنود كابلات واختبارات ومختبر — راجعها وأكّدها من المراجعة السريعة."
    );
    Helpers::redirect('/orders/' . $orderId . '?tab=review');
}

// Order Detail Page (GET /orders/{id})
if ($method === 'GET' && preg_match('#^/orders/([0-9]+)$#', $routePath, $m)) {
    $orderId = (int)$m[1];
    $order = $woRepo->findById($orderId);

    if ($order === null) {
        http_response_code(404);
        Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
        exit;
    }

    // order wizard (owner 2026-12-10): «compare» = «المطابقة الثلاثية» sub-tab of step 2 (the drawing ↔ BOQ panels that
    // were under the excavation frame); every old ?tab= value still opens the same content
    $allowedTabs = ['review', 'documents', 'quantities', 'compare', 'boq', 'materials', 'form155', 'log'];
    $activeTab = trim((string)($_GET['tab'] ?? 'review'));
    // owner 2026-12-08: «شهادة المقايسة» is part of «المقايسة» now — an old ?tab=certificate link opens the BOQ tab
    if ($activeTab === 'certificate') {
        $activeTab = 'boq';
    }
    if (!in_array($activeTab, $allowedTabs, true)) {
        $activeTab = 'review';
    }

    $boqItems      = $boqRepo->listByOrder($orderId);
    // RN-044 / RN-045 (D-13): identical copies (same SHA-256) hidden at display time — nothing deleted
    $docView       = $docRepo->withoutIdenticalCopies($docRepo->listByOrder($orderId));
    $documents     = $docView['documents'];
    $hiddenDocCopies = $docView['hidden'];
    $materials     = $excelParser->listMaterials($orderId);
    $sapMatched    = $sapRepo->listByWoNumber((string)$order['wo_number']);
    $qtyRows       = $excelParser->listQtyCalcRows($orderId);
    $trenchRows    = $trenchCalc->listTrenchRows($orderId);
    $detailedSegments = $trenchCalc->detailedSegmentCount($orderId); // one rule with the server-side refusal of the sketch push
    $calcTrenchRows = TrenchCalcEngine::calcRows($trenchRows); // migration 015: the rows that count in the quantities
    $siteAnswers   = $trenchCalc->getSiteAnswers($orderId);
    $warnings      = $rulesEngine->listWarnings($orderId);
    $decisions     = $trenchCalc->listDecisions($orderId);
    $ocrResults    = $ocrService->listByOrder($orderId);
    $versions      = $trenchCalc->listVersions($orderId);
    $drawingCounts = $trenchCalc->getDrawingCounts($orderId);
    $contracts     = $woRepo->listContracts();
    $logs          = $woRepo->getStatusLog($orderId);
    $auditEvents   = $auditLogger->listByOrder($orderId);
    $lifecycle     = $lifecycleRp->findByOrder($orderId);
    $finSummary    = CalculationEngine::summarizeBoq(
        $boqItems,
        (float)($order['vat_rate'] ?? CalculationEngine::DEFAULT_VAT_RATE),
        (float)($order['deduction_amount'] ?? 0.0)
    );
    $nextStep      = CalculationEngine::recommendNextStep(
        $order,
        $documents,
        $boqItems,
        $warnings,
        $lifecycle,
        count($siteAnswers),
        count(TrenchCalcEngine::siteQuestions())
    );
    $workflowSteps = BoqPreparationService::buildWorkflowStepper(
        $order,
        $documents,
        $trenchRows,
        $qtyRows,
        $boqItems,
        $warnings,
        $lifecycle
    );
    $discrepancies         = BoqPreparationService::detectDiscrepancies($qtyRows, $boqItems);
    // a line removed from this order is not offered again (BoqRepository::rejectedSuggestionCodes)
    [$smartSuggestions]    = BoqPreparationService::withoutRejected(
        $smartEngine->buildSuggestions($order, $boqItems, $materials, $sapMatched, $calcTrenchRows, $ocrResults),
        $boqRepo->rejectedSuggestionCodes($orderId)
    );
    // ROADMAP 3.0B / RN-011: item → material with three levels (جاهز / بضغطة / سؤال) from material_item_links + the code map
    $reverseMatSuggestions = SmartSuggestionEngine::buildReverseMaterialSuggestions($boqItems, array_merge($materials, $sapMatched),
        new \MiPro\MaterialLinkRepository($pdo), (int)($order['price_year'] ?? 2026), (string)($order['wo_type'] ?? ''));
    $returnMatSuggestions  = SmartSuggestionEngine::buildReturnMaterialSuggestions($boqItems, array_merge($materials, $sapMatched));
    $siteQuestionsCatalog  = $siteQService->listForOrder($order, $boqItems, array_merge($materials, $sapMatched), $calcTrenchRows, $ocrResults, $qtyRows, $drawingCounts);
    $pendingProposals      = $ruleRegistry->listPendingProposalsForOrder($orderId);
    // 1.11: LV allowance by the owner's rule (5 m per joint), not chosen per order
    $cableAllowances       = SmartSuggestionEngine::computeCableAllowances($boqItems, $ocrResults, SmartSuggestionEngine::LV_ALLOWANCE_PER_JOINT_M);
    $olapJob               = $woRepo->findOlapJob($order);
    // owner 2026-12-09: «الموقف الرسمي (SEC / أولاب)» — status, certificate amount, dated steps (read only, nothing copied)
    $olapOfficial          = (new \MiPro\OlapRepository($pdo))->forOrder($order);
    $typeScenario          = $woRepo->typeScenario((string)($order['wo_type'] ?? ''));
    $approvalAuthority     = SmartSuggestionEngine::approvalAuthority((float)($order['contractor_total'] ?? 0));
    $catalog               = $catalogRepo->searchFast('', 40);
    $readinessGate         = RulesEngine::buildReadinessGate($order, $documents, $boqItems, $qtyRows, $materials);
    $pre155Audit           = RulesEngine::buildPre155Checklist($order, $documents, $boqItems, $calcTrenchRows, $materials);
    // guide pre-export checks (coordinator 2026-12-10): reject reasons, actual «تم إعداد المقايسة» date, 2026 header review — warnings only
    $preExportChecks       = RulesEngine::buildPreExportChecks($pdo, $order);
    // RN-061 §5 (review H2 / M1): the frame markers come from the service only — templates show them, never compute them
    $frameChecksResult     = $frameChecks->evaluate($orderId);
    // AG-5: §13 reads the same excavation rows and frame state as the excavation tab and the readiness box
    $prePrintChecks        = SubmissionPackDataBuilder::prePrintChecklist($order, $boqItems, array_merge($materials, $sapMatched), $calcTrenchRows, $warnings, $frameChecksResult);
    $packageOrder          = SubmissionPackDataBuilder::packageOrderForType((string)($order['wo_type'] ?? ''));
    // owner 2026-12-08 (task_reader_compare_mode.md step 2): the drawing reader's cache and the drawing vs BOQ comparison —
    // read only (DrawingCompare writes nothing); the quantities tab only shows them
    $drawingReader         = new DrawingReader($docRepo, $rootDir);
    $readerCacheData       = $drawingReader->latest($order);
    $drawingCompareRows    = $readerCacheData !== null ? (new DrawingCompare())->compare($order, $boqItems, $trenchRows, $readerCacheData) : [];
    // RN-038 / V-43: the LV terminations on the drawing's network of ends (the connected ends only) — info, read only
    $networkEndsInfo       = $readerCacheData !== null ? DrawingCompare::networkEnds($order, $readerCacheData, $boqItems) : null;
    // HORUS port P1: the HORUS reader's counts beside the current reader's — show only, nothing written
    $horusLatest           = $readerCacheData !== null ? $drawingReader->latestHorus($order) : null;
    $horusReaderRows       = $readerCacheData !== null ? DrawingCompare::readersSideBySide($order, $readerCacheData, $horusLatest) : [];
    // HORUS port P3: the drawing's summary table against the drawing's own readings (cross-check only, nothing written)
    $horusPrevious         = ($horusLatest['status'] ?? '') === 'done' && is_array($horusLatest['data'] ?? null) ? $drawingReader->previousHorus($order) : null;
    $drawingRevision       = $horusPrevious === null ? null
        : array_diff_key($horusPrevious, ['data' => 1]) + \MiPro\DrawingRevisions::compare($horusPrevious['data'], $horusLatest['data']);
    if ($drawingRevision !== null && ($drawingRevision['registration'] ?? null) !== 'fitted') {
        $drawingRevision = null;   // the two drawings do not align on shared labels: another sheet, not an earlier version of this one
    }
    // HORUS port P6a: the saved feeder routes of this drawing, their linked segments and the reader's runs not saved yet
    $networkFeeders        = null;
    $networkDevices        = null;
    $feederCarry           = null;
    $nfRepo                = null;
    if (($horusLatest['status'] ?? '') === 'done' && is_array($horusLatest['data'] ?? null) && is_array($readerCacheData['network_summary']['runs'] ?? null)) {
        $nfSha = (string)($horusLatest['data']['source_sha'] ?? '');
        $nfRepo = new \MiPro\NetworkRepository($pdo);
    }
    if ($nfRepo !== null && $nfRepo->tableExists()) {
        $nfRoutes = $nfRepo->routes((int)$order['id'], $nfSha);
        $nfLinks = $nfRepo->links(array_column($nfRoutes, 'id'));
        $nfSaved = array_flip(array_map(static fn($k): string => \MiPro\FeederLinks::routeSlot((string)$k), array_column($nfRoutes, 'route_key')));
        $nfNow = [];
        foreach ((array)$readerCacheData['network_summary']['runs'] as $r) {
            if (is_array($r) && trim((string)($r['id'] ?? '')) !== '') {
                $nfNow[\MiPro\FeederLinks::routeKey($r)] = true;
            }
        }
        foreach ($nfRoutes as $i => $r) {   // saved from an older reading of this drawing whose ends read differently now
            $nfCarried = json_decode((string)($r['proposal_json'] ?? ''), true);
            $nfRoutes[$i]['carried_from'] = is_array($nfCarried['carried_from'] ?? null);   // carried from the previous version
            $nfRoutes[$i]['older_reading'] = !$nfRoutes[$i]['carried_from'] && !isset($nfNow[(string)$r['route_key']]);
        }
        // review M2 (carry-over): a carried route has no reader run of its own; the run of the same feeder on this version
        // (same page and ends) is not offered again beside it — one run per carried route
        $nfCarriedEnds = [];
        foreach ($nfRoutes as $r) {
            if ($r['carried_from']) {
                $nfK = (int)$r['page'] . '|' . trim((string)$r['from_equipment']) . '|' . trim((string)$r['to_equipment']);
                $nfCarriedEnds[$nfK] = ($nfCarriedEnds[$nfK] ?? 0) + 1;
            }
        }
        $networkFeeders = \MiPro\FeederLinks::feeders($nfRoutes, $nfLinks, (array)($horusLatest['data']['extraction']['observations'] ?? [])) + [
            'proposed' => array_values(array_filter(array_map(static fn($r) => is_array($r) && trim((string)($r['id'] ?? '')) !== ''
                ? $r + ['route_key' => \MiPro\FeederLinks::routeKey($r)] : null, (array)$readerCacheData['network_summary']['runs']),
                static function ($r) use ($nfSaved, &$nfCarriedEnds): bool {
                    if (!is_array($r) || isset($nfSaved[\MiPro\FeederLinks::routeSlot($r['route_key'])])) {
                        return false;
                    }
                    $k = max(1, (int)($r['page'] ?? 1)) . '|' . \MiPro\FeederLinks::endName($r, 'from') . '|' . \MiPro\FeederLinks::endName($r, 'to');
                    if (($nfCarriedEnds[$k] ?? 0) > 0) {
                        $nfCarriedEnds[$k]--;
                        return false;
                    }
                    return true;
                })),
            'links' => $nfLinks, 'routes' => $nfRoutes];
        // HORUS port P6b: the drawing's devices, ports and connections of the saved routes (display / review only)
        $nfTopo = new \MiPro\EquipmentTopology($pdo);
        if ($nfTopo->tableExists()) {
            $networkDevices = $nfTopo->model((int)$order['id'], $nfSha, $nfRoutes,
                \MiPro\EquipmentTopology::readings((array)($horusLatest['data']['extraction']['observations'] ?? [])));
        }
        // HORUS port P8 carry-over: the previous version's routes that can move onto this one (plan only; a button carries it)
        if ($drawingRevision !== null && $horusPrevious !== null) {
            $feederCarry = (new \MiPro\FeederCarryOver($pdo, $nfRepo))->plan((int)$order['id'], $horusPrevious['data'], $horusLatest['data'], $drawingRevision);
            $feederCarry = $feederCarry['feeders'] === [] ? null : $feederCarry + ['fingerprint' => \MiPro\FeederCarryOver::fingerprint($feederCarry)];
        }
    }
    $asphaltRuns           = \MiPro\AsphaltRuns::forResult(($horusLatest['status'] ?? '') === 'done' && is_array($horusLatest['data'] ?? null) ? $horusLatest['data'] : null);
    $summaryTableCheck     = \MiPro\DrawingSummaryCheck::check(($horusLatest['status'] ?? '') === 'done' && is_array($horusLatest['data'] ?? null) ? $horusLatest['data'] : null);

    // order wizard (2026-12-10): a heavy fold of a sub-tab is served on its own, read only, when its drawer opens —
    // GET /orders/{id}?tab=quantities&part=reader → the same data, the same template part, no layout
    $orderPart = $activeTab === 'quantities' && (string)($_GET['part'] ?? '') === 'reader' ? 'reader' : '';
    $renderOrder = $orderPart === '' ? $renderPage : static function (string $tpl, array $data) use ($orderPart): void {
        Helpers::render('orders/part', $data + ['orderPart' => $orderPart], false);
    };
    $renderOrder('orders/show', [
        'pageTitle'             => 'أمر عمل #' . $order['wo_number'],
        'order'                 => $order,
        'boqItems'              => $boqItems,
        'documents'             => $documents,
        'hiddenDocCopies'       => $hiddenDocCopies,
        'resplitDocIds'         => $activeTab === 'documents' ? $intakeSvc->resplitCandidates($orderId) : [], // batch 30: «أعد التقسيم»
        // owner 2026-12-09: «الكمية المنفذة» of each material = its surveyed BOQ quantity through the material keys (one source)
        'materials'             => SmartSuggestionEngine::withMaterialExec($materials, $boqItems, (string)($order['wo_type'] ?? ''), new \MiPro\MaterialLinkRepository($pdo), (int)($order['price_year'] ?? 2026)),
        'sapMatched'            => SmartSuggestionEngine::withMaterialExec($sapMatched, $boqItems, (string)($order['wo_type'] ?? ''), new \MiPro\MaterialLinkRepository($pdo), (int)($order['price_year'] ?? 2026)),
        'qtyRows'               => $qtyRows,
        'trenchRows'            => $trenchRows,
        'trenchEdited'          => $trenchCalc->userEditedFields($orderId),
        'trenchPaverChecks'     => $trenchCalc->paverLayerChecks($orderId), // batch 35 review: paver kept after «مصان» → «رئيسي / فرعي»
        'trenchCurbs'           => $trenchCalc->hasCurbsColumn(), // migration 045: the frame's «بردورات» cell
        'trenchBoxes'           => $trenchCalc->listTrenchBoxes($orderId), // b21: the joint boxes «مربع اللحام» (migration 074)
        'siteAnswers'           => $siteAnswers,
        'siteQuestionsCatalog'  => $siteQuestionsCatalog,
        'pendingProposals'      => $pendingProposals,
        'warnings'              => $warnings,
        'decisions'             => $decisions,
        'ocrResults'            => $ocrResults,
        // batch 36: the «راجع» surfaces of the scanned sketches still waiting for the employee's choice (quantities tab)
        'surfaceChoices'        => $activeTab === 'quantities' && !$trenchCalc->isApprovedOrDelivered($orderId) && $trenchCalc->detailedSegmentCount($orderId) === 0 ? OcrService::surfaceChoiceList($ocrResults, $trenchCalc->surfaceChoices($orderId), $readerCacheData) : [],
        'versions'              => $versions,
        'drawingCounts'         => $drawingCounts,
        'contracts'             => $contracts,
        'logs'                  => $logs,
        'auditEvents'           => $auditEvents,
        'lifecycle'             => $lifecycle,
        'finSummary'            => $finSummary,
        'nextStep'              => $nextStep,
        'workflowSteps'         => $workflowSteps,
        'discrepancies'         => $discrepancies,
        'smartSuggestions'      => $smartSuggestions,
        'reverseMatSuggestions' => $reverseMatSuggestions,
        'returnMatSuggestions'  => $returnMatSuggestions,
        'cableAllowances'       => $cableAllowances,
        'approvalAuthority'     => $approvalAuthority,
        'catalog'               => $catalog,
        'readinessGate'         => $readinessGate,
        'pre155Audit'           => $pre155Audit,
        'preExportChecks'       => $preExportChecks,
        'prePrintChecks'        => $prePrintChecks,
        'packageOrder'          => $packageOrder,
        'frameChecks'           => $frameChecksResult,
        'rn061Markers'          => OrderFrameChecks::templateMarkers($frameChecksResult),
        'readerCacheData'       => $readerCacheData,
        'drawingCompareRows'    => $drawingCompareRows,
        'networkEndsInfo'       => $networkEndsInfo,
        'horusReaderRows'       => $horusReaderRows,
        'summaryTableCheck'     => $summaryTableCheck,
        'asphaltRuns'           => $asphaltRuns,
        'networkFeeders'        => $networkFeeders,
        'networkDevices'        => $networkDevices,
        'feederCarry'           => $feederCarry,
        'drawingRevision'       => $drawingRevision,
        'drawingSceneReady'     => ($horusLatest['status'] ?? '') === 'done',
        'olapJob'               => $olapJob,
        'olapOfficial'          => $olapOfficial,
        'typeScenario'          => $typeScenario,
        'buildScenarioMode'     => $documents === [] && !$woRepo->hasEnteredBuildInputs($orderId),
        'autoSourceIds'         => $boqRepo->autoSourceConfirmedIds($orderId), // batch 29 review M3: «رجّع غير مؤكد»
        'activeTab'             => $activeTab,
        // read-only GET flag: the excavation frame opens as the editable grid (trench_frame_edit) only on «✎ تعديل»
        'trenchEditMode'        => $activeTab === 'quantities' && (string)($_GET['edit'] ?? '') === '1',
    ], 'orders');
    exit;
}

// Fallback 404
http_response_code(404);
Helpers::render('errors/404', ['pageTitle' => 'الصفحة غير موجودة']);
