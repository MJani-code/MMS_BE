<?php

class CopqReportService
{
    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    public function getReport(array $filters)
    {
        if (array_diff(array_keys($filters), ['from', 'to', 'partnerId', 'categoryId'])) {
            throw new InvalidArgumentException('Ismeretlen szűrőparaméter.');
        }
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $this->validateDate($from, 'from');
        $this->validateDate($to, 'to');
        if ($from > $to) {
            throw new InvalidArgumentException('A from dátum nem lehet későbbi a to dátumnál.');
        }

        $conditions = ['report_events.event_date BETWEEN :fromDate AND :toDate'];
        $parameters = [':fromDate' => $from, ':toDate' => $to];
        if (array_key_exists('partnerId', $filters)) {
            $conditions[] = 'report_events.partner_id = :partnerId';
            $parameters[':partnerId'] = apiPositiveId($filters['partnerId'], 'partnerId');
        }
        if (array_key_exists('categoryId', $filters)) {
            $conditions[] = 'report_events.category_id = :categoryId';
            $parameters[':categoryId'] = apiPositiveId($filters['categoryId'], 'categoryId');
        }

        $sql = "SELECT DATE_FORMAT(report_events.event_date, '%Y-%m') AS reportMonth,
                       report_events.category_id AS categoryId,
                       COALESCE(category.category_name, 'Unmapped') AS categoryName,
                       category.category_group AS categoryGroup,
                       report_events.partner_id AS partnerId,
                       partner.partner_name AS partnerName,
                       SUM(CASE WHEN report_events.source_type = 'CLAIM' THEN report_events.amount_huf ELSE 0 END) AS claimAmountHuf,
                       SUM(CASE WHEN report_events.source_type = 'RECOVERY' THEN report_events.amount_huf ELSE 0 END) AS recoveryAmountHuf,
                       SUM(CASE WHEN report_events.source_type = 'COMPLAINT' THEN report_events.amount_huf ELSE 0 END) AS complaintAmountHuf,
                       SUM(CASE WHEN report_events.source_type = 'SECONDARY_COST' THEN report_events.amount_huf ELSE 0 END) AS secondaryCostAmountHuf,
                       SUM(CASE WHEN report_events.source_type = 'RECOVERY' THEN -report_events.amount_huf ELSE report_events.amount_huf END) AS copqAmountHuf,
                       (report_events.category_id IS NOT NULL) AS isMapped
                FROM (
                    SELECT c.claim_date AS event_date, c.partner_id,
                           mapping.copq_category_id AS category_id, 'CLAIM' AS source_type,
                           c.amount_huf AS amount_huf
                    FROM tbl_claim_case c
                    LEFT JOIN tbl_copq_mapping mapping
                      ON mapping.source_type = 'CLAIM'
                     AND mapping.source_code = CAST(c.damage_type_id AS CHAR)
                    WHERE c.is_deleted = 0

                    UNION ALL

                    SELECT recovery.recovery_date AS event_date, c.partner_id,
                           mapping.copq_category_id AS category_id, 'RECOVERY' AS source_type,
                           recovery.recovery_amount_huf AS amount_huf
                    FROM tbl_claim_recovery recovery
                    JOIN tbl_claim_case c ON c.claim_id = recovery.claim_id AND c.is_deleted = 0
                    LEFT JOIN tbl_copq_mapping mapping
                      ON mapping.source_type = 'CLAIM'
                     AND mapping.source_code = CAST(c.damage_type_id AS CHAR)
                    WHERE recovery.is_deleted = 0 AND recovery.recovery_date IS NOT NULL

                    UNION ALL

                    SELECT finance.accounting_date AS event_date, c.partner_id,
                           mapping.copq_category_id AS category_id, 'COMPLAINT' AS source_type,
                           finance.amount_huf AS amount_huf
                    FROM tbl_complaint_finance finance
                    JOIN tbl_complaint c ON c.complaint_id = finance.complaint_id AND c.is_deleted = 0
                    JOIN tbl_exception_code exception_code ON exception_code.exception_code_id = c.exception_code_id
                    LEFT JOIN tbl_copq_mapping mapping
                      ON mapping.source_type = 'COMPLAINT'
                     AND mapping.source_code = exception_code.code
                    WHERE finance.is_deleted = 0 AND finance.accounting_date IS NOT NULL

                    UNION ALL

                    SELECT cost.cost_date AS event_date, NULL AS partner_id,
                           mapping.copq_category_id AS category_id, 'SECONDARY_COST' AS source_type,
                           cost.amount_huf AS amount_huf
                    FROM tbl_secondary_cost cost
                    LEFT JOIN tbl_copq_mapping mapping
                      ON mapping.source_type = 'SECONDARY_COST'
                     AND mapping.source_code = cost.cost_type
                    WHERE cost.is_deleted = 0
                ) AS report_events
                LEFT JOIN tbl_copq_category category ON category.copq_category_id = report_events.category_id
                LEFT JOIN tbl_partner partner ON partner.partner_id = report_events.partner_id
                WHERE " . implode(' AND ', $conditions) . "
                GROUP BY DATE_FORMAT(report_events.event_date, '%Y-%m'),
                         report_events.category_id, category.category_name,
                         category.category_group, report_events.partner_id, partner.partner_name
                ORDER BY reportMonth DESC, categoryName, partnerName";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($parameters);
        return [
            'from' => $from,
            'to' => $to,
            'currency' => 'HUF',
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    private function validateDate($value, $field)
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException("A $field dátum kötelező, YYYY-MM-DD formátumban.");
        }
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        $errors = DateTime::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Érvénytelen dátum: $field.");
        }
    }
}
