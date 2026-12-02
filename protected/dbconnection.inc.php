<?php
require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/core/components/helpers/handler_transaction_helper.inc.php';
require_once __DIR__ . '/core/components/helpers/voucher_retract_schema_helper.inc.php';


$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

$dsn = 'mysql:host=' . $_ENV['DB_HOST']
     . ';dbname=' . $_ENV['DB_NAME']
     . ';charset=' . $_ENV['DB_CHARSET'];

$dbusername = $_ENV['DB_USERNAME'];
$dbpassword = $_ENV['DB_PASSWORD'];

try {
    $pdo = new PDO($dsn, $dbusername, $dbpassword);
    pdo_configure($pdo);
    try {
        voucher_retract_ensure_requests_schema($pdo);
    } catch (Throwable $schemaError) {
        error_log('voucher_retract_requests schema: ' . $schemaError->getMessage());
    }
} catch (PDOException $e) {
    require_once __DIR__ . '/core/components/helpers/sql_error_log_helper.inc.php';
    sql_error_log_record($e, 'protected/dbconnection.inc.php');
    require_once __DIR__ . '/core/components/redirects/redirect_config.inc.php';
    redirect_to_internal('route_404');
}
