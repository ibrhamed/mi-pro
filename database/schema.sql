-- ============================================================================
-- MI PRO — Complete Database Schema (Tasks 1–8 + SEC Unified Contract 2026)
-- Engine: MySQL 8.x | Charset: utf8mb4 / utf8mb4_unicode_ci
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+03:00';

-- 1. Users
CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(150) NOT NULL,
    username      VARCHAR(80)  NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Work orders
CREATE TABLE IF NOT EXISTS work_orders (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    wo_number        VARCHAR(32)  NOT NULL,
    wo_type          VARCHAR(20)  NOT NULL,
    contract_no      VARCHAR(60)  NOT NULL DEFAULT '',
    location         VARCHAR(255) NOT NULL DEFAULT '',
    consultant_name  VARCHAR(120) NULL DEFAULT NULL,  -- «الاستشاري» (migration 034: سجل الإنشاءات، HORUS MASTER)
    department       VARCHAR(80)  NOT NULL DEFAULT '',
    status           ENUM('review', 'ready', 'approved') NOT NULL DEFAULT 'review',
    version_no       INT UNSIGNED NOT NULL DEFAULT 1,
    contractor_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    consultant_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    readiness_score  TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_by       INT UNSIGNED NOT NULL,
    created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_work_orders_wo_number (wo_number),
    KEY idx_work_orders_status (status),
    KEY idx_work_orders_wo_type (wo_type),
    KEY idx_work_orders_updated_at (updated_at),
    CONSTRAINT fk_work_orders_created_by
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Work order status history log
CREATE TABLE IF NOT EXISTS wo_status_log (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    from_status   ENUM('review', 'ready', 'approved') NULL DEFAULT NULL,
    to_status     ENUM('review', 'ready', 'approved') NOT NULL,
    user_id       INT UNSIGNED NOT NULL,
    note          TEXT         NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_status_log_order_time (work_order_id, created_at),
    CONSTRAINT fk_wo_status_log_work_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_status_log_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Unified Contract Item Catalog (Contractor + Consultant Prices)
CREATE TABLE IF NOT EXISTS contract_items (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_code        VARCHAR(40)   NOT NULL,
    description      VARCHAR(500)  NOT NULL,
    unit             VARCHAR(40)   NOT NULL DEFAULT 'EA',
    category         VARCHAR(150)  NOT NULL DEFAULT 'عام',
    contractor_price DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    consultant_price DECIMAL(14,4) NOT NULL DEFAULT 0.0000, -- 4 decimals since migration 038 (e.g. 0.075 / 0.128)
    wo_types         VARCHAR(100)  NOT NULL DEFAULT '*',
    is_active        TINYINT(1)    NOT NULL DEFAULT 1,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_contract_items_code (item_code),
    KEY idx_contract_items_category (category),
    KEY idx_contract_items_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. SEC Materials Reference Catalog
CREATE TABLE IF NOT EXISTS sec_materials_catalog (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    material_code VARCHAR(60)   NOT NULL,
    description   VARCHAR(500)  NOT NULL,
    unit          VARCHAR(40)   NOT NULL DEFAULT 'EA',
    unit_price    DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sec_mat_code (material_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. SEC Contracts Reference Table
CREATE TABLE IF NOT EXISTS sec_contracts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contractor_name VARCHAR(200) NOT NULL,
    contractor_code VARCHAR(40)  NOT NULL DEFAULT '',
    contract_no     VARCHAR(60)  NOT NULL,
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sec_contract_no (contract_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Work Order BOQ Items (بيان الأعمال)
CREATE TABLE IF NOT EXISTS wo_boq_items (
    id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id         INT UNSIGNED NOT NULL,
    contract_item_id      INT UNSIGNED NULL DEFAULT NULL,
    item_code             VARCHAR(40)   NOT NULL,
    description           VARCHAR(500)  NOT NULL,
    unit                  VARCHAR(40)   NOT NULL DEFAULT 'EA',
    quantity              DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    contractor_unit_price DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    consultant_unit_price DECIMAL(14,4) NOT NULL DEFAULT 0.0000, -- since migration 038
    contractor_line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    consultant_line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    source                ENUM('manual', 'calc_excel', 'sap', 'rules', 'ocr') NOT NULL DEFAULT 'manual',
    notes                 VARCHAR(500)  NULL DEFAULT NULL,
    created_by            INT UNSIGNED  NOT NULL,
    created_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_wo_boq_order (work_order_id),
    KEY idx_wo_boq_code (item_code),
    CONSTRAINT fk_wo_boq_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_boq_contract_item
        FOREIGN KEY (contract_item_id) REFERENCES contract_items(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT fk_wo_boq_user
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Work Order Documents (المستندات المرفقة)
CREATE TABLE IF NOT EXISTS wo_documents (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    doc_type      ENUM('sketch', 'sap_excel', 'qty_calc_excel', 'materials_list', 'other') NOT NULL DEFAULT 'other',
    original_name VARCHAR(255) NOT NULL,
    stored_name   VARCHAR(255) NOT NULL,
    mime_type     VARCHAR(120) NOT NULL,
    file_size     INT UNSIGNED NOT NULL DEFAULT 0,
    parse_status  ENUM('pending', 'parsed', 'ocr_done', 'failed') NOT NULL DEFAULT 'pending',
    parse_summary TEXT         NULL,
    uploaded_by   INT UNSIGNED NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_docs_order (work_order_id),
    KEY idx_wo_docs_type (work_order_id, doc_type),
    CONSTRAINT fk_wo_docs_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_docs_user
        FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Parsed SAP Materials (المواد / صرفية SAP)
CREATE TABLE IF NOT EXISTS wo_materials (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED  NOT NULL,
    document_id   INT UNSIGNED  NULL DEFAULT NULL,
    material_code VARCHAR(60)   NOT NULL,
    description   VARCHAR(500)  NOT NULL,
    unit          VARCHAR(40)   NOT NULL DEFAULT 'EA',
    disbursed_qty DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    returned_qty  DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    net_qty       DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    unit_cost     DECIMAL(14,2) NULL DEFAULT NULL,  -- NULL = cost missing in source («ناقصة»), migration 004
    notes         VARCHAR(500)  NULL DEFAULT NULL,
    created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_materials_order (work_order_id),
    CONSTRAINT fk_wo_materials_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_materials_doc
        FOREIGN KEY (document_id) REFERENCES wo_documents(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Parsed Quantity Calculation Rows (حساب الكميات)
CREATE TABLE IF NOT EXISTS wo_qty_calc_rows (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED  NOT NULL,
    document_id   INT UNSIGNED  NULL DEFAULT NULL,
    item_code     VARCHAR(40)   NOT NULL,
    description   VARCHAR(500)  NOT NULL,
    unit          VARCHAR(40)   NOT NULL DEFAULT 'EA',
    sketch_qty    DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    calc_qty      DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    notes         VARCHAR(500)  NULL DEFAULT NULL,
    created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_qty_order (work_order_id),
    CONSTRAINT fk_wo_qty_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_qty_doc
        FOREIGN KEY (document_id) REFERENCES wo_documents(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Rules Engine Warnings (التنبيهات والمراجعة)
CREATE TABLE IF NOT EXISTS wo_warnings (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    rule_code     VARCHAR(20)  NOT NULL,
    severity      ENUM('error', 'warning', 'info') NOT NULL DEFAULT 'warning',
    title         VARCHAR(200) NOT NULL,
    message       TEXT         NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_warnings_order (work_order_id),
    CONSTRAINT fk_wo_warnings_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. OCR & Sketch Extraction Results
CREATE TABLE IF NOT EXISTS wo_ocr_results (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id        INT UNSIGNED NOT NULL,
    document_id          INT UNSIGNED NOT NULL,
    engine               VARCHAR(60)  NOT NULL DEFAULT 'native-pdf',
    extracted_text       LONGTEXT     NULL,
    detected_wo_number   VARCHAR(40)  NULL DEFAULT NULL,
    detected_wo_type     VARCHAR(20)  NULL DEFAULT NULL,
    extracted_items_json LONGTEXT     NULL,
    confidence           TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_ocr_order (work_order_id),
    KEY idx_wo_ocr_doc (document_id),
    CONSTRAINT fk_wo_ocr_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_ocr_doc
        FOREIGN KEY (document_id) REFERENCES wo_documents(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default administrator user (admin / admin123)
INSERT IGNORE INTO users (name, username, password_hash)
VALUES (
    'مدير النظام',
    'admin',
    '$2y$10$n.j5nHJBG2fJQnSJpeGUWO.P5ouKVNzYdN.ccFMzlkY2DTU1Gx4cK'
);

-- ----------------------------------------------------------------------------
-- Maayar-Parity & Advanced MI PRO Modules
-- ----------------------------------------------------------------------------

-- 13. Bulk SAP Material Movements (صرفيات SAP المركزية)
CREATE TABLE IF NOT EXISTS sap_movements (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    wo_number     VARCHAR(32)   NOT NULL,
    material_code VARCHAR(60)   NOT NULL,
    description   VARCHAR(500)  NOT NULL,
    unit          VARCHAR(40)   NOT NULL DEFAULT 'EA',
    disbursed_qty DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    returned_qty  DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    net_qty       DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    unit_cost     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    movement_date DATE          NULL DEFAULT NULL,
    created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sap_mov_wo (wo_number),
    KEY idx_sap_mov_date (movement_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. Trench Excavation Rows (جدول طول الحفرية وعدد الكابلات)
CREATE TABLE IF NOT EXISTS wo_trench_rows (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id   INT UNSIGNED  NOT NULL,
    street_layer    VARCHAR(80)   NOT NULL DEFAULT 'إسفلتي رئيسي / فرعي',
    soil_type       VARCHAR(80)   NOT NULL DEFAULT 'عاديه',
    lv_cables       INT UNSIGNED  NOT NULL DEFAULT 0,
    mv_cables       INT UNSIGNED  NOT NULL DEFAULT 0,
    length_m        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    protected_width DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    use_paver       TINYINT(1)    NOT NULL DEFAULT 0,
    paver_source    ENUM('reader','drawing','template','user') NULL DEFAULT NULL COMMENT 'where use_paver came from (migration 090, TrenchCalcEngine::paverSourced)',
    paver_confirmed_by INT        NULL DEFAULT NULL COMMENT 'the user who chose the paver (paver_source = user, migration 090)',
    paver_confirmed_at DATETIME   NULL DEFAULT NULL COMMENT 'when the paver was chosen (migration 090)',
    tile_width      DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    tile_type       VARCHAR(160)  NOT NULL DEFAULT '',
    curbs           TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'R-11 bills curbs 306020012 on this tile row (migration 045)',
    notes           VARCHAR(300)  NULL DEFAULT NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_trench_order (work_order_id),
    CONSTRAINT fk_wo_trench_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14b. Joint boxes «مربع اللحام» (migration 074): the official 2021 quantity model Sheet1 rows 33–37 (street, soil, type
--      HT/LT → depth 0.8/0.65, box width × length, paved width × length); TrenchCalcEngine::accumulateBoxes
CREATE TABLE IF NOT EXISTS wo_trench_boxes (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id   INT UNSIGNED  NOT NULL,
    street_layer    VARCHAR(80)   NOT NULL,
    soil_type       VARCHAR(80)   NOT NULL DEFAULT 'عاديه',
    box_type        VARCHAR(4)    NOT NULL DEFAULT 'HT' COMMENT 'HT = depth 0.80, LT = depth 0.65',
    width_m         DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    length_m        DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    paved_width     DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    paved_length    DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    source_ref      VARCHAR(500)  NULL DEFAULT NULL,
    notes           VARCHAR(300)  NULL DEFAULT NULL,
    created_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_trench_boxes_order (work_order_id),
    CONSTRAINT fk_wo_trench_boxes_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. Site Questions Answers (أسئلة الموقع)
CREATE TABLE IF NOT EXISTS wo_site_answers (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED  NOT NULL,
    question_key  VARCHAR(60)   NOT NULL,
    item_code     VARCHAR(40)   NOT NULL,
    answer        ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    quantity      DECIMAL(12,3) NOT NULL DEFAULT 0.000,
    answered_by   INT UNSIGNED  NOT NULL,
    updated_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wo_site_q (work_order_id, question_key),
    CONSTRAINT fk_wo_site_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_site_user
        FOREIGN KEY (answered_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. Recorded Audit Decisions on Warnings (سجّل قراراً)
CREATE TABLE IF NOT EXISTS wo_decisions (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    rule_code     VARCHAR(20)  NOT NULL,
    decision_note TEXT         NOT NULL,
    user_id       INT UNSIGNED NOT NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_decisions_order (work_order_id),
    CONSTRAINT fk_wo_decisions_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_decisions_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. Approved Version Snapshots (الإصدارات المعتمدة)
CREATE TABLE IF NOT EXISTS wo_versions (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id    INT UNSIGNED  NOT NULL,
    version_no       INT UNSIGNED  NOT NULL,
    contractor_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    consultant_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    items_count      INT UNSIGNED  NOT NULL DEFAULT 0,
    approved_by      INT UNSIGNED  NOT NULL,
    note             TEXT          NULL,
    approved_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_wo_versions_order (work_order_id),
    CONSTRAINT fk_wo_versions_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_versions_user
        FOREIGN KEY (approved_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. Rule-Derived Drawing Counts (كميات محسوبة من الكروكي D-01 .. D-07)
CREATE TABLE IF NOT EXISTS wo_drawing_counts (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id      INT UNSIGNED NOT NULL,
    lv_70_feeders      INT UNSIGNED NOT NULL DEFAULT 0,
    lv_185_feeders     INT UNSIGNED NOT NULL DEFAULT 0,
    lv_300_feeders     INT UNSIGNED NOT NULL DEFAULT 0,
    pillars_count      INT UNSIGNED NOT NULL DEFAULT 0,
    mv_500_joints      INT UNSIGNED NOT NULL DEFAULT 0,
    mv_500_terms       INT UNSIGNED NOT NULL DEFAULT 0,
    mv_tests_count     INT UNSIGNED NOT NULL DEFAULT 0,
    hdd_pipes_json     TEXT         NULL,
    cables_json        TEXT         NULL,
    updated_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wo_draw_order (work_order_id),
    CONSTRAINT fk_wo_draw_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Engineering Excellence & Zero-Compromise Governance Tables
-- ----------------------------------------------------------------------------

-- 19. Immutable Append-Only Audit Events (سجل التدقيق غير القابل للمحو)
CREATE TABLE IF NOT EXISTS audit_events (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id  INT UNSIGNED NULL DEFAULT NULL,
    event_type     VARCHAR(60)  NOT NULL,
    actor_id       INT UNSIGNED NULL DEFAULT NULL,
    actor_role     VARCHAR(30)  NOT NULL DEFAULT 'system',
    before_json    LONGTEXT     NULL,
    after_json     LONGTEXT     NULL,
    reason         TEXT         NULL,
    engine_version VARCHAR(40)  NOT NULL DEFAULT 'MI-PRO-ENG-2026.1',
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_wo (work_order_id, created_at),
    KEY idx_audit_type (event_type),
    CONSTRAINT fk_audit_wo
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,
    CONSTRAINT fk_audit_actor
        FOREIGN KEY (actor_id) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. Financial Lifecycle: Certificate -> Extract -> Collection (الشهادة والمستخلص والتحصيل)
CREATE TABLE IF NOT EXISTS wo_financial_lifecycle (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id      INT UNSIGNED  NOT NULL,
    certificate_no     VARCHAR(80)   NULL DEFAULT NULL,
    certificate_date   DATE          NULL DEFAULT NULL,
    certificate_amount DECIMAL(14,2) NULL DEFAULT NULL,
    extract_no         VARCHAR(80)   NULL DEFAULT NULL,
    extract_date       DATE          NULL DEFAULT NULL,
    extract_amount     DECIMAL(14,2) NULL DEFAULT NULL,
    vat_rate           DECIMAL(5,2)  NOT NULL DEFAULT 15.00,
    deduction_amount   DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    vat_amount         DECIMAL(14,2) NULL DEFAULT NULL,
    net_payable        DECIMAL(14,2) NULL DEFAULT NULL,
    collected_amount   DECIMAL(14,2) NULL DEFAULT NULL,
    collection_date    DATE          NULL DEFAULT NULL,
    collection_status  ENUM('pending','certified','invoiced','partially_collected','collected') NOT NULL DEFAULT 'pending',
    notes              TEXT          NULL,
    updated_by         INT UNSIGNED  NULL DEFAULT NULL,
    updated_at         TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wo_fin_order (work_order_id),
    CONSTRAINT fk_wo_fin_order
        FOREIGN KEY (work_order_id) REFERENCES work_orders(id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_wo_fin_user
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. Database Backup & Restore Verification History
CREATE TABLE IF NOT EXISTS backup_runs (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    filename         VARCHAR(255) NOT NULL,
    sha256           CHAR(64)     NOT NULL,
    file_size        INT UNSIGNED NOT NULL DEFAULT 0,
    tables_count     INT UNSIGNED NOT NULL DEFAULT 0,
    restore_verified TINYINT(1)   NOT NULL DEFAULT 0,
    restore_report   TEXT         NULL,
    created_by       INT UNSIGNED NULL DEFAULT NULL,
    created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_backup_user
        FOREIGN KEY (created_by) REFERENCES users(id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
