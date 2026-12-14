<?php
require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/core/components/helpers/handler_transaction_helper.inc.php';
require_once __DIR__ . '/core/components/helpers/voucher_retract_schema_helper.inc.php';


// $dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
// $dotenv->load(); OLD METHOD

try {
    $dotenv = Dotenv\Dotenv::createImmutable('C:/xampp/private/vtrams');
    $dotenv->load();
    $dotenv->required(['DB_HOST', 'DB_NAME', 'DB_CHARSET', 'DB_USERNAME', 'DB_PASSWORD'])->notEmpty();
} catch (Throwable $configError) {
    error_log('Application configuration: ' . $configError->getMessage());
    ini_set('display_errors', '0');
    require __DIR__ . '/routes/system_error.php';
    exit;
}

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
