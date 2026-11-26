-- Development/test data for the claims, complaints and CoPQ APIs.
-- Run after database/migrations/2026_11_17_001_create_claims_complaints_copq.sql.
-- Sample rows are identified by the PM-DEMO prefix and may be re-run safely.

START TRANSACTION;

INSERT INTO tbl_partner (partner_name, customer_code, active)
SELECT 'Postman minta partner', 'PM-DEMO-001', 1
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_partner WHERE customer_code = 'PM-DEMO-001'
);
SET @partner_id = (
    SELECT partner_id FROM tbl_partner WHERE customer_code = 'PM-DEMO-001' ORDER BY partner_id LIMIT 1
);
UPDATE tbl_partner SET active = 1 WHERE partner_id = @partner_id;

INSERT INTO tbl_damage_type (damage_type_name)
VALUES ('PM - Elveszett küldemény')
ON DUPLICATE KEY UPDATE damage_type_id = LAST_INSERT_ID(damage_type_id);
SET @damage_type_id = LAST_INSERT_ID();

INSERT INTO tbl_responsibility_party (company_name)
VALUES ('PM - Teszt alvállalkozó')
ON DUPLICATE KEY UPDATE responsibility_id = LAST_INSERT_ID(responsibility_id);
SET @responsibility_id = LAST_INSERT_ID();

INSERT INTO tbl_exception_code (code, description)
VALUES ('PM-U01', 'Postman mintakód - sérült küldemény')
ON DUPLICATE KEY UPDATE exception_code_id = LAST_INSERT_ID(exception_code_id);
SET @exception_code_id = LAST_INSERT_ID();

INSERT INTO tbl_complaint_status (status_name)
VALUES ('PM - Új')
ON DUPLICATE KEY UPDATE status_id = LAST_INSERT_ID(status_id);
SET @status_id = LAST_INSERT_ID();

INSERT INTO tbl_copq_category (category_name, category_group)
VALUES ('PM - Kárigény', 'PM - Claim')
ON DUPLICATE KEY UPDATE copq_category_id = LAST_INSERT_ID(copq_category_id);
SET @claim_category_id = LAST_INSERT_ID();

INSERT INTO tbl_copq_category (category_name, category_group)
VALUES ('PM - Reklamáció', 'PM - Complaint')
ON DUPLICATE KEY UPDATE copq_category_id = LAST_INSERT_ID(copq_category_id);
SET @complaint_category_id = LAST_INSERT_ID();

INSERT INTO tbl_copq_category (category_name, category_group)
VALUES ('PM - Másodlagos költség', 'PM - Secondary')
ON DUPLICATE KEY UPDATE copq_category_id = LAST_INSERT_ID(copq_category_id);
SET @secondary_category_id = LAST_INSERT_ID();

INSERT INTO tbl_claim_case
    (claim_number, partner_id, awb_number, customer_code, claim_date, shipment_date,
     damage_type_id, responsibility_id, responsibility_percent, amount_huf, note, created_by)
SELECT
    'PM-CL-001', @partner_id, 'PM-AWB-001', 'PM-DEMO-001', '2026-11-03', '2026-11-01',
    @damage_type_id, @responsibility_id, 100.00, 30000.00,
    'Postman teszt kárügy', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_claim_case
    WHERE claim_number = 'PM-CL-001' AND partner_id = @partner_id AND is_deleted = 0
);
SET @claim_id = (
    SELECT claim_id FROM tbl_claim_case
    WHERE claim_number = 'PM-CL-001' AND partner_id = @partner_id AND is_deleted = 0
    ORDER BY claim_id LIMIT 1
);

INSERT INTO tbl_claim_case
    (claim_number, partner_id, awb_number, customer_code, claim_date, shipment_date,
     damage_type_id, responsibility_id, responsibility_percent, amount_huf, note, created_by)
SELECT
    'PM-CL-002', @partner_id, 'PM-AWB-002', 'PM-DEMO-001', '2026-11-08', '2026-11-06',
    @damage_type_id, @responsibility_id, 75.00, 15000.00,
    'Postman teszt kárügy - részleges felelősség', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_claim_case
    WHERE claim_number = 'PM-CL-002' AND partner_id = @partner_id AND is_deleted = 0
);

