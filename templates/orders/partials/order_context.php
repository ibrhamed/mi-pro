<?php
declare(strict_types=1);

use MiPro\Auth;
use MiPro\CalculationEngine;
use MiPro\DocumentRepository;
use MiPro\Helpers;
use MiPro\LifecycleRepository;
use MiPro\RulesEngine;
use MiPro\Security;
use MiPro\TrenchCalcEngine;

/**
 * View data of the order page shared by templates/orders/show.php and the lazy parts (templates/orders/part.php):
 * moved verbatim from the top of show.php (order wizard 2026-12-10). No calculation here beyond what show.php did.
 */
$smartSuggestions      = $smartSuggestions ?? [];
$reverseMatSuggestions = $reverseMatSuggestions ?? [];
$returnMatSuggestions  = $returnMatSuggestions ?? [];
$siteQuestionsCatalog  = $siteQuestionsCatalog ?? [];
$pendingProposals      = $pendingProposals ?? [];
$cableAllowances       = $cableAllowances ?? ['lv_ends_m' => 0, 'mv_ends_m' => 0, 'sp_m' => 0, 'total_allowance_m' => 0, 'sp_count' => 0, 'mv_500_ends' => 0, 'lv_joints' => 0];
$approvalAuthority     = $approvalAuthority ?? null;
// decision D4 (review M4): a line out of the totals (panel 13a) is not in the review queue
$unverifiedBoqItems = array_values(array_filter($boqItems, static fn(array $bi): bool => (string)($bi['verification_state'] ?? '') === 'auto_extracted'
    && !CalculationEngine::isExcludedFromTotal($bi)));
$previewDocUrl = '';
$previewDocName = '';
foreach ($documents as $d) {
    if (DocumentRepository::previewMime((string)$d['original_name']) !== null) {
        $previewDocUrl = Helpers::url('/orders/' . (int)$order['id'] . '/documents/' . (int)$d['id'] . '/view');
        $previewDocName = (string)$d['original_name'];
        break;
    }
}

$orderId = (int)$order['id'];
$currentStatus = (string)$order['status'];
$isLocked = ($currentStatus === 'approved');
$versionNo = (int)($order['version_no'] ?? 1);
$readinessScore = (int)($order['readiness_score'] ?? 0);
$contractorTotal = (float)($order['contractor_total'] ?? 0);
$consultantTotal = (float)($order['consultant_total'] ?? 0);
$diffAmount = round($contractorTotal - $consultantTotal, 2);

$errorCount = 0;
$warnCount = 0;
foreach ($warnings as $w) {
    if ($w['severity'] === 'error') {
        $errorCount++;
    } elseif ($w['severity'] === 'warning') {
        $warnCount++;
    }
}

$scoreClass = $readinessScore >= 85 ? 'score-high' : ($readinessScore >= 55 ? 'score-mid' : 'score-low');
$donutCircumference = 2 * M_PI * 30; // r=30 -> 188.495
$donutDash = round(($readinessScore / 100) * $donutCircumference, 1);

$siteQuestions = TrenchCalcEngine::siteQuestions();
$answeredSiteCount = count($siteAnswers);
$totalSiteCount = count($siteQuestions);

// RN-061 §5 (review H2 / M1): $rn061Markers comes from OrderFrameChecks (public/index.php); this partial only gives the
// empty default — no check is computed in a template
require __DIR__ . '/frame_checks.php';

// tabs follow the work order (owner 2026-12-08): sources → quantities → statements → exceptions → the output forms
$missing155 = count(array_filter($pre155Audit ?? [], static fn(array $c): bool => !empty($c['applicable']) && empty($c['ready'])));
// AG-5: ONE blocker count for every screen of the order (tab badge, alerts card, readiness box, frame footer, status label)
$blockerCount    = RulesEngine::approvalBlockers($warnings, $boqItems, $siteQuestionsCatalog, is_array($frameChecks ?? null) ? $frameChecks : null, count($documents ?? []));
$approveBlockers = $blockerCount['total'];
$statusBlockers  = $isLocked ? null : $approveBlockers; // read by the frame header too
$statusAwaitingDocs = !$isLocked && RulesEngine::isAwaitingDocs($warnings, count($documents ?? [])); // batch 29 b-1: computed «مستني المستندات» (frame header too)
$statusMeta      = Helpers::statusMeta($currentStatus, $statusBlockers, $statusAwaitingDocs);
$tabs = [
    'documents'   => ['title' => 'المستندات', 'count' => count($documents)],
    'quantities'  => ['title' => 'الحفريات', 'count' => count($trenchRows) + count($qtyRows)],
    'boq'         => ['title' => 'المقايسة', 'count' => count($boqItems)],
    'materials'   => ['title' => 'موازنة المواد', 'count' => count($materials) + count($sapMatched)],
    'review'      => ['title' => 'المراجعة', 'count' => $approveBlockers], // AG-5: the same blocker count as the readiness box / «اعتمد»
    // owner 2026-12-08: «شهادة المقايسة» merged into «المقايسة» (its OLAP row + «طباعة الشهادة» live in tabs/boq.php)
    'form155'     => ['title' => 'نموذج 155', 'count' => $missing155 > 0 ? $missing155 : null], // missing documents only
    'log'         => ['title' => 'التسليم والسجل', 'count' => null],
];
$unansweredSiteCount = $blockerCount['questions'];
$packageOrder = $packageOrder ?? [];
$prePrintChecks = $prePrintChecks ?? [];
