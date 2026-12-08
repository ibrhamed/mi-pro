<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var string $pageTitle */
/** @var string|null $error */
/** @var string $oldUsername */
/** @var array<int, array{type:string,message:string}> $flashes */
/** @var bool $ownerQuickLogin */
$ownerQuickLogin = (bool)($ownerQuickLogin ?? false);
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
<link rel="icon" type="image/svg+xml" href="<?= Security::e(Helpers::asset('svg/app-icon.svg')) ?>">
<style>
:root{
  color-scheme:dark;
  --bg:#071321;--bg-2:#0b1a2b;--surface:rgba(19,34,51,.88);--surface-2:#13243a;
  --line:rgba(194,208,219,.16);--line-strong:rgba(207,177,106,.34);
  --gold:#d5b260;--gold-2:#ecd38f;--gold-deep:#92733b;
  --ink:#f3f5f6;--muted:#a9b5c0;--soft:#788b9c;--green:#72c9a4;--amber:#f0c56e;--red:#e89083;
  --shadow:0 28px 80px rgba(0,0,0,.42);--radius:18px;
  font-family:"Segoe UI",Tahoma,Arial,sans-serif;
}
*{box-sizing:border-box}
html,body{margin:0;min-height:100%;background:var(--bg);color:var(--ink)}
body{min-height:100vh;background:radial-gradient(ellipse at 50% 42%,#152b40 0,#0b1a2b 37%,#06111e 78%);overflow-x:hidden}
button,input,select{font:inherit}
button{cursor:pointer}
.bg-lines{position:fixed;inset:0;pointer-events:none;opacity:.34;overflow:hidden}
.bg-lines svg{width:100%;height:100%;min-height:700px}
.bg-lines path{fill:none;stroke:#b69a62;stroke-width:1;opacity:.48}
.bg-lines .blue{stroke:#446078;opacity:.35}
.grain{position:fixed;inset:0;pointer-events:none;opacity:.12;background-image:url("data:image/svg+xml,%3Csvg viewBox='0 0 180 180' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='3' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='.2'/%3E%3C/svg%3E")}
.view{position:relative;z-index:1;min-height:100vh}
.brand{display:flex;align-items:center;gap:12px}
.brand-mark{width:56px;height:56px;border:1px solid var(--line-strong);border-radius:17px;display:grid;place-items:center;background:linear-gradient(145deg,rgba(213,178,96,.16),rgba(213,178,96,.035));box-shadow:inset 0 0 20px rgba(213,178,96,.08)}
.brand-mark svg{width:34px;height:34px}
.brand-name{font-size:17px;font-weight:800;letter-spacing:.13em;color:var(--gold-2)}
.brand-caption{font-size:12px;color:var(--muted);margin-top:3px}
.login-view{display:grid;place-items:center;padding:30px 18px}
.login-wrap{width:min(100%,430px);position:relative}
.login-brand{justify-content:center;margin-bottom:22px;text-align:center}
.login-card{padding:30px 30px 25px;border:1px solid rgba(207,220,228,.25);border-radius:21px;background:linear-gradient(145deg,rgba(80,97,112,.34),rgba(17,31,47,.91) 52%,rgba(11,25,40,.95));backdrop-filter:blur(22px);box-shadow:var(--shadow),inset 0 1px 0 rgba(255,255,255,.14);position:relative;overflow:hidden}
.login-card:before{content:"";position:absolute;inset:0 14% auto;height:1px;background:linear-gradient(90deg,transparent,var(--gold),transparent);opacity:.7}
.login-card h1{margin:0 0 7px;text-align:center;font-size:25px;font-weight:700;letter-spacing:-.03em}
.login-card .lead{text-align:center;color:var(--muted);font-size:14px;margin:0 0 22px}
.auth-alert{padding:11px 14px;border-radius:10px;font-size:13px;margin:0 0 16px;border:1px solid transparent;line-height:1.55}
.auth-alert--error{background:rgba(232,144,131,.12);border-color:rgba(232,144,131,.35);color:#fecaca}
.auth-alert--success{background:rgba(114,201,164,.12);border-color:rgba(114,201,164,.35);color:#bbf7d0}
.auth-alert--info{background:rgba(213,178,96,.12);border-color:rgba(213,178,96,.35);color:var(--gold-2)}
.form-field{margin:0 0 13px;position:relative}
.form-field label{display:block;font-size:12px;color:#c6d0d8;margin:0 0 7px}
.field-shell{display:flex;align-items:center;gap:10px;border:1px solid rgba(183,200,212,.25);border-radius:10px;background:rgba(7,17,29,.39);padding:0 12px;transition:.2s}
.field-shell:focus-within{border-color:var(--gold);box-shadow:0 0 0 3px rgba(213,178,96,.12)}
.field-icon{width:17px;height:17px;color:#c2ad7a;flex:none}
.field-shell input,.field-shell select{width:100%;height:44px;border:0;outline:0;color:var(--ink);background:transparent;font-size:14px}
.field-shell input::placeholder{color:#8798a6}
.field-shell select{appearance:none;color:#bdc8d0}
.field-shell select option{background:#112238;color:#fff}
.gold-button{width:100%;height:47px;margin-top:6px;border:1px solid #e9ce87;border-radius:10px;background:linear-gradient(105deg,#c6a04e,#e0c272 52%,#c49b47);color:#15202a;font-weight:800;font-size:15px;box-shadow:0 8px 22px rgba(189,151,67,.18);transition:transform .18s,filter .18s}
.gold-button:hover{filter:brightness(1.07);transform:translateY(-1px)}
.quick-divider{display:flex;align-items:center;gap:10px;margin:16px 0 12px;color:var(--soft);font-size:11px}
.quick-divider:before,.quick-divider:after{content:"";flex:1;height:1px;background:var(--line)}
.quick-owner-btn{width:100%;height:43px;border:1px solid var(--line-strong);border-radius:10px;background:linear-gradient(145deg,rgba(213,178,96,.13),rgba(11,26,43,.65));color:var(--gold-2);font-weight:700;font-size:13.5px;display:flex;align-items:center;justify-content:center;gap:8px;transition:.18s}
.quick-owner-btn:hover{background:rgba(213,178,96,.2);border-color:var(--gold);transform:translateY(-1px)}
.login-foot{display:flex;justify-content:center;align-items:center;gap:8px;color:var(--soft);font-size:11px;margin-top:18px}
.login-foot span{width:4px;height:4px;background:var(--gold);border-radius:50%}
@media(max-width:430px){.login-card{padding:25px 20px}.login-card h1{font-size:22px}}
</style>
</head>
<body>
<?= Helpers::envBanner() ?>
<div class="bg-lines" aria-hidden="true">
<svg viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice"><g>
<path d="M720 125 995 400 720 675 445 400 720 125Z"/><path d="M720 157 963 400 720 643 477 400 720 157Z"/><path d="M720 190 930 400 720 610 510 400 720 190Z"/>
<path class="blue" d="M0 0 270 270V630L0 900M1440 0 1170 270V630l270 270M0 95l220 220v270L0 805M1440 95l-220 220v270l220 220"/>
<path d="M0 752h260l90-90V520l150-150M1440 148h-260l-90 90v142l-150 150"/>
</g></svg>
</div>
<div class="grain"></div>
<main class="view login-view">
  <div class="login-wrap">
    <div class="brand login-brand">
      <div class="brand-mark" aria-hidden="true"><svg viewBox="0 0 40 40" fill="none"><path d="M20 5c-5 1-9 6-9 13 0 7 4 12 9 16 5-4 9-9 9-16 0-7-4-12-9-13Z" stroke="#e3c56f" stroke-width="1.6"/><path d="M13 18c3-3 7-3 10-1 2 2 4 3 7 3M13 22c4 0 7 2 9 5M12 27l-5 5m10-3-3 5m9-5 2 5m-1-12 7 3" stroke="#e3c56f" stroke-width="1.5" stroke-linecap="round"/><circle cx="24" cy="14" r="1.2" fill="#f4dda0"/></svg></div>
      <div>
        <div class="brand-name"><?= Security::e(Helpers::appName()) ?></div>
        <div class="brand-caption"><?= Security::e(Helpers::appSubtitle()) ?></div>
      </div>
    </div>

    <section class="login-card" aria-label="تسجيل الدخول">
      <h1>مرحبًا بك في <?= Security::e(Helpers::appName()) ?></h1>
      <p class="lead">مساحة عملك لإدارة أوامر العمل والمقايسات</p>

      <?php foreach ($flashes as $flash): ?>
        <?php
        $cls = match ($flash['type'] ?? 'info') {
            'success' => 'auth-alert--success',
            'error'   => 'auth-alert--error',
            default   => 'auth-alert--info',
        };
        ?>
        <div class="auth-alert <?= $cls ?>" role="alert"><?= Security::e((string)$flash['message']) ?></div>
      <?php endforeach; ?>

      <?php if ($error !== null): ?>
        <div class="auth-alert auth-alert--error" role="alert"><?= Security::e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= Security::e(Helpers::url('/login')) ?>" novalidate>
        <?= Security::csrfField() ?>
        <div class="form-field">
          <label for="username">اسم المستخدم</label>
          <div class="field-shell">
            <svg class="field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4 3.4-6 8-6s7.2 2 8 6"/></svg>
            <input id="username" name="username" value="<?= Security::e($oldUsername) ?>" autocomplete="username" dir="ltr" placeholder="أدخل اسم المستخدم" required autofocus>
          </div>
        </div>
        <div class="form-field">
          <label for="password">كلمة المرور</label>
          <div class="field-shell">
            <svg class="field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 4v3"/></svg>
            <input id="password" name="password" type="password" autocomplete="current-password" dir="ltr" placeholder="أدخل كلمة المرور" required>
          </div>
        </div>
        <div class="form-field">
          <label for="contractor">جهة العمل</label>
          <div class="field-shell">
            <svg class="field-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h1m4 0h1m-6 4h1m4 0h1m-5 7v-4h4v4"/></svg>
            <select id="contractor" name="contractor">
              <option value="alsahly" selected>مؤسسة السهلي للمقاولات</option>
            </select>
          </div>
        </div>
        <button class="gold-button" type="submit">تسجيل الدخول</button>
      </form>

      <?php if ($ownerQuickLogin): ?>
        <div class="quick-divider">الجهاز المحلي فقط</div>
        <form method="post" action="<?= Security::e(Helpers::url('/login/owner')) ?>">
          <?= Security::csrfField() ?>
          <button class="quick-owner-btn" type="submit">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8Z"/></svg>
            <span>دخول سريع للمالك / المطور</span>
          </button>
        </form>
      <?php endif; ?>

      <div class="login-foot"><span></span>واجهة عربية آمنة وواضحة <span></span> <?= Security::e(Helpers::contractorName()) ?></div>
    </section>
  </div>
</main>
</body>
</html>
