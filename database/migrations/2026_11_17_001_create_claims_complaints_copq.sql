CREATE TABLE tbl_partner
(
    partner_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    partner_name VARCHAR(200) NOT NULL,
    customer_code VARCHAR(50) NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    KEY idx_partner_active_name (active, partner_name),
    KEY idx_partner_customer_code (customer_code)
) COMMENT='Ügyfél és partner törzstábla.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_damage_type
(
    damage_type_id INT AUTO_INCREMENT PRIMARY KEY,
    damage_type_name VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    UNIQUE KEY uq_damage_type_name (damage_type_name)
) COMMENT='Kártérítési események típusai.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_responsibility_party
(
    responsibility_id INT AUTO_INCREMENT PRIMARY KEY,
    company_name VARCHAR(200) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    UNIQUE KEY uq_responsibility_company_name (company_name)
) COMMENT='A károkért felelős szervezetek törzse.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_claim_case
(
    claim_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    claim_number VARCHAR(50) NOT NULL,
    partner_id BIGINT NOT NULL,
    awb_number VARCHAR(100) NULL,
    customer_code VARCHAR(50) NULL,
    claim_date DATE NOT NULL,
    shipment_date DATE NULL,
    damage_type_id INT NOT NULL,
    responsibility_id INT NULL,
    responsibility_percent DECIMAL(8,2) NULL,
    amount_huf DECIMAL(18,2) NOT NULL,
    note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    is_deleted BOOLEAN NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_claim_partner FOREIGN KEY (partner_id) REFERENCES tbl_partner(partner_id),
    CONSTRAINT fk_claim_damage_type FOREIGN KEY (damage_type_id) REFERENCES tbl_damage_type(damage_type_id),
    CONSTRAINT fk_claim_responsibility FOREIGN KEY (responsibility_id) REFERENCES tbl_responsibility_party(responsibility_id),
    CONSTRAINT chk_claim_responsibility_percent CHECK (responsibility_percent IS NULL OR responsibility_percent BETWEEN 0 AND 100),
    KEY idx_claim_number (claim_number),
    KEY idx_claim_date (claim_date, is_deleted),
    KEY idx_claim_partner (partner_id, is_deleted),
    KEY idx_claim_damage_type (damage_type_id, is_deleted)
) COMMENT='Kártérítési ügyek operatív nyilvántartása.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_claim_recovery
(
    recovery_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    claim_id BIGINT NOT NULL,
    recovery_amount_huf DECIMAL(18,2) NOT NULL,
    invoice_number VARCHAR(50) NULL,
    recovery_date DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    is_deleted BOOLEAN NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_recovery_claim FOREIGN KEY (claim_id) REFERENCES tbl_claim_case(claim_id),
    KEY idx_recovery_claim (claim_id, is_deleted),
    KEY idx_recovery_date (recovery_date, is_deleted)
) COMMENT='A felelős felek felé továbbterhelt kártérítések.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_exception_code
(
    exception_code_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL,
    description VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    UNIQUE KEY uq_exception_code (code)
) COMMENT='Reklamációs kivételkódok.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_complaint_status
(
    status_id INT AUTO_INCREMENT PRIMARY KEY,
    status_name VARCHAR(50) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    UNIQUE KEY uq_complaint_status_name (status_name)
) COMMENT='Reklamációs státuszok törzse.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_complaint
(
    complaint_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    complaint_number VARCHAR(50) NOT NULL,
    partner_id BIGINT NOT NULL,
    customer_code VARCHAR(50) NULL,
    awb_number VARCHAR(100) NULL,
    received_date DATE NOT NULL,
    closed_date DATE NULL,
    exception_code_id INT NOT NULL,
    status_id INT NOT NULL,
    compensation_percent DECIMAL(8,2) NULL,
    finance_handover_date DATE NULL,
    financial_close_date DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    is_deleted BOOLEAN NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_complaint_partner FOREIGN KEY (partner_id) REFERENCES tbl_partner(partner_id),
    CONSTRAINT fk_complaint_exception FOREIGN KEY (exception_code_id) REFERENCES tbl_exception_code(exception_code_id),
    CONSTRAINT fk_complaint_status FOREIGN KEY (status_id) REFERENCES tbl_complaint_status(status_id),
    CONSTRAINT chk_complaint_compensation_percent CHECK (compensation_percent IS NULL OR compensation_percent BETWEEN 0 AND 100),
    KEY idx_complaint_number (complaint_number),
    KEY idx_complaint_received_date (received_date, is_deleted),
    KEY idx_complaint_partner (partner_id, is_deleted),
    KEY idx_complaint_status (status_id, is_deleted)
) COMMENT='Reklamációs ügyek operatív nyilvántartása.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_complaint_finance
(
    finance_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    complaint_id BIGINT NOT NULL,
    credit_note_number VARCHAR(50) NULL,
    invoice_number VARCHAR(50) NULL,
    amount_huf DECIMAL(18,2) NOT NULL,
    accounting_date DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    is_deleted BOOLEAN NOT NULL DEFAULT FALSE,
    CONSTRAINT fk_complaint_finance FOREIGN KEY (complaint_id) REFERENCES tbl_complaint(complaint_id),
    KEY idx_finance_complaint (complaint_id, is_deleted),
    KEY idx_finance_accounting_date (accounting_date, is_deleted)
) COMMENT='Reklamációk pénzügyi következményei és jóváírásai.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_copq_category
(
    copq_category_id INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL,
    category_group VARCHAR(50) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    UNIQUE KEY uq_copq_category_name_group (category_name, category_group)
) COMMENT='A CoPQ riport kategóriái.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_copq_mapping
(
    mapping_id INT AUTO_INCREMENT PRIMARY KEY,
    source_type VARCHAR(50) NOT NULL COMMENT 'CLAIM, COMPLAINT vagy SECONDARY_COST',
    source_code VARCHAR(50) NOT NULL COMMENT 'Kártípus-azonosító, kivételkód vagy költségtípus',
    copq_category_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    CONSTRAINT fk_mapping_category FOREIGN KEY (copq_category_id) REFERENCES tbl_copq_category(copq_category_id),
    UNIQUE KEY uq_mapping_source (source_type, source_code),
    KEY idx_mapping_category (copq_category_id)
) COMMENT='Forráskódok megfeleltetése CoPQ kategóriáknak.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE tbl_secondary_cost
(
    secondary_cost_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    cost_type VARCHAR(100) NOT NULL,
    amount_huf DECIMAL(18,2) NOT NULL,
    cost_date DATE NOT NULL,
    note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(100) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    updated_by VARCHAR(100) NULL,
    is_deleted BOOLEAN NOT NULL DEFAULT FALSE,
    KEY idx_secondary_cost_date (cost_date, is_deleted),
    KEY idx_secondary_cost_type (cost_type, is_deleted)
) COMMENT='Másodlagos CoPQ költségek.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
