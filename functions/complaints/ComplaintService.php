<?php

class ComplaintService
{
    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    public function list(array $filters)
    {
        $allowedFilters = ['page', 'limit', 'partnerId', 'statusId', 'exceptionCodeId', 'from', 'to'];
        if (array_diff(array_keys($filters), $allowedFilters)) {
            throw new InvalidArgumentException('Ismeretlen szűrőparaméter.');
        }
        $page = apiPositiveInteger($filters['page'] ?? null, 'page', 1);
        $limit = min(100, apiPositiveInteger($filters['limit'] ?? null, 'limit', 20));
        $conditions = ['c.is_deleted = 0'];
        $parameters = [];
        foreach ([
            'partnerId' => 'c.partner_id',
            'statusId' => 'c.status_id',
            'exceptionCodeId' => 'c.exception_code_id',
        ] as $key => $column) {
            if (array_key_exists($key, $filters)) {
                $parameters[":$key"] = apiPositiveId($filters[$key], $key);
                $conditions[] = "$column = :$key";
            }
        }
        foreach (['from' => 'c.received_date >=', 'to' => 'c.received_date <='] as $key => $condition) {
            if (array_key_exists($key, $filters)) {
                $this->validateDate($filters[$key], $key);
                $conditions[] = "$condition :$key";
                $parameters[":$key"] = $filters[$key];
            }
        }
        if (!empty($filters['from']) && !empty($filters['to']) && $filters['from'] > $filters['to']) {
            throw new InvalidArgumentException('A from dátum nem lehet későbbi a to dátumnál.');
        }

        $where = implode(' AND ', $conditions);
        $count = $this->conn->prepare("SELECT COUNT(*) FROM tbl_complaint c WHERE $where");
        $count->execute($parameters);
        $total = (int)$count->fetchColumn();

        $sql = "SELECT c.complaint_id AS complaintId, c.complaint_number AS complaintNumber,
                       c.partner_id AS partnerId, p.partner_name AS partnerName,
                       c.customer_code AS customerCode, c.awb_number AS awbNumber,
                       c.received_date AS receivedDate, c.closed_date AS closedDate,
                       c.exception_code_id AS exceptionCodeId, e.code AS exceptionCode,
                       c.status_id AS statusId, s.status_name AS statusName,
                       c.compensation_percent AS compensationPercent,
                       c.finance_handover_date AS financeHandoverDate,
                       c.financial_close_date AS financialCloseDate,
                       c.created_at AS createdAt, c.updated_at AS updatedAt
                FROM tbl_complaint c
                JOIN tbl_partner p ON p.partner_id = c.partner_id
                JOIN tbl_exception_code e ON e.exception_code_id = c.exception_code_id
                JOIN tbl_complaint_status s ON s.status_id = c.status_id
                WHERE $where
                ORDER BY c.received_date DESC, c.complaint_id DESC
                LIMIT :limit OFFSET :offset";
        $stmt = $this->conn->prepare($sql);
        foreach ($parameters as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $limit, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
        ];
    }

