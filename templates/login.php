<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var string $pageTitle */
/** @var string|null $error */
/** @var string $oldUsername */
/** @var array<int, array{type:string,message:string}> $flashes */
/** @var bool $ownerQuickLogin */
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= Security::e(Helpers::asset('svg/app-icon.svg')) ?>">
    <script>
        if (localStorage.getItem('mipro_theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    </script>
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/app.css')) ?>">
</head>
<body class="auth-body">
    <main class="auth-card">
        <div class="auth-header">
            <div class="auth-logo auth-logo--svg">
                <img src="<?= Security::e(Helpers::asset('svg/logo-mark.svg')) ?>" alt="MI PRO" width="44" height="44">
            </div>
            <h1><?= Security::e(Helpers::appName()) ?></h1>
            <p><?= Security::e(Helpers::appSubtitle()) ?></p>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <?php
            $alertClass = match ($flash['type']) {
                'success' => 'alert-success',
                'error'   => 'alert-error',
                default   => 'alert-info',
            };
            ?>
            <div class="alert <?= $alertClass ?>" role="alert">
                <?= Security::e($flash['message']) ?>
            </div>
        <?php endforeach; ?>

        <?php if ($error !== null): ?>
            <div class="alert alert-error" role="alert">
                <?= Security::e($error) ?>
            </div>
        <?php endif; ?>

        <form class="auth-form" method="post" action="<?= Security::e(Helpers::url('/login')) ?>" novalidate>
            <?= Security::csrfField() ?>

            <div class="form-group">
                <label class="form-label" for="username">اسم المستخدم</label>
                <input
                    class="input"
                    type="text"
                    id="username"
                    name="username"
                    value="<?= Security::e($oldUsername) ?>"
                    autocomplete="username"
                    dir="ltr"
                    required
                    autofocus
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="password">كلمة المرور</label>
                <input
                    class="input"
                    type="password"
                    id="password"
                    name="password"
                    autocomplete="current-password"
                    dir="ltr"
                    required
                >
            </div>

            <button type="submit" class="btn btn-primary btn-block">تسجيل الدخول</button>
        </form>

        <?php if (!empty($ownerQuickLogin)): ?>
            <form class="auth-form" method="post" action="<?= Security::e(Helpers::url('/login/owner')) ?>">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-secondary btn-block">دخول سريع للمالك</button>
            </form>
        <?php endif; ?>
    </main>
</body>
</html>
