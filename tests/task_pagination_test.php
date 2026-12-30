<?php

$source = file_get_contents(__DIR__ . '/../api/task/getTask.php');
$start = strpos($source, 'class FilterTask');
$end = strpos($source, "\n\$tokenRow =", $start);
eval(substr($source, $start, $end - $start));

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE tasks (id INTEGER, task_locations_id INTEGER, status_by_exohu_id INTEGER, created_by INTEGER, created_at TEXT)');
$db->exec('CREATE TABLE task_locations (id INTEGER, city TEXT, name TEXT, address TEXT, zip TEXT, comment TEXT, tof_shop_id INTEGER, box_id TEXT)');
$db->exec('CREATE TABLE task_statuses (id INTEGER, name TEXT)');
$db->exec('CREATE TABLE task_dates (task_id INTEGER, planned_delivery_date TEXT, delivery_date TEXT)');
$db->exec('CREATE TABLE users (id INTEGER, first_name TEXT, last_name TEXT)');
$db->exec('CREATE TABLE task_priorities (task_id INTEGER, priority_id INTEGER)');
$db->exec('CREATE TABLE task_lockers (task_id INTEGER, deleted INTEGER, serial TEXT, brand TEXT, type TEXT, tof_shop_id INTEGER)');
$db->exec('CREATE TABLE task_types (task_id INTEGER, deleted INTEGER, type_id INTEGER)');
$db->exec('CREATE TABLE task_type_details (id INTEGER, name TEXT)');
$db->exec('CREATE TABLE task_responsibles (task_id INTEGER, deleted INTEGER, company_id INTEGER)');
$db->exec('CREATE TABLE companies (id INTEGER, name TEXT)');
$db->exec("INSERT INTO task_statuses VALUES (1, 'Open'), (2, 'Closed')");
for ($id = 1; $id <= 32; $id++) {
    $db->exec("INSERT INTO tasks VALUES ($id, $id, 1, 1, '2026-01-01')");
    $db->exec("INSERT INTO task_locations (id, city) VALUES ($id, 'Same city')");
    $db->exec("INSERT INTO task_priorities VALUES ($id, 3)");
    $db->exec("INSERT INTO task_dates VALUES ($id, '2026-01-01', '2026-01-01'), ($id, '2026-02-01', '2026-02-01')");
}
$db->exec("INSERT INTO tasks VALUES (33, 33, 2, 1, '2026-01-01')");
$db->exec("INSERT INTO task_locations (id, city) VALUES (33, 'Other city')");

$auth = new class {
    public function authenticate($permission)
    {
        return ['status' => 200, 'data' => (object)['companyId' => 1, 'permissions' => [17]]];
    }
};
$response = [];
$pagination = new ReflectionMethod(FilterTask::class, 'getPaginatedTaskIds');
$dateBoundary = new ReflectionMethod(FilterTask::class, 'dateBoundary');
$pages = [];
for ($page = 1; $page <= 4; $page++) {
    $service = new FilterTask($db, $response, $auth, '', '', '', '', 1, 10, $page, null, ['priorityId' => [3]], 'hu', 'city', false);
    $pages[] = $pagination->invoke($service, 1, [17]);
}
$ids = array_merge(...$pages);
check($ids === range(32, 1), 'Filtered sorted pages must contain every task exactly once.');
check($dateBoundary->invoke($service, '2026-01-02T13:45', false) === '2026-01-02 13:45', 'Datetime precision must be preserved.');
check($dateBoundary->invoke($service, '2026-01-02', true) === '2026-01-02 23:59:59', 'Date-only end boundary must include the whole day.');

$service = new FilterTask($db, $response, $auth, '', '', '', '');
$counts = $service->getStatusCounts();
check($counts['status'] === 200, 'Status count query failed.');
check((int)$counts['data'][0]['count'] === 32 && (int)$counts['data'][1]['count'] === 1, 'Counts must include all matches, not just one page.');

$db->sqliteCreateFunction('CONCAT', fn(...$parts) => implode('', $parts));
$sqliteAdapter = new class($db) {
    private $db;
    public function __construct($db) { $this->db = $db; }
    public function prepare($sql)
    {
        $sql = str_replace("ESCAPE '\\\\'", "ESCAPE '\\'", $sql);
        $sql = str_replace(
            ['LEFT(u.last_name, 1)', 'LEFT(u.first_name, 1)'],
            ['SUBSTR(u.last_name, 1, 1)', 'SUBSTR(u.first_name, 1, 1)'],
            $sql
        );
        return $this->db->prepare($sql);
    }
};
$service = new FilterTask($sqliteAdapter, $response, $auth, '', '', '', '', null, null, null, 'Same city');
$counts = $service->getStatusCounts();
check($counts['status'] === 200 && count($counts['data']) === 1 && (int)$counts['data'][0]['count'] === 32, 'Search counts must include every matching page.');
$pages = [];
for ($page = 1; $page <= 4; $page++) {
    $service = new FilterTask($sqliteAdapter, $response, $auth, '', '', '', '', 1, 10, $page, 'Same city', ['priorityId' => [3]], 'hu', 'city', false);
    $pages[] = $pagination->invoke($service, 1, [17]);
}
check(array_merge(...$pages) === range(32, 1), 'Search, filtering and sorting together must not skip or duplicate tasks.');
echo "Task pagination tests passed.\n";