    public function get($complaintId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $stmt = $this->conn->prepare(
            "SELECT c.complaint_id AS complaintId, c.complaint_number AS complaintNumber,
                    c.partner_id AS partnerId, p.partner_name AS partnerName,
                    c.customer_code AS customerCode, c.awb_number AS awbNumber,
                    c.received_date AS receivedDate, c.closed_date AS closedDate,
                    c.exception_code_id AS exceptionCodeId, e.code AS exceptionCode,
                    c.status_id AS statusId, s.status_name AS statusName,
                    c.compensation_percent AS compensationPercent,
                    c.finance_handover_date AS financeHandoverDate,
                    c.financial_close_date AS financialCloseDate,
                    c.created_at AS createdAt, c.created_by AS createdBy,
                    c.updated_at AS updatedAt, c.updated_by AS updatedBy
             FROM tbl_complaint c
             JOIN tbl_partner p ON p.partner_id = c.partner_id
             JOIN tbl_exception_code e ON e.exception_code_id = c.exception_code_id
             JOIN tbl_complaint_status s ON s.status_id = c.status_id
             WHERE c.complaint_id = :complaintId AND c.is_deleted = 0"
        );
        $stmt->execute([':complaintId' => $complaintId]);
        $complaint = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$complaint) {
            throw new OutOfBoundsException('A reklamáció nem található.');
        }
        $complaint['finance'] = $this->getFinance($complaintId);
        return $complaint;
    }

    public function create(array $input, $userId)
    {
        $data = $this->validateComplaintInput($input, true);
        $this->validateReferences($data);
        $data['createdBy'] = (string)$userId;
        $stmt = $this->conn->prepare(
            "INSERT INTO tbl_complaint
                (complaint_number, partner_id, customer_code, awb_number, received_date, closed_date,
                 exception_code_id, status_id, compensation_percent, finance_handover_date,
                 financial_close_date, created_by)
             VALUES
                (:complaintNumber, :partnerId, :customerCode, :awbNumber, :receivedDate, :closedDate,
                 :exceptionCodeId, :statusId, :compensationPercent, :financeHandoverDate,
                 :financialCloseDate, :createdBy)"
        );
        $stmt->execute($data);
        return $this->get($this->conn->lastInsertId());
    }

    public function update($complaintId, array $input, $userId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $this->ensureComplaintExists($complaintId);
        $data = $this->validateComplaintInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $this->validateReferences($data);

        $columns = [
            'complaintNumber' => 'complaint_number',
            'partnerId' => 'partner_id',
            'customerCode' => 'customer_code',
            'awbNumber' => 'awb_number',
            'receivedDate' => 'received_date',
            'closedDate' => 'closed_date',
            'exceptionCodeId' => 'exception_code_id',
            'statusId' => 'status_id',
            'compensationPercent' => 'compensation_percent',
            'financeHandoverDate' => 'finance_handover_date',
            'financialCloseDate' => 'financial_close_date',
        ];
        $sets = [];
        $parameters = [];
        foreach ($data as $key => $value) {
            $sets[] = $columns[$key] . ' = :' . $key;
            $parameters[':' . $key] = $value;
        }
        $sets[] = 'updated_by = :updatedBy';
        $sets[] = 'updated_at = CURRENT_TIMESTAMP';
        $parameters[':updatedBy'] = (string)$userId;
        $parameters[':complaintId'] = $complaintId;
        $stmt = $this->conn->prepare(
            'UPDATE tbl_complaint SET ' . implode(', ', $sets) .
            ' WHERE complaint_id = :complaintId AND is_deleted = 0'
        );
        $stmt->execute($parameters);
        return $this->get($complaintId);
    }

    public function delete($complaintId, $userId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $this->ensureComplaintExists($complaintId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_complaint SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE complaint_id = :complaintId AND is_deleted = 0'
        );
        $stmt->execute([':updatedBy' => (string)$userId, ':complaintId' => $complaintId]);
        return ['complaintId' => $complaintId];
    }

    public function masterData()
    {
        return [
            'partners' => $this->conn->query(
                'SELECT partner_id AS id, partner_name AS name, customer_code AS customerCode
                 FROM tbl_partner WHERE active = 1 ORDER BY partner_name'
            )->fetchAll(PDO::FETCH_ASSOC),
            'exceptionCodes' => $this->conn->query(
                'SELECT exception_code_id AS id, code, description
                 FROM tbl_exception_code ORDER BY code'
            )->fetchAll(PDO::FETCH_ASSOC),
            'statuses' => $this->conn->query(
                'SELECT status_id AS id, status_name AS name
                 FROM tbl_complaint_status ORDER BY status_name'
            )->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function createFinance($complaintId, array $input, $userId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $this->ensureComplaintExists($complaintId);
        $data = $this->validateFinanceInput($input, true);
        $data['complaintId'] = $complaintId;
        $data['createdBy'] = (string)$userId;
        $stmt = $this->conn->prepare(
            'INSERT INTO tbl_complaint_finance
                (complaint_id, credit_note_number, invoice_number, amount_huf, accounting_date, created_by)
             VALUES (:complaintId, :creditNoteNumber, :invoiceNumber, :amountHuf, :accountingDate, :createdBy)'
        );
        $stmt->execute($data);
        return $this->getFinanceRecord($complaintId, $this->conn->lastInsertId());
    }

    public function updateFinance($complaintId, $financeId, array $input, $userId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $financeId = apiPositiveId($financeId, 'financeId');
        $this->ensureComplaintExists($complaintId);
        $this->ensureFinanceExists($complaintId, $financeId);
        $data = $this->validateFinanceInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $columns = [
            'creditNoteNumber' => 'credit_note_number',
            'invoiceNumber' => 'invoice_number',
            'amountHuf' => 'amount_huf',
            'accountingDate' => 'accounting_date',
        ];
        $sets = [];
        $parameters = [];
        foreach ($data as $key => $value) {
            $sets[] = $columns[$key] . ' = :' . $key;
            $parameters[':' . $key] = $value;
        }
        $sets[] = 'updated_by = :updatedBy';
        $sets[] = 'updated_at = CURRENT_TIMESTAMP';
        $parameters[':updatedBy'] = (string)$userId;
        $parameters[':complaintId'] = $complaintId;
        $parameters[':financeId'] = $financeId;
        $stmt = $this->conn->prepare(
            'UPDATE tbl_complaint_finance SET ' . implode(', ', $sets) .
            ' WHERE complaint_id = :complaintId AND finance_id = :financeId AND is_deleted = 0'
        );
        $stmt->execute($parameters);
        return $this->getFinanceRecord($complaintId, $financeId);
    }

    public function deleteFinance($complaintId, $financeId, $userId)
    {
        $complaintId = apiPositiveId($complaintId, 'complaintId');
        $financeId = apiPositiveId($financeId, 'financeId');
        $this->ensureComplaintExists($complaintId);
        $this->ensureFinanceExists($complaintId, $financeId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_complaint_finance SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE complaint_id = :complaintId AND finance_id = :financeId AND is_deleted = 0'
        );
        $stmt->execute([
            ':updatedBy' => (string)$userId,
            ':complaintId' => $complaintId,
            ':financeId' => $financeId,
        ]);
        return ['complaintId' => $complaintId, 'financeId' => $financeId];
    }

    private function getFinance($complaintId)
    {
        $stmt = $this->conn->prepare(
            'SELECT finance_id AS financeId, credit_note_number AS creditNoteNumber,
                    invoice_number AS invoiceNumber, amount_huf AS amountHuf,
                    accounting_date AS accountingDate, created_at AS createdAt,
                    updated_at AS updatedAt
             FROM tbl_complaint_finance WHERE complaint_id = :complaintId AND is_deleted = 0
             ORDER BY accounting_date DESC, finance_id DESC'
        );
        $stmt->execute([':complaintId' => $complaintId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getFinanceRecord($complaintId, $financeId)
    {
        $stmt = $this->conn->prepare(
            'SELECT finance_id AS financeId, complaint_id AS complaintId,
                    credit_note_number AS creditNoteNumber, invoice_number AS invoiceNumber,
                    amount_huf AS amountHuf, accounting_date AS accountingDate,
                    created_at AS createdAt, updated_at AS updatedAt
             FROM tbl_complaint_finance
             WHERE complaint_id = :complaintId AND finance_id = :financeId AND is_deleted = 0'
        );
        $stmt->execute([':complaintId' => $complaintId, ':financeId' => $financeId]);
        $finance = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$finance) {
            throw new OutOfBoundsException('A pénzügyi tétel nem található.');
        }
        return $finance;
    }

    private function ensureComplaintExists($complaintId)
    {
        $stmt = $this->conn->prepare('SELECT 1 FROM tbl_complaint WHERE complaint_id = :id AND is_deleted = 0');
        $stmt->execute([':id' => $complaintId]);
        if (!$stmt->fetchColumn()) {
            throw new OutOfBoundsException('A reklamáció nem található.');
        }
    }

    private function ensureFinanceExists($complaintId, $financeId)
    {
        $stmt = $this->conn->prepare(
            'SELECT 1 FROM tbl_complaint_finance
             WHERE complaint_id = :complaintId AND finance_id = :financeId AND is_deleted = 0'
        );
        $stmt->execute([':complaintId' => $complaintId, ':financeId' => $financeId]);
        if (!$stmt->fetchColumn()) {
            throw new OutOfBoundsException('A pénzügyi tétel nem található.');
        }
    }

    private function validateComplaintInput(array $input, $requireAll)
    {
        $fields = [
            'complaintNumber', 'partnerId', 'customerCode', 'awbNumber', 'receivedDate',
            'closedDate', 'exceptionCodeId', 'statusId', 'compensationPercent',
            'financeHandoverDate', 'financialCloseDate',
        ];
        foreach ($input as $key => $value) {
            if (!in_array($key, $fields, true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        foreach (['complaintNumber', 'partnerId', 'receivedDate', 'exceptionCodeId', 'statusId'] as $required) {
            if (($requireAll && !array_key_exists($required, $input)) ||
                (array_key_exists($required, $input) && ($input[$required] === null || $input[$required] === ''))) {
                throw new InvalidArgumentException("Hiányzó vagy üres kötelező mező: $required.");
            }
        }
        if ($requireAll) {
            foreach (['customerCode', 'awbNumber', 'closedDate', 'compensationPercent', 'financeHandoverDate', 'financialCloseDate'] as $optional) {
                $input[$optional] = $input[$optional] ?? null;
            }
        }
        foreach (['complaintNumber' => 50, 'customerCode' => 50, 'awbNumber' => 100] as $key => $maxLength) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                if (!is_string($input[$key]) || strlen(trim($input[$key])) > $maxLength ||
                    ($key === 'complaintNumber' && trim($input[$key]) === '')) {
                    throw new InvalidArgumentException("Érvénytelen mező: $key.");
                }
                $input[$key] = trim($input[$key]);
            }
        }
        foreach (['partnerId', 'exceptionCodeId', 'statusId'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $input[$key] = apiPositiveId($input[$key], $key);
            }
        }
        foreach (['receivedDate', 'closedDate', 'financeHandoverDate', 'financialCloseDate'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $this->validateDate($input[$key], $key);
            }
        }
        if (array_key_exists('compensationPercent', $input) && $input['compensationPercent'] !== null) {
            $input['compensationPercent'] = $this->validateDecimal($input['compensationPercent'], 'compensationPercent', 0, 100);
        }
        return $input;
    }

    private function validateFinanceInput(array $input, $requireAll)
    {
        $fields = ['creditNoteNumber', 'invoiceNumber', 'amountHuf', 'accountingDate'];
        foreach ($input as $key => $value) {
            if (!in_array($key, $fields, true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        if ($requireAll && (!array_key_exists('amountHuf', $input) || $input['amountHuf'] === '')) {
            throw new InvalidArgumentException('Hiányzó kötelező mező: amountHuf.');
        }
        if ($requireAll) {
            foreach (['creditNoteNumber', 'invoiceNumber', 'accountingDate'] as $optional) {
                $input[$optional] = $input[$optional] ?? null;
            }
        }
        foreach (['creditNoteNumber', 'invoiceNumber'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null &&
                (!is_string($input[$key]) || strlen($input[$key]) > 50)) {
                throw new InvalidArgumentException("Érvénytelen mező: $key.");
            }
        }
        if (array_key_exists('amountHuf', $input)) {
            $input['amountHuf'] = $this->validateDecimal($input['amountHuf'], 'amountHuf', 0);
        }
        if (array_key_exists('accountingDate', $input) && $input['accountingDate'] !== null) {
            $this->validateDate($input['accountingDate'], 'accountingDate');
        }
        return $input;
    }

    private function validateReferences(array $data)
    {
        foreach ([
            'partnerId' => ['tbl_partner', 'partner_id', 'active = 1'],
            'exceptionCodeId' => ['tbl_exception_code', 'exception_code_id', '1 = 1'],
            'statusId' => ['tbl_complaint_status', 'status_id', '1 = 1'],
        ] as $key => [$table, $column, $extra]) {
            if (!array_key_exists($key, $data) || $data[$key] === null) {
                continue;
            }
            $stmt = $this->conn->prepare("SELECT 1 FROM $table WHERE $column = :id AND $extra");
            $stmt->execute([':id' => $data[$key]]);
            if (!$stmt->fetchColumn()) {
                throw new InvalidArgumentException("Érvénytelen hivatkozás: $key.");
            }
        }
    }

    private function validateDate($value, $field)
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException("Érvénytelen dátum: $field.");
        }
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        $errors = DateTime::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("Érvénytelen dátum: $field.");
        }
    }

    private function validateDecimal($value, $field, $min, $max = null)
    {
        if (!is_numeric($value) || (float)$value < $min || ($max !== null && (float)$value > $max)) {
            throw new InvalidArgumentException("Érvénytelen érték: $field.");
        }
        return (string)$value;
    }
}
