<?php

class IntlClaimService
{
    const SERVICE_TYPES = ['EXP', 'IMP', '24H', 'INK', 'ARX', 'ARU'];
    const CLAIMANT_TYPES = ['Feladó / Shipper', 'Címzett / Consignee'];
    const CORRECTION_SUFFIXES = ['', 'JAV', 'J'];
    const NO_AWB_VALUE = 'Melléklet szerint / According to attachment';
    const CLAIM_STATUSES = ['open', 'in_progress', 'done', 'finance_handover', 'closed'];

    private $conn;

    public function __construct(PDO $conn)
    {
        $this->conn = $conn;
    }

    public function list(array $filters)
    {
        $allowedFilters = [
            'page', 'limit', 'handlerId', 'serviceType', 'financeStatusId', 'resultId', 'reasonId',
            'sapCode', 'awbNumber', 'protocolYear', 'from', 'to',
        ];
        if (array_diff(array_keys($filters), $allowedFilters)) {
            throw new InvalidArgumentException('Ismeretlen szűrőparaméter.');
        }
        $page = apiPositiveInteger($filters['page'] ?? null, 'page', 1);
        $limit = min(100, apiPositiveInteger($filters['limit'] ?? null, 'limit', 20));
        $conditions = ['c.is_deleted = 0'];
        $parameters = [];

        foreach ([
            'handlerId' => 'c.handler_id',
            'financeStatusId' => 'c.finance_status_id',
            'resultId' => 'c.result_id',
            'reasonId' => 'c.reason_id',
            'protocolYear' => 'c.protocol_year',
        ] as $key => $column) {
            if (array_key_exists($key, $filters)) {
                $parameters[":$key"] = apiPositiveId($filters[$key], $key);
                $conditions[] = "$column = :$key";
            }
        }
        foreach (['sapCode' => 'c.sap_code', 'awbNumber' => 'c.awb_number'] as $key => $column) {
            if (array_key_exists($key, $filters)) {
                if (!is_string($filters[$key]) || trim($filters[$key]) === '') {
                    throw new InvalidArgumentException("Érvénytelen $key.");
                }
                $parameters[":$key"] = trim($filters[$key]);
                $conditions[] = "$column = :$key";
            }
        }
        if (array_key_exists('serviceType', $filters)) {
            $this->validateEnum($filters['serviceType'], self::SERVICE_TYPES, 'serviceType');
            $parameters[':serviceType'] = $filters['serviceType'];
            $conditions[] = 'c.service_type = :serviceType';
        }
        foreach (['from' => 'c.protocol_date >=', 'to' => 'c.protocol_date <='] as $key => $condition) {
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
        $count = $this->conn->prepare("SELECT COUNT(*) FROM tbl_intl_claim_case c WHERE $where");
        $count->execute($parameters);
        $total = (int)$count->fetchColumn();

        $stmt = $this->conn->prepare(
            $this->caseSelect(
                "(SELECT COALESCE(SUM(l.percent), 0) FROM tbl_intl_claim_liability l
                   WHERE l.intl_claim_id = c.intl_claim_id AND l.is_deleted = 0) AS coveredPercent,
                 EXISTS(SELECT 1 FROM tbl_intl_special_rule s WHERE s.sap_code = c.sap_code) AS hasSpecialRule,"
            ) . " WHERE $where
                ORDER BY c.protocol_date DESC, c.intl_claim_id DESC
                LIMIT :limit OFFSET :offset"
        );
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

    public function get($intlClaimId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $stmt = $this->conn->prepare($this->caseSelect('') . ' WHERE c.intl_claim_id = :id AND c.is_deleted = 0');
        $stmt->execute([':id' => $intlClaimId]);
        $claim = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$claim) {
            throw new OutOfBoundsException('A nemzetközi kárügy nem található.');
        }

        $claim['documents'] = $this->getDocuments($intlClaimId);
        $claim['liabilities'] = $this->getLiabilities($intlClaimId);
        $claim['coveredPercent'] = array_sum(array_column($claim['liabilities'], 'percent'));
        $rules = $this->conn->prepare(
            'SELECT rule_id AS ruleId, k_code AS kCode, rule_text AS ruleText
             FROM tbl_intl_special_rule WHERE sap_code = :sapCode ORDER BY rule_id'
        );
        $rules->execute([':sapCode' => $claim['sapCode']]);
        $claim['specialRules'] = $rules->fetchAll(PDO::FETCH_ASSOC);
        return $claim;
    }

