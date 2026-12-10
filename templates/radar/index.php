<?php
declare(strict_types=1);

use MiPro\Helpers;
use MiPro\RadarService;
use MiPro\Security;

/**
 * «الرادار» (GET /radar). Display only: every number, colour, position and label below comes from RadarService
 * (stats(), radar(), decisions(), pick()). No arithmetic here (tests: Suite BH static scan).
 *
 * @var string $tab radar | decisions
 * @var list<array<string, mixed>> $stats
 * @var list<array<string, mixed>> $dots
 * @var bool $olapAvailable
 * @var string $today
 * @var array<string, mixed>|null $pick
 * @var int $pickId
 * @var list<array<string, mixed>> $decisions
 * @var list<string> $formula
 */
$activeTab = $tab;
require __DIR__ . '/partials/shell_open.php';
$val = static fn(?string $text, string $missing = RadarService::MISSING_TEXT): string => RadarService::valueHtml($text, true, $missing);
?>
<header>
    <div class="mp-crumb">
        <span class="mp-logo"><?= Security::e(Helpers::appName()) ?> · الرادار</span>
        <span>مسح تلقائي · حتى <?= $val($today) ?></span>
    </div>
    <?php if ($tab === 'decisions'): ?>
        <h1 class="mp-h1">قراراتك</h1>
        <p class="mp-sub">كل أمر مقايسة مستني قرار منك في مكان واحد، مرتّب بالاستعجال وبعدين بقيمة الأمر.</p>
    <?php else: ?>
        <h1 class="mp-h1">الرادار شغّال عنك</h1>
        <p class="mp-sub">كل أمر نقطة. الأقرب للمركز أكثر استعجالاً، والنقط الملوّنة بس هي اللي محتاجة انتباهك.</p>
    <?php endif; ?>
</header>

<?php if ($tab === 'decisions'): ?>
    <section class="mp-list" aria-label="القرارات">
        <?php if ($decisions === []): ?>
            <div class="mp-card"><p class="mp-sub">مفيش أمر مستني قرار.</p></div>
        <?php endif; ?>
        <?php foreach ($decisions as $dc): ?>
            <a class="mp-card mp-dq tone-<?= Security::e($dc['tone']) ?>" href="<?= Security::e(Helpers::url('/orders/' . $dc['wo_id'] . '/approve-flow')) ?>" style="text-decoration:none;color:inherit;">
                <span class="mp-num"><?= $val($dc['rank_text']) ?></span>
                <div style="flex:1;min-width:0;">
                    <div class="mp-val">أمر <?= $val($dc['wo_number']) ?> · نوع <?= $val($dc['wo_type']) ?>: <?= Security::e($dc['headline']) ?></div>
                    <div class="mp-lbl"><?= Security::e($dc['why']) ?></div>
                    <div class="mp-src">إجمالي المقاول <?= $val($dc['total_text']) ?> · الاستعجال <?= $val($dc['urgency_text']) ?> · المصدر: تنبيهات القواعد وبنود المقايسة (نفس «عملي اليوم»)</div>
                </div>
                <span class="mp-tag mp-tag--<?= Security::e($dc['tone'] === 'blue' ? 'muted' : $dc['tone']) ?>"><?= Security::e($dc['tone_label']) ?></span>
            </a>
        <?php endforeach; ?>
    </section>
