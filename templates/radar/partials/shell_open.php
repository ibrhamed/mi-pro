<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * Shell of the «الرادار» / «الاعتماد» screens (own identity: public/assets/css/radar.css). Display only.
 *
 * @var string $pageTitle
 * @var string $activeTab radar | decisions | flow
 * @var list<array{type:string, message:string}> $flashes
 */
$activeTab = $activeTab ?? 'radar';
$flashes = $flashes ?? [];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Security::e($pageTitle) ?> — <?= Security::e(Helpers::appName()) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= Security::e(Helpers::asset('svg/app-icon.svg')) ?>">
    <link rel="stylesheet" href="<?= Security::e(Helpers::asset('css/radar.css')) ?>">
</head>
<body class="mp">
<?= Helpers::envBanner() ?>
<nav class="mp-rail" aria-label="تبويبات الرادار">
    <div class="mp-brand"><?= Security::e(Helpers::appName()) ?><small>الرادار والاعتماد</small></div>
    <a class="mp-tab <?= $activeTab === 'radar' ? 'is-on' : '' ?>" href="<?= Security::e(Helpers::url('/radar')) ?>"><b aria-hidden="true">◎</b>الرادار</a>
    <a class="mp-tab <?= $activeTab === 'decisions' ? 'is-on' : '' ?>" href="<?= Security::e(Helpers::url('/radar?tab=decisions')) ?>"><b aria-hidden="true">◈</b>القرارات</a>
    <span class="mp-tab is-off" aria-disabled="true" title="قريباً"><b aria-hidden="true">✦</b>المساعد <small>قريباً</small></span>
    <a class="mp-tab mp-tab--back" href="<?= Security::e(Helpers::url('/today')) ?>"><b aria-hidden="true">↩</b>النظام</a>
</nav>
<main class="mp-main">
<?php foreach ($flashes as $flash): ?>
    <div class="mp-flash mp-flash--<?= Security::e((string)$flash['type']) ?>" role="alert"><?= Security::e((string)$flash['message']) ?></div>
<?php endforeach; ?>
