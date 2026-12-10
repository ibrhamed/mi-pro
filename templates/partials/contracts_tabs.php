<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/**
 * «العقود والأسعار والتحويل» (owner §6.2, 2026-12-10): /catalog, /material-links and /sap are one section shown as tabs.
 * Each page keeps its own URL (old links still work); this strip only links them. Reads $contractsTab (catalog|links|sap).
 */
$contractsTab = $contractsTab ?? 'catalog';
$contractsTabs = [
    'catalog' => ['/catalog', 'كتالوج البنود والأسعار'],
    'links'   => ['/material-links', 'ربط المواد بالبنود'],
    'sap'     => ['/sap', 'صرفيات SAP'],
];
?>
<nav class="tabs-nav section-tabs" aria-label="العقود والأسعار والتحويل">
    <?php foreach ($contractsTabs as $ctKey => [$ctHref, $ctLabel]): ?>
        <a class="tab-link<?= $contractsTab === $ctKey ? ' is-active' : '' ?>" href="<?= Security::e(Helpers::url($ctHref)) ?>"<?= $contractsTab === $ctKey ? ' aria-current="page"' : '' ?>><?= Security::e($ctLabel) ?></a>
    <?php endforeach; ?>
</nav>