    public function create(array $input, $userId)
    {
        $documents = $input['documents'] ?? [];
        $liabilities = $input['liabilities'] ?? [];
        unset($input['documents'], $input['liabilities'], $input['sapCode']);
        if (!is_array($documents) || !is_array($liabilities)) {
            throw new InvalidArgumentException('A documents és a liabilities mezőnek tömbnek kell lennie.');
        }

        $data = $this->validateCaseInput($input, true);
        $data = array_merge($data, $this->resolveSenderData($data['senderName']));
        $this->validateReferences($data);
        $data = array_merge($data, $this->resolveAmounts($data['amountHuf'], $data['amountEur'], $data['rateDate']));
        $documents = array_map(function ($document) {
            return $this->validateDocumentInput(is_array($document) ? $document : [], true);
        }, $documents);
        $liabilities = array_map(function ($liability) {
            return $this->validateLiabilityInput(is_array($liability) ? $liability : [], true);
        }, $liabilities);
        $this->ensurePercentTotal(array_column($liabilities, 'percent'));
        $data['createdBy'] = (string)$userId;

        $this->conn->beginTransaction();
        try {
            $data['protocolSeq'] = null;
            $stmt = $this->conn->prepare(
                "INSERT INTO tbl_intl_claim_case
                    (protocol_seq, protocol_type_id, protocol_sub_seq, protocol_year, handler_id, service_type, sender_name,
                     cost_bearer_name, consignee_name, claimant_type, awb_number, folder_path, sap_code,
                     weight_data, protocol_date, event_date, event_date_type_id, invoice_fulfillment_date,
                     result_id, reason_id, investigation_text, amount_huf, amount_eur, exchange_rate, rate_date, note,
                     finance_handover_date, finance_note, epos_invoiced, finance_status_id, created_by)
                 VALUES
                    (:protocolSeq, :protocolTypeId, :protocolSubSeq, :protocolYear, :handlerId, :serviceType, :senderName,
                     :costBearerName, :consigneeName, :claimantType, :awbNumber, :folderPath, :sapCode,
                     :weightData, :protocolDate, :eventDate, :eventDateTypeId, :invoiceFulfillmentDate,
                     :resultId, :reasonId, :investigationText, :amountHuf, :amountEur, :exchangeRate, :rateDate, :note,
                     :financeHandoverDate, :financeNote, :eposInvoiced, :financeStatusId, :createdBy)"
            );
            $stmt->execute($data);
            $intlClaimId = (int)$this->conn->lastInsertId();

            foreach ($documents as $document) {
                $this->insertDocument($intlClaimId, $data, $document, (string)$userId);
            }
            foreach ($liabilities as $liability) {
                $this->insertLiability($intlClaimId, $liability, $data['amountHuf'], $data['amountEur'], (string)$userId);
            }
            $this->conn->commit();
        } catch (Throwable $exception) {
            $this->conn->rollBack();
            throw $exception;
        }

        return $this->get($intlClaimId);
    }

    public function update($intlClaimId, array $input, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $data = $this->validateCaseInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $this->conn->beginTransaction();
        try {
            $existing = $this->getCaseRow($intlClaimId, true);
            if (array_key_exists('senderName', $data)) {
                $data = array_merge($data, $this->resolveSenderData($data['senderName']));
            }
            $this->validateReferences($data);

            $current = $this->caseRowToInput($existing);
            if (($data['status'] ?? null) === 'finance_handover' && $current['protocolSeq'] === null) {
                $data['protocolSeq'] = $this->allocateProtocolSeq();
                $this->ensureProtocolIsFree($data['protocolSeq']);
            }
            $merged = array_merge($current, $data);
            if (array_key_exists('awbNumber', $data) && $data['awbNumber'] !== $existing['awb_number']) {
                foreach ($this->getDocuments($intlClaimId) as $document) {
                    $this->ensureDocumentIsUnique($data['awbNumber'], $document['documentTypeId'], $document['correctionSuffix'], $document['documentId']);
                }
            }

            $amountsTouched = (bool)array_intersect(['amountHuf', 'amountEur', 'eventDate', 'rateDate'], array_keys($data));
            if ($amountsTouched) {
                $rateDate = $data['rateDate'] ?? $data['eventDate'] ?? $current['rateDate'];
                $huf = $data['amountHuf'] ?? null;
                $eur = $data['amountEur'] ?? null;
                // Ha egyik összeg sem szerepel a kérésben, a meglévő HUF összeg marad az irányadó.
                if ($huf === null && $eur === null) {
                    $huf = $existing['amount_huf'];
                }
                $data = array_merge($data, $this->resolveAmounts($huf, $eur, $rateDate));
            }

            $columns = [
                'protocolTypeId' => 'protocol_type_id', 'protocolSeq' => 'protocol_seq', 'status' => 'status',
                'protocolSubSeq' => 'protocol_sub_seq', 'protocolYear' => 'protocol_year',
                'handlerId' => 'handler_id', 'serviceType' => 'service_type', 'senderName' => 'sender_name',
                'costBearerName' => 'cost_bearer_name', 'consigneeName' => 'consignee_name',
                'claimantType' => 'claimant_type', 'awbNumber' => 'awb_number', 'folderPath' => 'folder_path',
                'sapCode' => 'sap_code', 'weightData' => 'weight_data', 'protocolDate' => 'protocol_date',
                'eventDate' => 'event_date', 'eventDateTypeId' => 'event_date_type_id',
                'invoiceFulfillmentDate' => 'invoice_fulfillment_date', 'resultId' => 'result_id', 'reasonId' => 'reason_id',
                'investigationText' => 'investigation_text', 'amountHuf' => 'amount_huf', 'amountEur' => 'amount_eur',
                'exchangeRate' => 'exchange_rate', 'rateDate' => 'rate_date', 'note' => 'note',
                'financeHandoverDate' => 'finance_handover_date', 'financeNote' => 'finance_note',
                'eposInvoiced' => 'epos_invoiced', 'financeStatusId' => 'finance_status_id',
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
            $parameters[':id'] = $intlClaimId;

            $stmt = $this->conn->prepare(
                'UPDATE tbl_intl_claim_case SET ' . implode(', ', $sets) . ' WHERE intl_claim_id = :id AND is_deleted = 0'
            );
            $stmt->execute($parameters);
            if ($amountsTouched) {
                $this->recalculateLiabilities($intlClaimId, (string)$userId);
            }
            if (array_intersect(['protocolSeq', 'protocolSubSeq', 'protocolYear'], array_keys($data))) {
                $this->renumberDocuments($intlClaimId, $merged, (string)$userId);
            }
            $this->conn->commit();
        } catch (Throwable $exception) {
            $this->conn->rollBack();
            throw $exception;
        }

        return $this->get($intlClaimId);
    }

    public function delete($intlClaimId, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $this->conn->beginTransaction();
        try {
            $this->getCaseRow($intlClaimId, true);
            foreach (['tbl_intl_claim_document', 'tbl_intl_claim_liability', 'tbl_intl_claim_case'] as $table) {
                $stmt = $this->conn->prepare(
                    "UPDATE $table SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
                     WHERE intl_claim_id = :id AND is_deleted = 0"
                );
                $stmt->execute([':updatedBy' => (string)$userId, ':id' => $intlClaimId]);
            }
            $this->conn->commit();
        } catch (Throwable $exception) {
            $this->conn->rollBack();
            throw $exception;
        }
        return ['intlClaimId' => $intlClaimId];
    }

    public function masterData()
    {
        $select = function ($sql) {
            return $this->conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        };
        return [
            'handlers' => $select('SELECT handler_id AS id, handler_name AS name FROM tbl_intl_claim_handler WHERE active = 1 ORDER BY handler_name'),
            'serviceTypes' => self::SERVICE_TYPES,
            'claimantTypes' => self::CLAIMANT_TYPES,
            'correctionSuffixes' => array_values(array_filter(self::CORRECTION_SUFFIXES)),
            'documentTypes' => $select('SELECT document_type_id AS id, code FROM tbl_intl_document_type ORDER BY document_type_id'),
            'investigationResults' => $select(
                'SELECT result_id AS id, short_hu AS shortHu, short_en AS shortEn, long_text AS description
                 FROM tbl_intl_investigation_result ORDER BY result_id'
            ),
            'investigationReasons' => $select(
                'SELECT reason_id AS id, short_hu AS shortHu, short_en AS shortEn, long_text AS description
                 FROM tbl_intl_investigation_reason ORDER BY reason_id'
            ),
            'eventDateTypes' => $select('SELECT event_date_type_id AS id, type_name AS name FROM tbl_intl_event_date_type ORDER BY event_date_type_id'),
            'financeStatuses' => $select('SELECT finance_status_id AS id, status_name AS name FROM tbl_intl_finance_status ORDER BY finance_status_id'),
            'partners' => $select(
                'SELECT partner_id AS id, sort_order AS sortOrder, region_code AS regionCode,
                        customer_sap_code AS customerSapCode, supplier_sap_code AS supplierSapCode,
                        partner_name AS name, display_name AS displayName
                 FROM tbl_intl_partner WHERE active = 1 ORDER BY sort_order, partner_name'
            ),
            'specialRules' => $select(
                'SELECT rule_id AS id, sap_code AS sapCode, k_code AS kCode, cost_bearer_name AS costBearerName,
                        sender_name AS senderName, rule_text AS ruleText
                 FROM tbl_intl_special_rule ORDER BY sap_code, rule_id'
            ),
        ];
    }

    private function resolveSenderData($senderName)
    {
        $stmt = $this->conn->prepare(
            'SELECT display_name AS displayName, customer_sap_code AS customerSapCode
             FROM tbl_intl_partner
             WHERE display_name = :displayName AND active = 1'
        );
        $stmt->execute([':displayName' => $senderName]);
        $partner = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$partner) {
            throw new InvalidArgumentException('Érvénytelen feladó.');
        }

        $sapCode = trim((string)($partner['customerSapCode'] ?? ''));
        if ($sapCode === '' || mb_strlen($sapCode) > 20) {
            throw new InvalidArgumentException('A kiválasztott feladóhoz nincs érvényes customer_sap_code.');
        }

        return [
            'senderName' => $partner['displayName'],
            'sapCode' => $sapCode,
        ];
    }

