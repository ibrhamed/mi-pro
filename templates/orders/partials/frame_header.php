<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\Security;

/** @var array<string, mixed> $order */
/** @var string $frameTitle */
/** @var string $frameTypeLabel */
/** @var array<string, mixed> $rn061Markers */
/** @var int|null $statusBlockers RulesEngine::approvalBlockers()['total'] of the order (null = not known) */

$frameTypeLabel = $frameTypeLabel ?? $frameTitle;
$brandDir = dirname(__DIR__, 3) . '/public/assets/brand';
$secLogoUrl = is_file($brandDir . '/sec-logo.png') ? Helpers::asset('brand/sec-logo.png')
    : (is_file($brandDir . '/sec-logo.svg') ? Helpers::asset('brand/sec-logo.svg') : '');
$alsahlyLogoUrl = is_file($brandDir . '/alsahly-logo.png') ? Helpers::asset('brand/alsahly-logo.png')
    : (is_file($brandDir . '/alsahly-logo.svg') ? Helpers::asset('brand/alsahly-logo.svg') : '');

// M6: Every field in its exact official box — missing fields show «—», NEVER swapped or invented
$woTypeAndNo     = trim(((string)($order['wo_type'] ?? '')) . ' - ' . ((string)($order['wo_number'] ?? '')));
$projectName     = \MiPro\WorkOrderRepository::effectiveProjectName($order) ?: '—'; // = وصف رمز أمر العمل (المالك 2026-12-09)
$projectNo       = trim((string)($order['project_no'] ?? '')) ?: trim((string)($order['project_number'] ?? '')) ?: trim((string)($order['wo_number'] ?? '')) ?: '—'; // owner: empty = the order number
$consultantName  = \MiPro\WorkOrderRepository::consultantName($order) ?: '—'; // migration 034 (سجل الإنشاءات)
$locationTxt     = trim((string)($order['location'] ?? '')) ?: '—';
$contractTxt     = trim((string)($order['contract_no'] ?? '')) ?: '—';
$deliveryDateTxt = trim((string)($order['delivery_date'] ?? '')) ?: '—';
// AG-5: the status label reads the same blocker count as «اعتمد» ($statusBlockers: show.php / the export controller)
$statusTxt       = Helpers::statusMeta((string)($order['status'] ?? ''), isset($statusBlockers) ? (int)$statusBlockers : null)['label'] ?? '—';
$readinessTxt    = isset($order['readiness_score']) ? ((int)$order['readiness_score'] . '%') : '—';
?>
<div class="rn061-sheet">
    <!-- Top 4-Box Official Header (SEC + Alsahly + Western Operation Area + Sector/Admin) -->
    <table class="rn061-head-grid">
        <tbody>
            <tr>
                <td class="rn061-lbl" style="width:7%;">القطاع</td>
                <td class="rn061-val" style="width:11%;">الغربي</td>
                <td class="rn061-en" style="width:36%;">Western Operation Area</td>
                <td rowspan="4" class="rn061-logo-cell" style="width:23%;">
                    <?php if ($alsahlyLogoUrl !== ''): ?>
                        <img src="<?= Security::e($alsahlyLogoUrl) ?>" alt="مؤسسة السهلي للمقاولات" style="max-height:66px; max-width:140px;">
                    <?php else: ?>
                        <div class="rn061-logo-placeholder">شعار<br><small>مؤسسة السهلي للمقاولات</small></div>
                    <?php endif; ?>
                </td>
                <td rowspan="4" class="rn061-logo-cell" style="width:23%;">
                    <?php if ($secLogoUrl !== ''): ?>
                        <img src="<?= Security::e($secLogoUrl) ?>" alt="الشركة السعودية للكهرباء" style="max-height:66px; max-width:140px;">
                    <?php else: ?>
                        <div class="rn061-logo-placeholder">شعار<br><small>السعودية للطاقة SEC</small></div>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td class="rn061-lbl">الاداره</td>
                <td class="rn061-val">جده</td>
                <td class="rn061-en">Jeddah Electricity Administration</td>
            </tr>
            <tr>
                <td class="rn061-lbl" colspan="2"><?= Security::e($frameTypeLabel) ?></td>
                <td class="rn061-en">Projects Department</td>
            </tr>
            <tr>
                <td colspan="3" class="rn061-contractor-bar">المقاول مؤسسة السهلي للمقاولات</td>
            </tr>
        </tbody>
    </table>

    <!-- Metadata Field Grid (M6: Project No., Work Order No., Delivery Date each in its own box) -->
    <table class="rn061-meta-grid">
        <tbody>
            <tr>
                <td class="rn061-lbl" style="width:12%;">اسم المشروع</td>
                <td class="rn061-val" style="width:28%;"><?= Security::e($projectName) ?></td>
                <td class="rn061-lbl" style="width:13%;">Project No.:</td>
                <td class="rn061-val num" style="width:17%;"><?= Security::e($projectNo) ?></td>
                <td class="rn061-lbl" style="width:11%;">Location:</td>
                <td class="rn061-val" style="width:19%;"><?= Security::e($locationTxt) ?></td>
            </tr>
            <tr>
                <td class="rn061-lbl">رقم امر العمل</td>
                <td class="rn061-val num"><strong><?= Security::e($woTypeAndNo) ?></strong></td>
                <td class="rn061-lbl">Work Order No.:</td>
                <td class="rn061-val num"><strong><?= Security::e((string)($order['wo_number'] ?? '—')) ?></strong></td>
                <td class="rn061-lbl">Contract:</td>
                <td class="rn061-val num"><strong><?= Security::e($contractTxt) ?></strong></td>
            </tr>
            <tr>
                <td class="rn061-lbl">الاستشاري :</td>
                <td class="rn061-val"><?= Security::e($consultantName) ?></td>
                <td class="rn061-lbl">تاريخ التسليم للاستشاري</td>
                <td class="rn061-val num"><?= Security::e($deliveryDateTxt) ?></td>
                <td class="rn061-lbl">الحالة / الجاهزية</td>
                <td class="rn061-val"><?= Security::e($statusTxt) ?> · <span class="num"><?= Security::e($readinessTxt) ?></span> (v<?= Security::e((string)($order['version_no'] ?? 1)) ?>)</td>
            </tr>
        </tbody>
    </table>

    <!-- Navy Frame Title Bar (#1F3864) -->
    <div class="rn061-title-bar"><?= Security::e($frameTitle) ?></div>

    <?php if (!empty($rn061Markers['banners'])): ?>
        <div class="rn061-markers-bar">
            <?php foreach ($rn061Markers['banners'] as $mb): ?>
                <div class="rn061-marker-pill is-<?= Security::e($mb['tone']) ?>">
                    <span class="code"><?= Security::e($mb['code']) ?></span>
                    <span><?= Security::e($mb['text']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