<?php else: ?>
    <div class="mp-home">
        <div class="mp-radar-col">
            <div class="mp-radar" role="img" aria-label="رادار الأوامر">
                <span class="mp-cross"></span><span class="mp-cross mp-cross--h"></span>
                <svg class="mp-plot" viewBox="0 0 100 100" preserveAspectRatio="xMidYMid meet" style="direction:ltr" aria-hidden="false">
                    <?php
                    // redesign 2026-12-10 (page < 250 KB): the same dots and classes (one class="mp-dot …" per dot, BH-a), one
                    // line each without the template indentation; the faint (no-attention) dots first, then the coloured ones.
                    $rdDots = array_reverse($dots);
                    foreach ($rdDots as $d) {
                        if (!$d['attention']) {
                            echo '<circle class="mp-dot mp-dot--faint" cx="', Security::e($d['x']), '" cy="', Security::e($d['y']), '"/>';
                        }
                    }
                    echo "\n";
                    foreach ($rdDots as $d) {
                        if (!$d['attention']) {
                            continue;
                        }
                        $picked = $pick !== null && $pick['wo_id'] === $d['wo_id'];
                        $xy = 'cx="' . Security::e($d['x']) . '" cy="' . Security::e($d['y']) . '"';
                        echo '<a href="', Security::e(Helpers::url('/radar?pick=' . (int)$d['wo_id'])), '#mp-panel"><title>', Security::e($d['text']['title']), '</title>';
                        if ($d['show_label']) {
                            echo '<circle class="mp-pulse mp-pulse--', Security::e($d['tone']), '" ', $xy, '/>';
                        }
                        echo '<circle class="mp-dot mp-dot--', Security::e($d['tone']), $picked ? ' is-picked' : '', '" ', $xy, '/>';
                        if ($d['show_label']) {
                            echo '<text class="mp-dlabel" x="', Security::e($d['x']), '" y="', Security::e($d['y']), '" dx="2" dy="1">', Security::e($d['wo_number']), '</text>';
                        }
                        echo "</a>\n";
                    }
                    ?>
                </svg>
                <span class="mp-sweep"></span>
                <span class="mp-ctr"></span>
            </div>
            <div class="mp-legend">
                <span><i class="l-red"></i>حرج</span><span><i class="l-amber"></i>محتاج قرار</span>
                <span><i class="l-teal"></i>متابعة</span><span><i class="l-faint"></i>من غير انتباه</span>
            </div>
            <details class="mp-how">
                <summary>كيف يُحسب؟</summary>
                <div class="mp-how-body">
                    <?php foreach ($formula as $line): ?>
                        <p><?= Security::e(Helpers::canSeeTech() ? $line : Helpers::plain($line)) ?></p><?php // batch 28b: field names / codes for the owner only ?>
                    <?php endforeach; ?>
                </div>
            </details>
        </div>

        <div class="mp-side-col">
            <?php if ($pickId > 0): ?>
                <section class="mp-panel" id="mp-panel" aria-label="الأمر المختار">
                    <?php if ($pick === null): ?>
                        <p class="mp-sub">الأمر ده مش على الرادار (منتهي أو مش موجود).</p>
                        <div class="mp-actions" style="margin-top:10px;"><a class="mp-btn mp-btn--ghost" href="<?= Security::e(Helpers::url('/radar')) ?>">إغلاق</a></div>
                    <?php else: ?>
                        <div class="mp-row">
                            <span class="mp-val">أمر <?= $val($pick['wo_number']) ?> · نوع <?= $val($pick['wo_type']) ?></span>
                            <span class="mp-tag mp-tag--<?= Security::e($pick['tone']) ?>"><?= Security::e($pick['text']['tone_label']) ?></span>
                        </div>
                        <dl>
                            <dt>مجموعة أولاب</dt><dd><?= RadarService::valueHtml($pick['text']['group_label'], false) ?><?php if ($pick['text']['group_reason'] !== null): ?> <span class="mp-src" data-group-reason><?= Security::e($pick['text']['group_reason']) ?></span><?php endif; ?></dd>
                            <dt>حالة أولاب</dt><dd><?= RadarService::valueHtml($pick['olap_status'], false) ?></dd>
                            <dt>آخر إجراء</dt><dd><?= RadarService::valueHtml($pick['last_action'], false) ?></dd>
                            <dt>الموقف الرسمي (SEC / أولاب)</dt><dd><?= RadarService::valueHtml($pick['text']['official'] ?? null, false) ?></dd>
                            <dt>أيام التأخير</dt><dd><?= $val($pick['text']['days']) ?> <span class="mp-src"><?= Security::e(Helpers::canSeeTech() ? (string)($pick['text']['days_source'] ?? '') : Helpers::sourceName((string)($pick['text']['days_source'] ?? ''))) ?></span></dd>
                            <dt>تاريخ التسليم</dt><dd><?= $val($pick['text']['delivery']) ?></dd>
                            <dt>الاستشاري</dt><dd><?= RadarService::valueHtml($pick['text']['consultant'], false) ?></dd>
                            <dt>الجاهزية</dt><dd><?= $val($pick['text']['readiness']) ?></dd>
                            <dt>موانع مفتوحة</dt><dd><?= $val($pick['text']['rule_errors']) ?></dd>
                            <dt>بنود مستنية تأكيد</dt><dd><?= $val($pick['text']['unverified']) ?></dd>
                            <dt>إجمالي المقاول</dt><dd><?= $val($pick['text']['total']) ?></dd>
                            <dt>الاستعجال</dt><dd><?= $val($pick['text']['urgency']) ?></dd>
                        </dl>
                        <div class="mp-actions">
                            <a class="mp-btn" href="<?= Security::e(Helpers::url('/orders/' . (int)$pick['wo_id'] . '/approve-flow')) ?>">مسار الاعتماد</a>
                            <a class="mp-btn mp-btn--ghost" href="<?= Security::e(Helpers::url('/orders/' . (int)$pick['wo_id'])) ?>">افتح الأمر</a>
                            <a class="mp-btn mp-btn--ghost" href="<?= Security::e(Helpers::url('/radar')) ?>">إغلاق</a>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <div class="mp-kp" aria-label="الإحصاءات">
                <?php foreach ($stats as $st): ?>
                    <div data-stat="<?= Security::e($st['key']) ?>">
                        <b class="mp-tone--<?= Security::e($st['tone']) ?>"><?= $val($st['text'], RadarService::UNAVAILABLE_TEXT) ?></b>
                        <span class="mp-k-l"><?= Security::e($st['label']) ?></span>
                        <?php if ($st['note'] !== ''): ?><div class="mp-src"><?= Security::e($st['note']) ?></div><?php endif; ?>
                        <div class="mp-src">المصدر: <?= Security::e($st['source']) ?> · حتى <?= $val($st['as_of']) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (!$olapAvailable): ?>
                <div class="mp-blank">جدول أولاب (olap_work_orders) مش متاح، فأرقام المجموعات «غير متاح» والرادار بيعرض أوامر المقايسة بس.</div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/partials/shell_close.php'; ?>