    public function getNextProtocolSeq()
    {
        $stmt = $this->conn->query(
            'SELECT last_protocol_seq FROM tbl_intl_protocol_sequence_counter WHERE counter_id = 1'
        );
        $lastProtocolSeq = $stmt->fetchColumn();
        if ($lastProtocolSeq === false) {
            throw new RuntimeException('A jegyzőkönyv sorszámláló nincs inicializálva.');
        }
        if ((int)$lastProtocolSeq >= 2147483647) {
            throw new RuntimeException('A jegyzőkönyv sorszámtartománya kimerült.');
        }
        return ['protocolSeq' => (int)$lastProtocolSeq + 1];
    }

    private function allocateProtocolSeq()
    {
        $stmt = $this->conn->prepare(
            'SELECT last_protocol_seq
             FROM tbl_intl_protocol_sequence_counter
             WHERE counter_id = 1
             FOR UPDATE'
        );
        $stmt->execute();
        $lastProtocolSeq = $stmt->fetchColumn();
        if ($lastProtocolSeq === false) {
            throw new RuntimeException('A jegyzőkönyv sorszámláló nincs inicializálva.');
        }
        if ((int)$lastProtocolSeq >= 2147483647) {
            throw new RuntimeException('A jegyzőkönyv sorszámtartománya kimerült.');
        }

        $nextProtocolSeq = (int)$lastProtocolSeq + 1;
        $update = $this->conn->prepare(
            'UPDATE tbl_intl_protocol_sequence_counter
             SET last_protocol_seq = :nextProtocolSeq
             WHERE counter_id = 1 AND last_protocol_seq = :lastProtocolSeq'
        );
        $update->execute([
            ':nextProtocolSeq' => $nextProtocolSeq,
            ':lastProtocolSeq' => (int)$lastProtocolSeq,
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('A jegyzőkönyv sorszámláló frissítése nem sikerült.');
        }
        return $nextProtocolSeq;
    }

    public function listExchangeRates(array $filters)
    {
        if (array_diff(array_keys($filters), ['from', 'to'])) {
            throw new InvalidArgumentException('Ismeretlen szűrőparaméter.');
        }
        $conditions = ['1 = 1'];
        $parameters = [];
        foreach (['from' => 'rate_date >=', 'to' => 'rate_date <='] as $key => $condition) {
            if (array_key_exists($key, $filters)) {
                $this->validateDate($filters[$key], $key);
                $conditions[] = "$condition :$key";
                $parameters[":$key"] = $filters[$key];
            }
        }
        $stmt = $this->conn->prepare(
            'SELECT rate_date AS rateDate, eur_huf AS eurHuf FROM tbl_intl_exchange_rate
             WHERE ' . implode(' AND ', $conditions) . ' ORDER BY rate_date DESC LIMIT 1000'
        );
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveExchangeRate(array $input, $userId)
    {
        foreach ($input as $key => $value) {
            if (!in_array($key, ['rateDate', 'eurHuf'], true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        if (!array_key_exists('rateDate', $input) || !array_key_exists('eurHuf', $input)) {
            throw new InvalidArgumentException('Hiányzó kötelező mező: rateDate vagy eurHuf.');
        }
        $this->validateDate($input['rateDate'], 'rateDate');
        $rate = $this->validateDecimal($input['eurHuf'], 'eurHuf', 0.0001);

        $stmt = $this->conn->prepare(
            'INSERT INTO tbl_intl_exchange_rate (rate_date, eur_huf, created_by) VALUES (:rateDate, :rate, :user)
             ON DUPLICATE KEY UPDATE eur_huf = VALUES(eur_huf), updated_by = VALUES(created_by), updated_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([':rateDate' => $input['rateDate'], ':rate' => $rate, ':user' => (string)$userId]);
        return ['rateDate' => $input['rateDate'], 'eurHuf' => $rate];
    }

    public function createDocument($intlClaimId, array $input, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $document = $this->validateDocumentInput($input, true);
        $this->conn->beginTransaction();
        try {
            $case = $this->caseRowToInput($this->getCaseRow($intlClaimId, true));
            $documentId = $this->insertDocument($intlClaimId, $case, $document, (string)$userId);
            $this->conn->commit();
        } catch (Throwable $exception) {
            $this->conn->rollBack();
            throw $exception;
        }
        return $this->getDocument($intlClaimId, $documentId);
    }

    public function updateDocument($intlClaimId, $documentId, array $input, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $documentId = apiPositiveId($documentId, 'documentId');
        $data = $this->validateDocumentInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $this->conn->beginTransaction();
        try {
            $case = $this->caseRowToInput($this->getCaseRow($intlClaimId, true));
            $current = $this->getDocument($intlClaimId, $documentId);
            $merged = array_merge([
                'documentTypeId' => $current['documentTypeId'],
                'correctionSuffix' => $current['correctionSuffix'],
            ], $data);
            $data['fullNumber'] = $this->buildDocumentNumber($case, $merged['documentTypeId'], $merged['correctionSuffix']);
            $this->ensureDocumentIsUnique($case['awbNumber'], $merged['documentTypeId'], $merged['correctionSuffix'], $documentId);

            $columns = [
                'documentTypeId' => 'document_type_id', 'correctionSuffix' => 'correction_suffix',
                'fullNumber' => 'full_number', 'printed' => 'printed', 'printOrder' => 'print_order',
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
            $parameters[':claimId'] = $intlClaimId;
            $parameters[':documentId'] = $documentId;
            $stmt = $this->conn->prepare(
                'UPDATE tbl_intl_claim_document SET ' . implode(', ', $sets) .
                ' WHERE intl_claim_id = :claimId AND document_id = :documentId AND is_deleted = 0'
            );
            $stmt->execute($parameters);
            $this->conn->commit();
        } catch (Throwable $exception) {
            $this->conn->rollBack();
            throw $exception;
        }
        return $this->getDocument($intlClaimId, $documentId);
    }

    public function deleteDocument($intlClaimId, $documentId, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $documentId = apiPositiveId($documentId, 'documentId');
        $this->getCaseRow($intlClaimId);
        $this->getDocument($intlClaimId, $documentId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_intl_claim_document SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE intl_claim_id = :claimId AND document_id = :documentId AND is_deleted = 0'
        );
        $stmt->execute([':updatedBy' => (string)$userId, ':claimId' => $intlClaimId, ':documentId' => $documentId]);
        return ['intlClaimId' => $intlClaimId, 'documentId' => $documentId];
    }

    public function createLiability($intlClaimId, array $input, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $case = $this->getCaseRow($intlClaimId);
        $liability = $this->validateLiabilityInput($input, true);
        $percents = array_column($this->getLiabilities($intlClaimId), 'percent');
        $percents[] = $liability['percent'];
        $this->ensurePercentTotal($percents);
        $liabilityId = $this->insertLiability($intlClaimId, $liability, $case['amount_huf'], $case['amount_eur'], (string)$userId);
        return $this->getLiability($intlClaimId, $liabilityId);
    }

    public function updateLiability($intlClaimId, $liabilityId, array $input, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $liabilityId = apiPositiveId($liabilityId, 'liabilityId');
        $case = $this->getCaseRow($intlClaimId);
        $current = $this->getLiability($intlClaimId, $liabilityId);
        $data = $this->validateLiabilityInput($input, false);
        if (!$data) {
            throw new InvalidArgumentException('Nincs frissíthető mező.');
        }
        $merged = array_merge(['partnerId' => $current['partnerId'], 'percent' => $current['percent']], $data);

        $percents = [];
        foreach ($this->getLiabilities($intlClaimId) as $other) {
            $percents[] = (int)$other['liabilityId'] === $liabilityId ? $merged['percent'] : $other['percent'];
        }
        $this->ensurePercentTotal($percents);

        $stmt = $this->conn->prepare(
            'UPDATE tbl_intl_claim_liability
             SET partner_id = :partnerId, percent = :percent, amount_huf = :amountHuf, amount_eur = :amountEur,
                 updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE intl_claim_id = :claimId AND liability_id = :liabilityId AND is_deleted = 0'
        );
        $stmt->execute([
            ':partnerId' => $merged['partnerId'],
            ':percent' => $merged['percent'],
            ':amountHuf' => $this->share($case['amount_huf'], $merged['percent'], 0),
            ':amountEur' => $this->share($case['amount_eur'], $merged['percent'], 2),
            ':updatedBy' => (string)$userId,
            ':claimId' => $intlClaimId,
            ':liabilityId' => $liabilityId,
        ]);
        return $this->getLiability($intlClaimId, $liabilityId);
    }

    public function deleteLiability($intlClaimId, $liabilityId, $userId)
    {
        $intlClaimId = apiPositiveId($intlClaimId, 'intlClaimId');
        $liabilityId = apiPositiveId($liabilityId, 'liabilityId');
        $this->getCaseRow($intlClaimId);
        $this->getLiability($intlClaimId, $liabilityId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_intl_claim_liability SET is_deleted = 1, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE intl_claim_id = :claimId AND liability_id = :liabilityId AND is_deleted = 0'
        );
        $stmt->execute([':updatedBy' => (string)$userId, ':claimId' => $intlClaimId, ':liabilityId' => $liabilityId]);
        return ['intlClaimId' => $intlClaimId, 'liabilityId' => $liabilityId];
    }

    private function caseSelect($extraColumns)
    {
        return "SELECT c.intl_claim_id AS intlClaimId, c.protocol_seq AS protocolSeq, c.status,
                       c.protocol_type_id AS protocolTypeId, pt.code AS protocolTypeCode,
                       c.protocol_sub_seq AS protocolSubSeq, c.protocol_year AS protocolYear,
                       c.handler_id AS handlerId, h.handler_name AS handlerName,
                       c.service_type AS serviceType, c.sender_name AS senderName,
                       c.cost_bearer_name AS costBearerName, c.consignee_name AS consigneeName,
                       c.claimant_type AS claimantType, c.awb_number AS awbNumber,
                       c.folder_path AS folderPath, c.sap_code AS sapCode, c.weight_data AS weightData,
                       c.protocol_date AS protocolDate, c.event_date AS eventDate,
                       c.event_date_type_id AS eventDateTypeId, et.type_name AS eventDateTypeName,
                       c.invoice_fulfillment_date AS invoiceFulfillmentDate,
                       c.result_id AS resultId, r.short_hu AS resultShortHu, r.short_en AS resultShortEn,
                       r.long_text AS resultLongText,
                       c.reason_id AS reasonId, rs.short_hu AS reasonShortHu, rs.short_en AS reasonShortEn,
                       rs.long_text AS reasonLongText, c.investigation_text AS investigationText,
                       c.amount_huf AS amountHuf, c.amount_eur AS amountEur,
                       c.exchange_rate AS exchangeRate, c.rate_date AS rateDate, c.note,
                       c.finance_handover_date AS financeHandoverDate, c.finance_note AS financeNote,
                       c.epos_invoiced AS eposInvoiced, c.finance_status_id AS financeStatusId,
                       fs.status_name AS financeStatusName,
                       $extraColumns
                       c.created_at AS createdAt, c.updated_at AS updatedAt
                FROM tbl_intl_claim_case c
                JOIN tbl_intl_claim_handler h ON h.handler_id = c.handler_id
                LEFT JOIN tbl_intl_document_type pt ON pt.document_type_id = c.protocol_type_id
                JOIN tbl_intl_event_date_type et ON et.event_date_type_id = c.event_date_type_id
                JOIN tbl_intl_investigation_result r ON r.result_id = c.result_id
                JOIN tbl_intl_investigation_reason rs ON rs.reason_id = c.reason_id
                LEFT JOIN tbl_intl_finance_status fs ON fs.finance_status_id = c.finance_status_id";
    }

    private function getCaseRow($intlClaimId, $forUpdate = false)
    {
        $stmt = $this->conn->prepare(
            'SELECT * FROM tbl_intl_claim_case WHERE intl_claim_id = :id AND is_deleted = 0' .
            ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $intlClaimId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new OutOfBoundsException('A nemzetközi kárügy nem található.');
        }
        return $row;
    }

    private function caseRowToInput(array $row)
    {
        return [
            'protocolSeq' => $row['protocol_seq'] === null ? null : (int)$row['protocol_seq'],
            'protocolTypeId' => $row['protocol_type_id'] === null ? null : (int)$row['protocol_type_id'],
            'protocolSubSeq' => (int)$row['protocol_sub_seq'],
            'protocolYear' => (int)$row['protocol_year'],
            'awbNumber' => $row['awb_number'],
            'rateDate' => $row['rate_date'],
        ];
    }

    private function getDocuments($intlClaimId)
    {
        $stmt = $this->conn->prepare(
            'SELECT d.document_id AS documentId, d.document_type_id AS documentTypeId, t.code AS documentType,
                    d.correction_suffix AS correctionSuffix, d.full_number AS fullNumber,
                    d.printed, d.print_order AS printOrder, d.created_at AS createdAt, d.updated_at AS updatedAt
             FROM tbl_intl_claim_document d
             JOIN tbl_intl_document_type t ON t.document_type_id = d.document_type_id
             WHERE d.intl_claim_id = :id AND d.is_deleted = 0 ORDER BY d.document_id'
        );
        $stmt->execute([':id' => $intlClaimId]);
        return array_map(function ($row) {
            $row['printed'] = (bool)$row['printed'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function getDocument($intlClaimId, $documentId)
    {
        foreach ($this->getDocuments($intlClaimId) as $document) {
            if ((int)$document['documentId'] === (int)$documentId) {
                return $document;
            }
        }
        throw new OutOfBoundsException('A jegyzőkönyv nem található.');
    }

    private function getLiabilities($intlClaimId)
    {
        $stmt = $this->conn->prepare(
            'SELECT l.liability_id AS liabilityId, l.partner_id AS partnerId, p.display_name AS partnerName,
                    l.percent, l.amount_huf AS amountHuf, l.amount_eur AS amountEur,
                    l.created_at AS createdAt, l.updated_at AS updatedAt
             FROM tbl_intl_claim_liability l
             JOIN tbl_intl_partner p ON p.partner_id = l.partner_id
             WHERE l.intl_claim_id = :id AND l.is_deleted = 0 ORDER BY l.liability_id'
        );
        $stmt->execute([':id' => $intlClaimId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getLiability($intlClaimId, $liabilityId)
    {
        foreach ($this->getLiabilities($intlClaimId) as $liability) {
            if ((int)$liability['liabilityId'] === (int)$liabilityId) {
                return $liability;
            }
        }
        throw new OutOfBoundsException('A felelős fél tétele nem található.');
    }

    private function insertDocument($intlClaimId, array $case, array $document, $userId)
    {
        $this->ensureDocumentIsUnique($case['awbNumber'], $document['documentTypeId'], $document['correctionSuffix'], null);
        $stmt = $this->conn->prepare(
            'INSERT INTO tbl_intl_claim_document
                (intl_claim_id, document_type_id, correction_suffix, full_number, printed, print_order, created_by)
             VALUES (:claimId, :typeId, :suffix, :fullNumber, :printed, :printOrder, :createdBy)'
        );
        $stmt->execute([
            ':claimId' => $intlClaimId,
            ':typeId' => $document['documentTypeId'],
            ':suffix' => $document['correctionSuffix'],
            ':fullNumber' => $this->buildDocumentNumber($case, $document['documentTypeId'], $document['correctionSuffix']),
            ':printed' => $document['printed'],
            ':printOrder' => $document['printOrder'],
            ':createdBy' => $userId,
        ]);
        return (int)$this->conn->lastInsertId();
    }

    private function renumberDocuments($intlClaimId, array $case, $userId)
    {
        $stmt = $this->conn->prepare(
            'UPDATE tbl_intl_claim_document SET full_number = :fullNumber, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE document_id = :id'
        );
        foreach ($this->getDocuments($intlClaimId) as $document) {
            $stmt->execute([
                ':fullNumber' => $this->buildDocumentNumber($case, $document['documentTypeId'], $document['correctionSuffix']),
                ':updatedBy' => $userId,
                ':id' => $document['documentId'],
            ]);
        }
    }

    private function insertLiability($intlClaimId, array $liability, $totalHuf, $totalEur, $userId)
    {
        $stmt = $this->conn->prepare(
            'INSERT INTO tbl_intl_claim_liability (intl_claim_id, partner_id, percent, amount_huf, amount_eur, created_by)
             VALUES (:claimId, :partnerId, :percent, :amountHuf, :amountEur, :createdBy)'
        );
        $stmt->execute([
            ':claimId' => $intlClaimId,
            ':partnerId' => $liability['partnerId'],
            ':percent' => $liability['percent'],
            ':amountHuf' => $this->share($totalHuf, $liability['percent'], 0),
            ':amountEur' => $this->share($totalEur, $liability['percent'], 2),
            ':createdBy' => $userId,
        ]);
        return (int)$this->conn->lastInsertId();
    }

    private function recalculateLiabilities($intlClaimId, $userId)
    {
        $case = $this->getCaseRow($intlClaimId);
        $stmt = $this->conn->prepare(
            'UPDATE tbl_intl_claim_liability
             SET amount_huf = :amountHuf, amount_eur = :amountEur, updated_by = :updatedBy, updated_at = CURRENT_TIMESTAMP
             WHERE liability_id = :id'
        );
        foreach ($this->getLiabilities($intlClaimId) as $liability) {
            $stmt->execute([
                ':amountHuf' => $this->share($case['amount_huf'], $liability['percent'], 0),
                ':amountEur' => $this->share($case['amount_eur'], $liability['percent'], 2),
                ':updatedBy' => $userId,
                ':id' => $liability['liabilityId'],
            ]);
        }
    }

    private function share($total, $percent, $precision)
    {
        return number_format(round((float)$total * (float)$percent / 100, $precision), 2, '.', '');
    }

    private function buildDocumentNumber(array $case, $documentTypeId, $suffix)
    {
        $stmt = $this->conn->prepare('SELECT code FROM tbl_intl_document_type WHERE document_type_id = :id');
        $stmt->execute([':id' => $documentTypeId]);
        $code = $stmt->fetchColumn();
        if ($code === false) {
            throw new InvalidArgumentException('Érvénytelen hivatkozás: documentTypeId.');
        }

        if ($case['protocolSeq'] === null) {
            return null;
        }
        $number = $code . $case['protocolSeq'] . '/' . $case['protocolYear'];
        return $suffix !== '' ? $number . '/' . $suffix : $number;
    }

    private function ensureDocumentIsUnique($awbNumber, $documentTypeId, $suffix, $excludeDocumentId)
    {
        if ($awbNumber === self::NO_AWB_VALUE) {
            return;
        }
        $stmt = $this->conn->prepare(
            'SELECT 1 FROM tbl_intl_claim_document d
             JOIN tbl_intl_claim_case c ON c.intl_claim_id = d.intl_claim_id AND c.is_deleted = 0
             WHERE d.is_deleted = 0 AND c.awb_number = :awb AND d.document_type_id = :typeId
               AND d.correction_suffix = :suffix AND d.document_id <> :excludeId LIMIT 1'
        );
        $stmt->execute([
            ':awb' => $awbNumber,
            ':typeId' => $documentTypeId,
            ':suffix' => $suffix,
            ':excludeId' => $excludeDocumentId ?? 0,
        ]);
        if ($stmt->fetchColumn()) {
            throw new InvalidArgumentException('ISMÉTLŐDÉS: ehhez a fuvarlevélszámhoz már létezik ilyen típusú jegyzőkönyv.');
        }
    }

    private function ensureProtocolIsFree($seq, $excludeId = null)
    {
        $stmt = $this->conn->prepare(
            'SELECT 1 FROM tbl_intl_claim_case
             WHERE protocol_seq = :seq
               AND is_deleted = 0 AND intl_claim_id <> :excludeId LIMIT 1'
        );
        $stmt->execute([':seq' => $seq, ':excludeId' => $excludeId ?? 0]);
        if ($stmt->fetchColumn()) {
            throw new InvalidArgumentException('Ez a jegyzőkönyv sorszám már foglalt.');
        }
    }

    private function ensurePercentTotal(array $percents)
    {
        if (round(array_sum(array_map('floatval', $percents)), 2) > 100) {
            throw new InvalidArgumentException('A felelős felek százalékos aránya együtt nem haladhatja meg a 100%-ot.');
        }
    }

    // A megadott összeg(ek) maradnak, a hiányzót az árfolyam alapján számoljuk (HUF egész, EUR 2 tizedes).
    private function resolveAmounts($amountHuf, $amountEur, $rateDate)
    {
        $stmt = $this->conn->prepare('SELECT eur_huf FROM tbl_intl_exchange_rate WHERE rate_date = :date');
        $stmt->execute([':date' => $rateDate]);
        $rate = $stmt->fetchColumn();
        if ($rate === false) {
            throw new InvalidArgumentException("HIÁNYZIK az EUR árfolyam erre a napra: $rateDate. Adja meg a rateDate mezőt vagy töltse fel az árfolyamot.");
        }

        $huf = $amountHuf !== null ? (float)$amountHuf : 0.0;
        $eur = $amountEur !== null ? (float)$amountEur : 0.0;
        if ($huf <= 0 && $eur <= 0) {
            throw new InvalidArgumentException('Az amountHuf vagy az amountEur megadása kötelező, nullánál nagyobb értékkel.');
        }
        if ($huf <= 0) {
            $huf = round((float)$rate * $eur, 0);
        }
        if ($eur <= 0) {
            $eur = round($huf / (float)$rate, 2);
        }

        return [
            'amountHuf' => number_format($huf, 2, '.', ''),
            'amountEur' => number_format($eur, 2, '.', ''),
            'exchangeRate' => (string)$rate,
            'rateDate' => $rateDate,
        ];
    }

    private function validateCaseInput(array $input, $requireAll)
    {
        if ($requireAll) {
            unset($input['protocolSeq']);
        }
        if (!$requireAll && array_key_exists('protocolSeq', $input)) {
            throw new InvalidArgumentException('A jegyzőkönyv futó sorszáma nem módosítható.');
        }

        $fields = [
            'protocolTypeId', 'protocolSeq', 'protocolSubSeq', 'protocolYear', 'status', 'handlerId', 'serviceType', 'senderName',
            'costBearerName', 'consigneeName', 'claimantType', 'awbNumber', 'folderPath',
            'weightData', 'protocolDate', 'eventDate', 'eventDateTypeId', 'invoiceFulfillmentDate',
            'resultId', 'reasonId', 'investigationText', 'amountHuf', 'amountEur', 'rateDate', 'note',
            'financeHandoverDate', 'financeNote', 'eposInvoiced', 'financeStatusId',
        ];
        foreach ($input as $key => $value) {
            if (!in_array($key, $fields, true)) {
                throw new InvalidArgumentException("Ismeretlen mező: $key.");
            }
        }
        if (array_key_exists('status', $input)) {
            if ($requireAll) {
                throw new InvalidArgumentException('Az új ügy státusza csak nyitott lehet.');
            }
            $this->validateEnum($input['status'], self::CLAIM_STATUSES, 'status');
        }
        $required = [
            'protocolTypeId', 'handlerId', 'serviceType', 'senderName', 'costBearerName', 'consigneeName',
            'claimantType', 'awbNumber', 'protocolDate', 'eventDate', 'eventDateTypeId', 'resultId', 'reasonId',
        ];
        foreach ($required as $key) {
            if (($requireAll && !array_key_exists($key, $input)) ||
                (array_key_exists($key, $input) && ($input[$key] === null || $input[$key] === ''))) {
                throw new InvalidArgumentException("Hiányzó vagy üres kötelező mező: $key.");
            }
        }
        if ($requireAll && !array_key_exists('amountHuf', $input) && !array_key_exists('amountEur', $input)) {
            throw new InvalidArgumentException('Az amountHuf vagy az amountEur megadása kötelező.');
        }

        foreach (['protocolTypeId', 'protocolSeq', 'handlerId', 'eventDateTypeId', 'resultId', 'reasonId', 'financeStatusId'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $input[$key] = apiPositiveId($input[$key], $key);
            }
        }
        if (array_key_exists('protocolSubSeq', $input) && $input['protocolSubSeq'] !== null) {
            if ((!is_int($input['protocolSubSeq']) && !is_string($input['protocolSubSeq'])) ||
                filter_var($input['protocolSubSeq'], FILTER_VALIDATE_INT) === false || (int)$input['protocolSubSeq'] < 0) {
                throw new InvalidArgumentException('Érvénytelen protocolSubSeq.');
            }
            $input['protocolSubSeq'] = (int)$input['protocolSubSeq'];
        }
        foreach (['protocolDate', 'eventDate', 'invoiceFulfillmentDate', 'rateDate', 'financeHandoverDate'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $this->validateDate($input[$key], $key);
            }
        }
        if (array_key_exists('protocolYear', $input) && $input['protocolYear'] !== null) {
            if ((!is_int($input['protocolYear']) && !is_string($input['protocolYear'])) ||
                filter_var($input['protocolYear'], FILTER_VALIDATE_INT) === false ||
                (int)$input['protocolYear'] < 2000 || (int)$input['protocolYear'] > 2100) {
                throw new InvalidArgumentException('Érvénytelen protocolYear.');
            }
            $input['protocolYear'] = (int)$input['protocolYear'];
        }
        if (array_key_exists('serviceType', $input)) {
            $this->validateEnum($input['serviceType'], self::SERVICE_TYPES, 'serviceType');
        }
        if (array_key_exists('claimantType', $input)) {
            $this->validateEnum($input['claimantType'], self::CLAIMANT_TYPES, 'claimantType');
        }
        foreach ([
            'senderName' => 300, 'costBearerName' => 300, 'consigneeName' => 300, 'awbNumber' => 100,
            'folderPath' => 500, 'eposInvoiced' => 100,
        ] as $key => $maxLength) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                if (!is_string($input[$key]) || mb_strlen(trim($input[$key])) > $maxLength ||
                    (in_array($key, ['senderName', 'costBearerName', 'consigneeName', 'awbNumber'], true) && trim($input[$key]) === '')) {
                    throw new InvalidArgumentException("Érvénytelen mező: $key.");
                }
                $input[$key] = trim($input[$key]);
            }
        }
        foreach (['investigationText', 'note', 'financeNote'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null && !is_string($input[$key])) {
                throw new InvalidArgumentException("A $key mezőnek szövegnek kell lennie.");
            }
        }
        foreach (['amountHuf', 'amountEur', 'weightData'] as $key) {
            if (array_key_exists($key, $input) && $input[$key] !== null) {
                $input[$key] = $this->validateDecimal($input[$key], $key, 0);
            }
        }

        if ($requireAll) {
            $input += [
                'protocolSubSeq' => 0, 'senderName' => null, 'folderPath' => null, 'weightData' => null,
                'invoiceFulfillmentDate' => null, 'investigationText' => null, 'amountHuf' => null,
                'amountEur' => null, 'rateDate' => null, 'note' => null, 'financeHandoverDate' => null,
                'financeNote' => null, 'eposInvoiced' => null, 'financeStatusId' => null,
                'protocolYear' => null,
            ];
            $input['protocolSubSeq'] = $input['protocolSubSeq'] ?? 0;
            $input['protocolYear'] = $input['protocolYear'] ?? (int)substr($input['protocolDate'], 0, 4);
            $input['rateDate'] = $input['rateDate'] ?? $input['eventDate'];
        }
        return $input;
    }

    private function validateDocumentInput(array $input, $requireAll)
    {
        foreach ($input as $key => $value) {
            if (!in_array($key, ['documentTypeId', 'correctionSuffix', 'printed', 'printOrder'], true)) {
                throw new InvalidArgumentException("Ismeretlen mező a jegyzőkönyvben: $key.");
            }
        }
        if ($requireAll && !array_key_exists('documentTypeId', $input)) {
            throw new InvalidArgumentException('Hiányzó kötelező mező: documentTypeId.');
        }
        if (array_key_exists('documentTypeId', $input)) {
            $input['documentTypeId'] = apiPositiveId($input['documentTypeId'], 'documentTypeId');
        }
        if (array_key_exists('correctionSuffix', $input)) {
            $input['correctionSuffix'] = $input['correctionSuffix'] ?? '';
            $this->validateEnum($input['correctionSuffix'], self::CORRECTION_SUFFIXES, 'correctionSuffix');
        }
        if (array_key_exists('printed', $input)) {
            if (!is_bool($input['printed'])) {
                throw new InvalidArgumentException('A printed mezőnek logikai értéknek kell lennie.');
            }
            $input['printed'] = (int)$input['printed'];
        }
        if (array_key_exists('printOrder', $input) && $input['printOrder'] !== null) {
            $input['printOrder'] = apiPositiveId($input['printOrder'], 'printOrder');
        }
        if ($requireAll) {
            $input += ['correctionSuffix' => '', 'printed' => 0, 'printOrder' => null];
        }
        return $input;
    }

    private function validateLiabilityInput(array $input, $requireAll)
    {
        foreach ($input as $key => $value) {
            if (!in_array($key, ['partnerId', 'percent'], true)) {
                throw new InvalidArgumentException("Ismeretlen mező a felelős félben: $key.");
            }
        }
        foreach (['partnerId', 'percent'] as $required) {
            if (($requireAll && !array_key_exists($required, $input)) ||
                (array_key_exists($required, $input) && ($input[$required] === null || $input[$required] === ''))) {
                throw new InvalidArgumentException("Hiányzó vagy üres kötelező mező: $required.");
            }
        }
        if (array_key_exists('partnerId', $input)) {
            $input['partnerId'] = apiPositiveId($input['partnerId'], 'partnerId');
            $stmt = $this->conn->prepare('SELECT 1 FROM tbl_intl_partner WHERE partner_id = :id AND active = 1');
            $stmt->execute([':id' => $input['partnerId']]);
            if (!$stmt->fetchColumn()) {
                throw new InvalidArgumentException('Érvénytelen hivatkozás: partnerId.');
            }
        }
        if (array_key_exists('percent', $input)) {
            $input['percent'] = $this->validateDecimal($input['percent'], 'percent', 0, 100);
        }
        return $input;
    }

    private function validateReferences(array $data)
    {
        foreach ([
            'protocolTypeId' => ['tbl_intl_document_type', 'document_type_id', '1 = 1'],
            'handlerId' => ['tbl_intl_claim_handler', 'handler_id', 'active = 1'],
            'eventDateTypeId' => ['tbl_intl_event_date_type', 'event_date_type_id', '1 = 1'],
            'resultId' => ['tbl_intl_investigation_result', 'result_id', '1 = 1'],
            'reasonId' => ['tbl_intl_investigation_reason', 'reason_id', '1 = 1'],
            'financeStatusId' => ['tbl_intl_finance_status', 'finance_status_id', '1 = 1'],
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

    private function validateEnum($value, array $allowed, $field)
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("Érvénytelen érték: $field.");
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
