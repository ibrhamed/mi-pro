<?php
declare(strict_types=1);

use MiPro\ContractsHubRepository;
use MiPro\Helpers;
use MiPro\Security;

/**
 * The 23 follow-up / closing stages of the HORUS register (leader × engine) — ContractsHubRepository::engineStages(), the
 * owner's v3 file. ONE card for /contracts?tab=calc and /dashboard (batch 35, spec §5.4): a read-only reference, kept out
 * of every counter (not in getPortfolioSummary, the blockers, OLAP states or «عملي اليوم»).
 *
 * @var list<array{engine:string, leader:string, count:int}> $engineStages
 */
$engineStages = $engineStages ?? [];
?>
<section class="card hub-card" id="hub-engine-stages" data-hub-engine-stages="<?= count($engineStages) ?>">
    <div class="card-header"><h2 class="card-title">محرك الإغلاق: مراحل المتابعة والإغلاق (القائد × المحرك)</h2></div>
    <?php // batch 35 review (owner's rule «اخفي الباك إند عن المستخدم»): «HORUS» and the v3 file name only for canSeeTech ?>
    <p class="hub-note hub-note-warn" data-engine-stages-source><?= Helpers::canSeeTech() ? 'مرجع سجل HORUS — ملف المالك v3، قراءة بس.' : 'مرجع ملف المالك — قراءة بس.' ?> <strong>مش متربط</strong> بحالات أولاب ولا بموانع الاعتماد ولا بعدّادات «عملي اليوم» — مفيش جدول ربط رسمي بين المجموعتين لسه.</p>
    <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>#</th><th>مرحلة المحرك</th><th>القائد</th><th>أوامر في ملف المالك</th></tr></thead>
        <tbody>
        <?php foreach ($engineStages as $esI => $es): ?>
            <tr><td class="num"><?= $esI + 1 ?></td><td><?= Security::e($es['engine']) ?></td><td><?= Security::e($es['leader']) ?></td><td class="num"><?= number_format($es['count']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?= Helpers::techDetails(['السجل' => 'HORUS (مراحل المتابعة والإغلاق)', 'المصدر' => [ContractsHubRepository::OWNER_SOURCE, ContractsHubRepository::OWNER_REGISTERS_FILE]]) ?>
</section>
