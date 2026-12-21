<?php

require __DIR__ . '/../functions/api/ApiSupport.php';
require __DIR__ . '/../functions/intlclaims/IntlClaimService.php';

class ClaimTestDatabase extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
}

function expect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new ClaimTestDatabase();
$db->exec("
    CREATE TABLE tbl_intl_claim_case (
        intl_claim_id INTEGER PRIMARY KEY AUTOINCREMENT, protocol_seq INTEGER, protocol_type_id INTEGER,
        protocol_sub_seq INTEGER, protocol_year INTEGER, status TEXT NOT NULL DEFAULT 'open',
        handler_id INTEGER, service_type TEXT, sender_name TEXT, cost_bearer_name TEXT,
        consignee_name TEXT, claimant_type TEXT, awb_number TEXT, folder_path TEXT, sap_code TEXT,
        weight_data NUMERIC, protocol_date TEXT, event_date TEXT, event_date_type_id INTEGER,
        invoice_fulfillment_date TEXT, result_id INTEGER, reason_id INTEGER, investigation_text TEXT,
        amount_huf NUMERIC, amount_eur NUMERIC, exchange_rate NUMERIC, rate_date TEXT, note TEXT,
        finance_handover_date TEXT, finance_note TEXT, epos_invoiced TEXT, finance_status_id INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, created_by TEXT, updated_at TEXT, updated_by TEXT,
        is_deleted INTEGER DEFAULT 0
    );
    CREATE TABLE tbl_intl_claim_document (
        document_id INTEGER PRIMARY KEY AUTOINCREMENT, intl_claim_id INTEGER, document_type_id INTEGER,
        correction_suffix TEXT, full_number TEXT, printed INTEGER, print_order INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, created_by TEXT, updated_at TEXT, updated_by TEXT,
        is_deleted INTEGER DEFAULT 0
    );
    CREATE TABLE tbl_intl_claim_liability (
        liability_id INTEGER PRIMARY KEY AUTOINCREMENT, intl_claim_id INTEGER, partner_id INTEGER,
        percent NUMERIC, amount_huf NUMERIC, amount_eur NUMERIC, created_by TEXT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, updated_by TEXT, is_deleted INTEGER DEFAULT 0
    );
    CREATE TABLE tbl_intl_partner (partner_id INTEGER PRIMARY KEY, display_name TEXT, customer_sap_code TEXT, active INTEGER);
    CREATE TABLE tbl_intl_claim_handler (handler_id INTEGER PRIMARY KEY, handler_name TEXT, active INTEGER);
    CREATE TABLE tbl_intl_document_type (document_type_id INTEGER PRIMARY KEY, code TEXT);
    CREATE TABLE tbl_intl_event_date_type (event_date_type_id INTEGER PRIMARY KEY, type_name TEXT);
    CREATE TABLE tbl_intl_investigation_result (result_id INTEGER PRIMARY KEY, short_hu TEXT, short_en TEXT, long_text TEXT);
    CREATE TABLE tbl_intl_investigation_reason (reason_id INTEGER PRIMARY KEY, short_hu TEXT, short_en TEXT, long_text TEXT);
    CREATE TABLE tbl_intl_finance_status (finance_status_id INTEGER PRIMARY KEY, status_name TEXT);
    CREATE TABLE tbl_intl_special_rule (rule_id INTEGER, sap_code TEXT, k_code TEXT, rule_text TEXT);
    CREATE TABLE tbl_intl_exchange_rate (rate_date TEXT PRIMARY KEY, eur_huf NUMERIC);
    CREATE TABLE tbl_intl_protocol_sequence_counter (counter_id INTEGER PRIMARY KEY, last_protocol_seq INTEGER);
    INSERT INTO tbl_intl_partner VALUES (1, 'Partner', 'SAP1', 1);
    INSERT INTO tbl_intl_claim_handler VALUES (1, 'Handler', 1);
    INSERT INTO tbl_intl_document_type VALUES (1, 'N');
    INSERT INTO tbl_intl_event_date_type VALUES (1, 'Event');
    INSERT INTO tbl_intl_investigation_result VALUES (1, 'Result', 'Result', 'Result');
    INSERT INTO tbl_intl_investigation_reason VALUES (1, 'Reason', 'Reason', 'Reason');
    INSERT INTO tbl_intl_exchange_rate VALUES ('2026-12-04', 400);
    INSERT INTO tbl_intl_protocol_sequence_counter VALUES (1, 21);
");

$service = new IntlClaimService($db);
$input = [
    'protocolTypeId' => 1, 'protocolYear' => 2026, 'handlerId' => 1, 'serviceType' => 'EXP',
    'senderName' => 'Partner', 'costBearerName' => 'Partner', 'consigneeName' => 'Recipient',
    'claimantType' => 'Feladó / Shipper', 'awbNumber' => 'AWB1', 'protocolDate' => '2026-12-04',
    'eventDate' => '2026-12-04', 'eventDateTypeId' => 1, 'resultId' => 1, 'reasonId' => 1,
    'amountHuf' => 400, 'documents' => [['documentTypeId' => 1]],
];
$claim = $service->create($input, 'test');
$id = $claim['intlClaimId'];
expect($claim['status'] === 'open' && $claim['protocolSeq'] === null, 'New claim must be unnumbered and open');
expect($claim['documents'][0]['fullNumber'] === null, 'Draft document must be unnumbered');
expect((int)$db->query('SELECT last_protocol_seq FROM tbl_intl_protocol_sequence_counter')->fetchColumn() === 21, 'Create must not consume a number');

$secondInput = $input;
$secondInput['awbNumber'] = 'AWB2';
$secondInput['documents'] = [];
$secondClaim = $service->create($secondInput, 'test');
$secondDocument = $service->createDocument($secondClaim['intlClaimId'], ['documentTypeId' => 1], 'test');
expect($secondDocument['fullNumber'] === null, 'Documents added before handover must be unnumbered');

$documentId = $claim['documents'][0]['documentId'];
$document = $service->updateDocument($id, $documentId, ['correctionSuffix' => 'JAV'], 'test');
expect($document['fullNumber'] === null, 'Editing a draft must not assign a number');
$claim = $service->update($id, ['status' => 'done'], 'test');
expect($claim['protocolSeq'] === null, 'Other statuses must not assign a number');

$db->exec("CREATE TRIGGER fail_numbering BEFORE UPDATE OF full_number ON tbl_intl_claim_document BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    $service->update($id, ['status' => 'finance_handover'], 'test');
    throw new RuntimeException('Expected numbering failure');
} catch (PDOException $exception) {
    expect(strpos($exception->getMessage(), 'test failure') !== false, 'Unexpected database error');
}
expect((int)$db->query('SELECT last_protocol_seq FROM tbl_intl_protocol_sequence_counter')->fetchColumn() === 21, 'Failed handover must roll back the counter');
$claim = $service->get($id);
expect($claim['status'] === 'done' && $claim['protocolSeq'] === null, 'Failed handover must roll back the claim');
$db->exec('DROP TRIGGER fail_numbering');

$claim = $service->update($id, ['status' => 'finance_handover'], 'test');
expect((int)$claim['protocolSeq'] === 22, 'Handover must assign the next number');
expect($claim['documents'][0]['fullNumber'] === 'N22/2026/JAV', 'Handover must number existing documents');
$service->update($id, ['status' => 'open'], 'test');
$claim = $service->update($id, ['status' => 'finance_handover'], 'test');
expect((int)$claim['protocolSeq'] === 22, 'Repeated handover must retain the number');
expect((int)$db->query('SELECT last_protocol_seq FROM tbl_intl_protocol_sequence_counter')->fetchColumn() === 22, 'Repeated handover must not advance the counter');

$secondClaim = $service->update($secondClaim['intlClaimId'], ['status' => 'finance_handover'], 'test');
expect((int)$secondClaim['protocolSeq'] === 23, 'Each handed-over claim must get its own number');
expect($secondClaim['documents'][0]['fullNumber'] === 'N23/2026', 'Handover must number documents added later');

$document = $service->createDocument($id, ['documentTypeId' => 1, 'correctionSuffix' => 'J'], 'test');
expect($document['fullNumber'] === 'N22/2026/J', 'Later documents must use the assigned number');
try {
    $service->update($id, ['status' => 'invalid'], 'test');
    throw new RuntimeException('Invalid status was accepted');
} catch (InvalidArgumentException $exception) {
}

echo "International claim status tests passed\n";
