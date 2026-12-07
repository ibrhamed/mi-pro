-- MI PRO: مسودة جداول «المعرفة» (المراجع 2026-12-07). **ما اتشغلتش على أي قاعدة** وما اتجربتش.
-- إضافة فقط: مفيش مسح ولا تغيير لأي عمود موجود. التنفيذ كـ migration بمعرفة صاحب القفل، على mipro_test الأول.

-- 1) المادة ← بنودها (نفس الجدول المخطط في MASTER_PROMPT المرحلة 4-أ، زائد العلاقة وأساس العد)
CREATE TABLE material_item_links (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    material_code VARCHAR(20)  NOT NULL DEFAULT '',  -- '' مش NULL، عشان مفتاح التفرد يمنع التكرار
    group_code    VARCHAR(20)  NOT NULL DEFAULT '',
    price_year    SMALLINT     NOT NULL,
    item_code     VARCHAR(20)  NOT NULL DEFAULT '',  -- كود البند في قائمة السنة دي. '' = ملحق مالوش بند
    relation      ENUM('laying','joint','termination','base','install','earthing','survey','accessory') NOT NULL,
    qty_basis     ENUM('per_meter','per_unit','per_site','none') NOT NULL,
    factor        DECIMAL(10,4) NOT NULL DEFAULT 1,
    status        ENUM('active','proposed','conflict','retired') NOT NULL DEFAULT 'proposed',
    source        VARCHAR(255) NOT NULL,   -- ملف + ورقة/خلية، أو قرار المالك بتاريخه
    confirmed_by  INT UNSIGNED NULL,
    confirmed_at  DATETIME     NULL,
    samples       INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_link (material_code, group_code, price_year, relation, item_code),
    KEY ix_material (material_code, price_year, status)
) DEFAULT CHARSET=utf8mb4;

-- 2) كمية لكل مصدر. wo_materials فاضل زي ما هو للمصروف والمرتجع، وده للمصادر التانية.
CREATE TABLE wo_material_quantities (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    material_code VARCHAR(20)  NOT NULL,
    source        ENUM('warehouse_used','drawing','uds','field_confirmed') NOT NULL,
    qty           DECIMAL(14,3) NOT NULL,
    document_id   INT UNSIGNED NULL,
    as_of         DATE         NULL,
    note          VARCHAR(500) NULL,
    entered_by    INT UNSIGNED NULL,
    created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_order (work_order_id, material_code)
) DEFAULT CHARSET=utf8mb4;

-- 3) المعدات ومواقعها (لازم لأي عد per_site: الخلية ومحطتها في حيز واحد = تأريض واحد)
CREATE TABLE wo_equipment (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    work_order_id INT UNSIGNED NOT NULL,
    material_code VARCHAR(20)  NOT NULL,
    site_ref      VARCHAR(40)  NULL,      -- NULL = الموقع غير معروف ← سؤال، مش افتراض
    qty           DECIMAL(14,3) NOT NULL,
    installed     TINYINT(1)   NULL,      -- NULL = غير مؤكد
    source        VARCHAR(255) NOT NULL,
    KEY ix_order (work_order_id)
) DEFAULT CHARSET=utf8mb4;

-- 4) العقد يحدد قائمة الأسعار من البيانات بدل ثابت في الكود
ALTER TABLE sec_contracts
    ADD COLUMN price_year     SMALLINT     NULL,
    ADD COLUMN start_date     DATE         NULL,
    ADD COLUMN end_date       DATE         NULL,
    ADD COLUMN price_list_ref VARCHAR(100) NULL;
