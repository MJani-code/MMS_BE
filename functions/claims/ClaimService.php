<?php

class ClaimService
{
    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    public function list(array $filters)
    {
        $allowedFilters = ['page', 'limit', 'partnerId', 'damageTypeId', 'from', 'to'];
        if (array_diff(array_keys($filters), $allowedFilters)) {
            throw new InvalidArgumentException('Ismeretlen szűrőparaméter.');
        }
        $page = apiPositiveInteger($filters['page'] ?? null, 'page', 1);
        $limit = min(100, apiPositiveInteger($filters['limit'] ?? null, 'limit', 20));
        $conditions = ['c.is_deleted = 0'];
        $parameters = [];

        foreach ([
            'partnerId' => 'c.partner_id',
            'damageTypeId' => 'c.damage_type_id',
        ] as $key => $column) {
            if (array_key_exists($key, $filters)) {
                $parameters[":$key"] = apiPositiveId($filters[$key], $key);
                $conditions[] = "$column = :$key";
            }
        }

        foreach (['from' => 'c.claim_date >=', 'to' => 'c.claim_date <='] as $key => $condition) {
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
        $count = $this->conn->prepare("SELECT COUNT(*) FROM tbl_claim_case c WHERE $where");
        $count->execute($parameters);
        $total = (int)$count->fetchColumn();

        $sql = "SELECT c.claim_id AS claimId, c.claim_number AS claimNumber,
                       c.partner_id AS partnerId, p.partner_name AS partnerName,
                       c.awb_number AS awbNumber, c.customer_code AS customerCode,
                       c.claim_date AS claimDate, c.shipment_date AS shipmentDate,
                       c.damage_type_id AS damageTypeId, d.damage_type_name AS damageTypeName,
                       c.responsibility_id AS responsibilityId, r.company_name AS responsibilityName,
                       c.responsibility_percent AS responsibilityPercent, c.amount_huf AS amountHuf,
                       c.note, c.created_at AS createdAt, c.updated_at AS updatedAt
                FROM tbl_claim_case c
                JOIN tbl_partner p ON p.partner_id = c.partner_id
                JOIN tbl_damage_type d ON d.damage_type_id = c.damage_type_id
                LEFT JOIN tbl_responsibility_party r ON r.responsibility_id = c.responsibility_id
                WHERE $where
                ORDER BY c.claim_date DESC, c.claim_id DESC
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

    public function get($claimId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $stmt = $this->conn->prepare(
            "SELECT c.claim_id AS claimId, c.claim_number AS claimNumber,
                    c.partner_id AS partnerId, p.partner_name AS partnerName,
                    c.awb_number AS awbNumber, c.customer_code AS customerCode,
                    c.claim_date AS claimDate, c.shipment_date AS shipmentDate,
                    c.damage_type_id AS damageTypeId, d.damage_type_name AS damageTypeName,
                    c.responsibility_id AS responsibilityId, r.company_name AS responsibilityName,
                    c.responsibility_percent AS responsibilityPercent, c.amount_huf AS amountHuf,
                    c.note, c.created_at AS createdAt, c.created_by AS createdBy,
                    c.updated_at AS updatedAt, c.updated_by AS updatedBy
             FROM tbl_claim_case c
             JOIN tbl_partner p ON p.partner_id = c.partner_id
             JOIN tbl_damage_type d ON d.damage_type_id = c.damage_type_id
             LEFT JOIN tbl_responsibility_party r ON r.responsibility_id = c.responsibility_id
             WHERE c.claim_id = :claimId AND c.is_deleted = 0"
        );
        $stmt->execute([':claimId' => $claimId]);
        $claim = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$claim) {
            throw new OutOfBoundsException('A kárügy nem található.');
        }

        $claim['recoveries'] = $this->getRecoveries($claimId);
        return $claim;
    }

    public function create(array $input, $userId)
    {
        $data = $this->validateClaimInput($input, true);
        $this->validateReferences($data);
        $data['createdBy'] = (string)$userId;

        $stmt = $this->conn->prepare(
            "INSERT INTO tbl_claim_case
                (claim_number, partner_id, awb_number, customer_code, claim_date, shipment_date,
                 damage_type_id, responsibility_id, responsibility_percent, amount_huf, note, created_by)
             VALUES
                (:claimNumber, :partnerId, :awbNumber, :customerCode, :claimDate, :shipmentDate,
                 :damageTypeId, :responsibilityId, :responsibilityPercent, :amountHuf, :note, :createdBy)"
        );
        $stmt->execute($data);
        return $this->get($this->conn->lastInsertId());
    }

    public function update($claimId, array $input, $userId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $this->ensureClaimExists($claimId);
        $data = $this->validateClaimInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $this->validateReferences($data);

        $columns = [
            'claimNumber' => 'claim_number',
            'partnerId' => 'partner_id',
            'awbNumber' => 'awb_number',
            'customerCode' => 'customer_code',
            'claimDate' => 'claim_date',
            'shipmentDate' => 'shipment_date',
            'damageTypeId' => 'damage_type_id',
            'responsibilityId' => 'responsibility_id',
            'responsibilityPercent' => 'responsibility_percent',
            'amountHuf' => 'amount_huf',
            'note' => 'note',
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
        $parameters[':claimId'] = $claimId;

        $stmt = $this->conn->prepare(
            'UPDATE tbl_claim_case SET ' . implode(', ', $sets) . ' WHERE claim_id = :claimId AND is_deleted = 0'
        );
        $stmt->execute($parameters);
        return $this->get($claimId);
    }

    public function delete($claimId, $userId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $this->ensureClaimExists($claimId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_claim_case SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE claim_id = :claimId AND is_deleted = 0'
        );
        $stmt->execute([':updatedBy' => (string)$userId, ':claimId' => $claimId]);
        return ['claimId' => $claimId];
    }

    public function masterData()
    {
        return [
            'partners' => $this->conn->query(
                'SELECT partner_id AS id, partner_name AS name, customer_code AS customerCode
                 FROM tbl_partner WHERE active = 1 ORDER BY partner_name'
            )->fetchAll(PDO::FETCH_ASSOC),
            'damageTypes' => $this->conn->query(
                'SELECT damage_type_id AS id, damage_type_name AS name
                 FROM tbl_damage_type ORDER BY damage_type_name'
            )->fetchAll(PDO::FETCH_ASSOC),
            'responsibilityParties' => $this->conn->query(
                'SELECT responsibility_id AS id, company_name AS name
                 FROM tbl_responsibility_party ORDER BY company_name'
            )->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function createRecovery($claimId, array $input, $userId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $this->ensureClaimExists($claimId);
        $data = $this->validateRecoveryInput($input, true);
        $data['claimId'] = $claimId;
        $data['createdBy'] = (string)$userId;

        $stmt = $this->conn->prepare(
            'INSERT INTO tbl_claim_recovery (claim_id, recovery_amount_huf, invoice_number, recovery_date, created_by)
             VALUES (:claimId, :amountHuf, :invoiceNumber, :recoveryDate, :createdBy)'
        );
        $stmt->execute($data);
        return $this->getRecovery($claimId, $this->conn->lastInsertId());
    }

    public function updateRecovery($claimId, $recoveryId, array $input, $userId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $recoveryId = apiPositiveId($recoveryId, 'recoveryId');
        $this->ensureClaimExists($claimId);
        $this->ensureRecoveryExists($claimId, $recoveryId);
        $data = $this->validateRecoveryInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }

        $columns = ['amountHuf' => 'recovery_amount_huf', 'invoiceNumber' => 'invoice_number', 'recoveryDate' => 'recovery_date'];
        $sets = [];
        $parameters = [];
        foreach ($data as $key => $value) {
            $sets[] = $columns[$key] . ' = :' . $key;
            $parameters[':' . $key] = $value;
        }
        $sets[] = 'updated_by = :updatedBy';
        $sets[] = 'updated_at = CURRENT_TIMESTAMP';
        $parameters[':updatedBy'] = (string)$userId;
        $parameters[':claimId'] = $claimId;
        $parameters[':recoveryId'] = $recoveryId;
        $stmt = $this->conn->prepare(
            'UPDATE tbl_claim_recovery SET ' . implode(', ', $sets) .
            ' WHERE claim_id = :claimId AND recovery_id = :recoveryId AND is_deleted = 0'
        );
        $stmt->execute($parameters);
        return $this->getRecovery($claimId, $recoveryId);
    }

    public function deleteRecovery($claimId, $recoveryId, $userId)
    {
        $claimId = apiPositiveId($claimId, 'claimId');
        $recoveryId = apiPositiveId($recoveryId, 'recoveryId');
        $this->ensureClaimExists($claimId);
        $this->ensureRecoveryExists($claimId, $recoveryId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_claim_recovery SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE claim_id = :claimId AND recovery_id = :recoveryId AND is_deleted = 0'
        );
        $stmt->execute([
            ':updatedBy' => (string)$userId,
            ':claimId' => $claimId,
            ':recoveryId' => $recoveryId,
        ]);
        return ['claimId' => $claimId, 'recoveryId' => $recoveryId];
    }

    private function getRecoveries($claimId)
    {
        $stmt = $this->conn->prepare(
            'SELECT recovery_id AS recoveryId, recovery_amount_huf AS amountHuf,
                    invoice_number AS invoiceNumber, recovery_date AS recoveryDate,
                    created_at AS createdAt, updated_at AS updatedAt
             FROM tbl_claim_recovery WHERE claim_id = :claimId AND is_deleted = 0
             ORDER BY recovery_date DESC, recovery_id DESC'
        );
        $stmt->execute([':claimId' => $claimId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getRecovery($claimId, $recoveryId)
    {
        $stmt = $this->conn->prepare(
            'SELECT recovery_id AS recoveryId, claim_id AS claimId,
                    recovery_amount_huf AS amountHuf, invoice_number AS invoiceNumber,
                    recovery_date AS recoveryDate, created_at AS createdAt, updated_at AS updatedAt
             FROM tbl_claim_recovery
             WHERE claim_id = :claimId AND recovery_id = :recoveryId AND is_deleted = 0'
        );
        $stmt->execute([':claimId' => $claimId, ':recoveryId' => $recoveryId]);
        $recovery = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$recovery) {
            throw new OutOfBoundsException('A továbbterhelés nem található.');
        }
        return $recovery;
    }

    private function ensureClaimExists($claimId)
    {
        $stmt = $this->conn->prepare('SELECT 1 FROM tbl_claim_case WHERE claim_id = :id AND is_deleted = 0');
        $stmt->execute([':id' => $claimId]);
        if (!$stmt->fetchColumn()) {
            throw new OutOfBoundsException('A kárügy nem található.');
        }
    }

    private function ensureRecoveryExists($claimId, $recoveryId)
    {
        $stmt = $this->conn->prepare(
            'SELECT 1 FROM tbl_claim_recovery
             WHERE claim_id = :claimId AND recovery_id = :recoveryId AND is_deleted = 0'
        );
        $stmt->execute([':claimId' => $claimId, ':recoveryId' => $recoveryId]);
        if (!$stmt->fetchColumn()) {
            throw new OutOfBoundsException('A továbbterhelés nem található.');
        }
    }

    private function validateClaimInput(array $input, $requireAll)
    {
        $fields = [
            'claimNumber', 'partnerId', 'awbNumber', 'customerCode', 'claimDate', 'shipmentDate',
            'damageTypeId', 'responsibilityId', 'responsibilityPercent', 'amountHuf', 'note',
        ];
        foreach ($input as $key => $value) {
            if (!in_array($key, $fields, true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        foreach (['claimNumber', 'partnerId', 'claimDate', 'damageTypeId', 'amountHuf'] as $required) {
            if (($requireAll && !array_key_exists($required, $input)) ||
                (array_key_exists($required, $input) && ($input[$required] === null || $input[$required] === ''))) {
                throw new InvalidArgumentException("Hiányzó vagy üres kötelező mező: $required.");
            }
        }
        if ($requireAll) {
            foreach (['awbNumber', 'customerCode', 'shipmentDate', 'responsibilityId', 'responsibilityPercent', 'note'] as $optional) {
                $input[$optional] = $input[$optional] ?? null;
            }
        }

        foreach (['claimNumber' => 50, 'awbNumber' => 100, 'customerCode' => 50] as $key => $maxLength) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                if (!is_string($input[$key]) || strlen(trim($input[$key])) > $maxLength ||
                    ($key === 'claimNumber' && trim($input[$key]) === '')) {
                    throw new InvalidArgumentException("Érvénytelen mező: $key.");
                }
                $input[$key] = trim($input[$key]);
            }
        }
        foreach (['partnerId', 'damageTypeId', 'responsibilityId'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $input[$key] = apiPositiveId($input[$key], $key);
            }
        }
        foreach (['claimDate', 'shipmentDate'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $this->validateDate($input[$key], $key);
            }
        }
        if (array_key_exists('responsibilityPercent', $input) && $input['responsibilityPercent'] !== null) {
            $input['responsibilityPercent'] = $this->validateDecimal($input['responsibilityPercent'], 'responsibilityPercent', 0, 100);
        }
        if (array_key_exists('amountHuf', $input)) {
            $input['amountHuf'] = $this->validateDecimal($input['amountHuf'], 'amountHuf', 0);
        }
        if (array_key_exists('note', $input) && $input['note'] !== null && !is_string($input['note'])) {
            throw new InvalidArgumentException('A note mezőnek szövegnek kell lennie.');
        }

        return $input;
    }

    private function validateRecoveryInput(array $input, $requireAll)
    {
        $fields = ['amountHuf', 'invoiceNumber', 'recoveryDate'];
        foreach ($input as $key => $value) {
            if (!in_array($key, $fields, true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        if ($requireAll && (!array_key_exists('amountHuf', $input) || $input['amountHuf'] === '')) {
            throw new InvalidArgumentException('Hiányzó kötelező mező: amountHuf.');
        }
        if ($requireAll) {
            foreach (['invoiceNumber', 'recoveryDate'] as $optional) {
                $input[$optional] = $input[$optional] ?? null;
            }
        }
        if (array_key_exists('amountHuf', $input)) {
            $input['amountHuf'] = $this->validateDecimal($input['amountHuf'], 'amountHuf', 0);
        }
        if (array_key_exists('invoiceNumber', $input) && $input['invoiceNumber'] !== null &&
            (!is_string($input['invoiceNumber']) || strlen($input['invoiceNumber']) > 50)) {
            throw new InvalidArgumentException('Érvénytelen invoiceNumber.');
        }
        if (array_key_exists('recoveryDate', $input) && $input['recoveryDate'] !== null) {
            $this->validateDate($input['recoveryDate'], 'recoveryDate');
        }
        return $input;
    }

    private function validateReferences(array $data)
    {
        foreach ([
            'partnerId' => ['tbl_partner', 'partner_id', 'active = 1'],
            'damageTypeId' => ['tbl_damage_type', 'damage_type_id', '1 = 1'],
            'responsibilityId' => ['tbl_responsibility_party', 'responsibility_id', '1 = 1'],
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
