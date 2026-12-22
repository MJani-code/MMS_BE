<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../lib/NotificationGenerator.php';

$logger = new Monolog\Logger('email-status-subscriptions-test');
$logger->pushHandler(new Monolog\Handler\NullHandler());

function expectEmailStatusSubscription($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("
    CREATE TABLE users (
        id INTEGER PRIMARY KEY,
        email TEXT,
        role_id INTEGER,
        company_id INTEGER,
        deleted INTEGER
    );
    CREATE TABLE notification_subscriptions (
        user_id INTEGER,
        notification_name TEXT,
        is_subscribed INTEGER
    );
    CREATE TABLE notification_status_subscriptions (
        user_id INTEGER,
        status_id INTEGER
    );
");
$db->exec("
    INSERT INTO users VALUES
        (1, 'legacy@example.com', 1, 10, 0),
        (2, 'status-10@example.com', 1, 10, 0),
        (3, 'global-status-10@example.com', 1, 20, 0),
        (4, 'no-status@example.com', 1, 10, 0),
        (5, 'other-company@example.com', 1, 20, 0);
    INSERT INTO notification_subscriptions VALUES
        (1, 'sendStatusChangeEmail', 1),
        (2, 'sendStatusChangeEmail', 1),
        (3, 'getStatusChangeEmailFromAnyCompany', 1),
        (4, 'sendStatusChangeEmail', 1),
        (5, 'sendStatusChangeEmail', 1);
    INSERT INTO notification_status_subscriptions VALUES
        (1, 10),
        (2, 20),
        (3, 10),
        (5, 10);
");

$generator = new NotificationGenerator($db);
$method = new ReflectionMethod(NotificationGenerator::class, 'getSubscribedUsersByCompanyId');
$method->setAccessible(true);
$recipients = static function ($statusId) use ($method, $generator) {
    $users = $method->invoke(
        $generator,
        10,
        'sendStatusChangeEmail',
        'getStatusChangeEmailFromAnyCompany',
        $statusId
    );
    $ids = array_map('intval', array_column($users, 'id'));
    sort($ids);
    return $ids;
};

expectEmailStatusSubscription($recipients(10) === [1, 3], 'Status 10 should include only its subscribed users, including company-independent subscribers');
expectEmailStatusSubscription($recipients(20) === [2], 'Status 20 should include only its subscribed user');
expectEmailStatusSubscription($recipients(0) === [], 'A missing task status must not fall back to all subscribers');

echo "Email status subscription tests passed\n";
