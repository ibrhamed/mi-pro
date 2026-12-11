<?php
declare(strict_types=1);

use MiPro\ContractsHubRepository;
use MiPro\Helpers;
use MiPro\Security;

/**
 * «الكتالوج الهندسي الشامل» = section «العقود والأسعار والتحويل» (owner's page mi_pro_2021_2026_2.html, 2026-12-10).
 * Header stat tiles + the 12-tab bar (the owner's 11 v3 tabs in his order + صرفيات SAP). /catalog, /material-links and /sap keep
 * their own URLs and pages (every form / import / edit action stays there); the other tabs are /contracts?tab=…
 * Reads $contractsTab (catalog|links|sap, the old pages) or $hubTab (a ContractsHubRepository::TABS key) and $hubStats.
 */
$hubCurrent = $hubTab ?? match ($contractsTab ?? 'catalog') {
    'links' => 'links',
    'sap'   => 'sap',
    default => 'schedule',
};
$hubStats = $hubStats ?? [];
$hubExportable = ['assemblies', 'materials', 'links', 'codes', 'lists', 'qty', 'ops', 'stations', 'cancelled'];
$hubSearch = trim((string)($q ?? $search ?? ''));
// batch 35: the ops CSV carries the screen's filters (source / voltage / archive) too, so the file = what is shown
$hubExportFilters = $hubCurrent === 'ops' ? array_filter(array_map(static fn($v): string => trim((string)$v), (array)($opsFilter ?? [])), static fn(string $v): bool => $v !== '') : [];
?>
<div class="hub-head">
    <?php if ($hubStats !== []): ?>
    <div class="hub-tiles" role="list" aria-label="أرقام الكتالوج">
        <?php foreach ($hubStats as $hs): ?>
            <a class="hub-tile" role="listitem" href="<?= Security::e(Helpers::url(ContractsHubRepository::TABS[$hs['key']][1]) . (isset($hs['status']) ? '?status=' . rawurlencode($hs['status']) : '')) ?>"<?php if (Helpers::canSeeTech()): ?> title="المصدر: <?= Security::e($hs['source']) ?>"<?php endif; // batch 28b: table names for the owner only ?>>
                <span class="hub-tile-label"><?= Security::e($hs['label']) ?></span>
                <strong class="hub-tile-value num" dir="ltr" data-hub-stat="<?= Security::e($hs['key']) ?>"><?= Security::e(number_format((int)$hs['value'])) ?></strong>
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="hub-bar">
        <nav class="tabs-nav section-tabs hub-tabs" aria-label="العقود والأسعار والتحويل">
            <?php $hubN = 0; foreach (ContractsHubRepository::TABS as $htKey => [$htLabel, $htHref]): $hubN++; ?>
                <a class="tab-link<?= $hubCurrent === $htKey ? ' is-active' : '' ?>" data-hub-tab="<?= Security::e($htKey) ?>" href="<?= Security::e(Helpers::url($htHref)) ?>"<?= $hubCurrent === $htKey ? ' aria-current="page"' : '' ?>><span class="hub-tab-n num"><?= $hubN ?></span><?= Security::e($htLabel) ?></a>
            <?php endforeach; ?>
        </nav>
        <?php if (in_array($hubCurrent, $hubExportable, true)): ?>
            <a class="btn btn-secondary btn-sm hub-export" href="<?= Security::e(Helpers::url('/contracts/export') . '?' . http_build_query(['tab' => $hubCurrent] + ($hubSearch !== '' ? ['q' => $hubSearch] : []) + $hubExportFilters)) ?>">تصدير CSV</a>
        <?php endif; ?>
    </div>
</div>