INSERT INTO tbl_claim_case
    (claim_number, partner_id, awb_number, customer_code, claim_date, shipment_date,
     damage_type_id, responsibility_id, responsibility_percent, amount_huf, note, created_by)
SELECT
    'PM-CL-003', @partner_id, 'PM-AWB-003', 'PM-DEMO-001', '2026-11-14', '2026-11-12',
    @damage_type_id, NULL, NULL, 8000.00,
    'Postman teszt kárügy - felelős még nincs megadva', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_claim_case
    WHERE claim_number = 'PM-CL-003' AND partner_id = @partner_id AND is_deleted = 0
);

INSERT INTO tbl_claim_recovery
    (claim_id, recovery_amount_huf, invoice_number, recovery_date, created_by)
SELECT @claim_id, 5000.00, 'PM-REC-001', '2026-11-10', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_claim_recovery
    WHERE claim_id = @claim_id AND invoice_number = 'PM-REC-001' AND is_deleted = 0
);

INSERT INTO tbl_complaint
    (complaint_number, partner_id, customer_code, awb_number, received_date, closed_date,
     exception_code_id, status_id, compensation_percent, created_by)
SELECT
    'PM-CO-001', @partner_id, 'PM-DEMO-001', 'PM-AWB-002', '2026-11-05', NULL,
    @exception_code_id, @status_id, 50.00, 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_complaint
    WHERE complaint_number = 'PM-CO-001' AND partner_id = @partner_id AND is_deleted = 0
);
SET @complaint_id = (
    SELECT complaint_id FROM tbl_complaint
    WHERE complaint_number = 'PM-CO-001' AND partner_id = @partner_id AND is_deleted = 0
    ORDER BY complaint_id LIMIT 1
);

INSERT INTO tbl_complaint_finance
    (complaint_id, credit_note_number, invoice_number, amount_huf, accounting_date, created_by)
SELECT @complaint_id, 'PM-CN-001', 'PM-INV-001', 12000.00, '2026-11-12', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_complaint_finance
    WHERE complaint_id = @complaint_id AND credit_note_number = 'PM-CN-001' AND is_deleted = 0
);

INSERT INTO tbl_secondary_cost (cost_type, amount_huf, cost_date, note, created_by)
SELECT 'PM_REWORK', 7000.00, '2026-11-15', 'Postman teszt másodlagos költség', 'postman-demo'
WHERE NOT EXISTS (
    SELECT 1 FROM tbl_secondary_cost
    WHERE cost_type = 'PM_REWORK' AND note = 'Postman teszt másodlagos költség' AND is_deleted = 0
);

INSERT INTO tbl_copq_mapping (source_type, source_code, copq_category_id)
VALUES
    ('CLAIM', CAST(@damage_type_id AS CHAR), @claim_category_id),
    ('COMPLAINT', 'PM-U01', @complaint_category_id),
    ('SECONDARY_COST', 'PM_REWORK', @secondary_category_id)
ON DUPLICATE KEY UPDATE copq_category_id = VALUES(copq_category_id);

COMMIT;

SELECT partner_id, partner_name, customer_code
FROM tbl_partner WHERE customer_code = 'PM-DEMO-001';

SELECT damage_type_id, damage_type_name
FROM tbl_damage_type WHERE damage_type_name = 'PM - Elveszett küldemény';

SELECT responsibility_id, company_name
FROM tbl_responsibility_party WHERE company_name = 'PM - Teszt alvállalkozó';

SELECT exception_code_id, code FROM tbl_exception_code WHERE code = 'PM-U01';
SELECT status_id, status_name FROM tbl_complaint_status WHERE status_name = 'PM - Új';

SELECT claim_id, claim_number
FROM tbl_claim_case
WHERE claim_number IN ('PM-CL-001', 'PM-CL-002', 'PM-CL-003') AND is_deleted = 0
ORDER BY claim_number;
SELECT complaint_id, complaint_number FROM tbl_complaint WHERE complaint_number = 'PM-CO-001';
