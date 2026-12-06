<?php
declare(strict_types=1);

/**
 * Migration 001 — MI PRO V2 Unified Architecture Schema (Additive & Idempotent)
 * Adds:
 *  - users.must_change_password + role 'rule_owner'
 *  - rules & rule_versions (Unified Rule Registry K/T/V/S/Q/G + aliases)
 *  - wo_rule_recalc_proposals (Proposed recalculation diffs for open orders)
 *  - wo_suggestion_feedback (Confidence tiers A-D, rejection reasons & edit tracking)
 *  - site_questions (DB-backed Site Questions catalog Q-01..Q-15)
 *  - type_stats (Continuous learning statistics per WO type)
 *  - Soft-delete & governance columns on work_orders & wo_documents
 */

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/src/Env.php';
require_once $rootDir . '/src/Database.php';

\MiPro\Env::load($rootDir);
$config = require $rootDir . '/config/config.php';
$pdo = \MiPro\Database::connect($config['db']);

// Helper: check column existence
$hasCol = static function (PDO $pdo, string $table, string $col): bool {
    $cols = array_column($pdo->query("DESCRIBE `{$table}`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    return in_array($col, $cols, true);
};

// 1. users: expand role to include rule_owner + must_change_password
$pdo->exec("ALTER TABLE users MODIFY COLUMN role VARCHAR(30) NOT NULL DEFAULT 'engineer'");
if (!$hasCol($pdo, 'users', 'must_change_password')) {
    $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER role');
}

// 2. rules & rule_versions (Unified Rule Registry §3)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS rules (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        rule_id         VARCHAR(20)  NOT NULL,
        aliases         VARCHAR(120) NOT NULL DEFAULT '',
        kind            ENUM('derivation','validation','suggestion','question','gate') NOT NULL DEFAULT 'validation',
        title           VARCHAR(255) NOT NULL,
        inputs_json     TEXT         NULL,
        formula         TEXT         NULL,
        scope_json      TEXT         NULL,
        severity        ENUM('block_approve','block_155','warning','info') NOT NULL DEFAULT 'warning',
        confidence_tier ENUM('A','B','C','D') NOT NULL DEFAULT 'A',
        tolerance       DECIMAL(10,4) NULL DEFAULT NULL,
        source_ref      VARCHAR(255) NOT NULL DEFAULT '',
        current_version INT UNSIGNED NOT NULL DEFAULT 1,
        effective_from  DATE         NULL DEFAULT NULL,
        fix_actions_json TEXT        NULL,
        is_active       TINYINT(1)   NOT NULL DEFAULT 1,
        updated_by      INT UNSIGNED NULL DEFAULT NULL,
        created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_rules_rule_id (rule_id),
        KEY idx_rules_kind_active (kind, is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS rule_versions (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        rule_id         VARCHAR(20)  NOT NULL,
        version_no      INT UNSIGNED NOT NULL,
        formula         TEXT         NULL,
        tolerance       DECIMAL(10,4) NULL DEFAULT NULL,
        severity        ENUM('block_approve','block_155','warning','info') NOT NULL DEFAULT 'warning',
        source_ref      VARCHAR(255) NOT NULL DEFAULT '',
        change_note     VARCHAR(500) NULL DEFAULT NULL,
        changed_by      INT UNSIGNED NULL DEFAULT NULL,
        created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_rule_ver (rule_id, version_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 3. Proposed Recalculation Diffs when a rule version updates (§8)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS wo_rule_recalc_proposals (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        work_order_id   INT UNSIGNED NOT NULL,
        rule_id         VARCHAR(20)  NOT NULL,
        from_version    INT UNSIGNED NOT NULL DEFAULT 1,
        to_version      INT UNSIGNED NOT NULL DEFAULT 2,
        diff_json       TEXT         NOT NULL,
        status          ENUM('pending','accepted','rejected') NOT NULL DEFAULT 'pending',
        decided_by      INT UNSIGNED NULL DEFAULT NULL,
        decision_note   VARCHAR(500) NULL DEFAULT NULL,
        created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_at      TIMESTAMP    NULL DEFAULT NULL,
        KEY idx_recalc_wo_status (work_order_id, status),
        CONSTRAINT fk_recalc_wo FOREIGN KEY (work_order_id) REFERENCES work_orders(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 4. Suggestion Feedback & Rejection Tracking (§4.2 & §7)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS wo_suggestion_feedback (
        id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        work_order_id    INT UNSIGNED NOT NULL,
        wo_type          VARCHAR(20)  NOT NULL DEFAULT '',
        item_code        VARCHAR(40)  NOT NULL,
        source_id        VARCHAR(30)  NOT NULL DEFAULT 'S-01',
        confidence_tier  ENUM('A','B','C','D') NOT NULL DEFAULT 'B',
        action           ENUM('applied','edited','rejected') NOT NULL,
        rejection_reason VARCHAR(120) NULL DEFAULT NULL,
        suggested_qty    DECIMAL(14,3) NOT NULL DEFAULT 0.000,
        final_qty        DECIMAL(14,3) NULL DEFAULT NULL,
        source_hash      VARCHAR(64)  NOT NULL DEFAULT '',
        actor_id         INT UNSIGNED NOT NULL,
        created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_sugg_fb_wo (work_order_id, item_code),
        KEY idx_sugg_fb_learn (wo_type, item_code, action, rejection_reason),
        CONSTRAINT fk_sugg_fb_wo FOREIGN KEY (work_order_id) REFERENCES work_orders(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 5. DB-Backed Site Questions Catalog (§5)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS site_questions (
        id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        q_id             VARCHAR(20)  NOT NULL,
        question_text    VARCHAR(400) NOT NULL,
        item_code_2021   VARCHAR(40)  NOT NULL DEFAULT '',
        item_code_2026   VARCHAR(40)  NOT NULL DEFAULT '',
        unit             VARCHAR(30)  NOT NULL DEFAULT 'EA',
        wo_types         VARCHAR(150) NOT NULL DEFAULT '*',
        source_hint      VARCHAR(400) NOT NULL DEFAULT '',
        default_source   VARCHAR(60)  NOT NULL DEFAULT 'manual',
        allows_no        TINYINT(1)   NOT NULL DEFAULT 1,
        sort_order       INT UNSIGNED NOT NULL DEFAULT 10,
        is_active        TINYINT(1)   NOT NULL DEFAULT 1,
        UNIQUE KEY uq_site_q_id (q_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 6. Continuous Learning Statistics (§7)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS type_stats (
        id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        wo_type              VARCHAR(20)   NOT NULL,
        item_code            VARCHAR(40)   NOT NULL,
        sample_orders        INT UNSIGNED  NOT NULL DEFAULT 0,
        occurrences          INT UNSIGNED  NOT NULL DEFAULT 0,
        frequency_pct        DECIMAL(6,2)  NOT NULL DEFAULT 0.00,
        avg_qty              DECIMAL(14,3) NOT NULL DEFAULT 1.000,
        consultant_ratio_avg DECIMAL(6,4)  NULL DEFAULT NULL,
        consecutive_rejects  INT UNSIGNED  NOT NULL DEFAULT 0,
        last_reject_reason   VARCHAR(120)  NULL DEFAULT NULL,
        downgraded_to_c      TINYINT(1)    NOT NULL DEFAULT 0,
        needs_formula_review TINYINT(1)    NOT NULL DEFAULT 0,
        updated_at           TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_type_stats (wo_type, item_code),
        KEY idx_type_stats_wt (wo_type, frequency_pct)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// 7. Soft Delete + Rule Versioning on work_orders & wo_documents (§8, V-34)
if (!$hasCol($pdo, 'work_orders', 'rules_version')) {
    $pdo->exec("ALTER TABLE work_orders ADD COLUMN rules_version VARCHAR(30) NOT NULL DEFAULT 'v2.0' AFTER version_no");
}
if (!$hasCol($pdo, 'work_orders', 'deleted_at')) {
    $pdo->exec('ALTER TABLE work_orders ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER updated_at');
    $pdo->exec('ALTER TABLE work_orders ADD COLUMN deleted_by INT UNSIGNED NULL DEFAULT NULL AFTER deleted_at');
    $pdo->exec('ALTER TABLE work_orders ADD COLUMN delete_reason VARCHAR(500) NULL DEFAULT NULL AFTER deleted_by');
    $pdo->exec('CREATE INDEX idx_work_orders_deleted ON work_orders (deleted_at)');
}
if (!$hasCol($pdo, 'wo_documents', 'deleted_at')) {
    $pdo->exec('ALTER TABLE wo_documents ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL AFTER created_at');
    $pdo->exec('ALTER TABLE wo_documents ADD COLUMN deleted_by INT UNSIGNED NULL DEFAULT NULL AFTER deleted_at');
    $pdo->exec('ALTER TABLE wo_documents ADD COLUMN delete_reason VARCHAR(500) NULL DEFAULT NULL AFTER deleted_by');
    $pdo->exec('ALTER TABLE wo_documents ADD COLUMN page_range VARCHAR(60) NULL DEFAULT NULL AFTER parse_summary');
    $pdo->exec('ALTER TABLE wo_documents ADD COLUMN action_required VARCHAR(255) NULL DEFAULT NULL AFTER page_range');
    $pdo->exec('CREATE INDEX idx_wo_docs_deleted ON wo_documents (work_order_id, deleted_at)');
}

// 8. Expand wo_boq_items source_tier column if helpful for A/B/C/D display
if (!$hasCol($pdo, 'wo_boq_items', 'confidence_tier')) {
    $pdo->exec("ALTER TABLE wo_boq_items ADD COLUMN confidence_tier ENUM('A','B','C','D') NOT NULL DEFAULT 'A' AFTER source");
}

echo "MIGRATION 001 OK: V2 unified schema applied non-destructively.\n";
