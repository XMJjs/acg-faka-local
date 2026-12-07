<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../migrations/3.5.7-to-3.8.7.php';
require __DIR__ . '/../migrations/payment-profiles.php';

$usage = <<<'HELP'
Usage: php scripts/migrate.php --socket=/absolute/path --database=clone --user=account --prefix=acg_ [--payments=/private/profiles.json | --defer-payments] [--apply]
Without --apply, inspect schema and print the plan without changing data.
Set MIGRATION_DB_PASSWORD in the environment if the local account requires a password.
HELP;

try {
    $arguments = [];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' && count($argv) === 2) {
            echo $usage, "\n";
            exit(0);
        }
        if (!preg_match('/\A--(socket|database|user|prefix|payments)=(.*)\z/s', $argument, $parts)
            && !preg_match('/\A--(apply|defer-payments)\z/', $argument, $parts)) {
            throw new RuntimeException('Unknown argument or missing =value');
        }
        if (isset($arguments[$parts[1]])) {
            throw new RuntimeException('Duplicate argument');
        }
        $arguments[$parts[1]] = $parts[2] ?? true;
    }
    $socket = $arguments['socket'] ?? '';
    $database = $arguments['database'] ?? '';
    $user = $arguments['user'] ?? '';
    $prefix = $arguments['prefix'] ?? null;
    $apply = isset($arguments['apply']);
    $defer = isset($arguments['defer-payments']);
    if (!preg_match('~\A/[^;\x00-\x1f]+\z~', $socket) || @filetype($socket) !== 'socket'
        || !preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $database)
        || in_array(strtolower($database), ['mysql', 'information_schema', 'performance_schema', 'sys'], true)
        || $user === '' || $prefix === null || !preg_match('/\A[A-Za-z0-9_]*\z/', $prefix)
        || ($defer && isset($arguments['payments']))) {
        throw new RuntimeException($usage);
    }
    $installer = file_get_contents(__DIR__ . '/../kernel/Install/Install.sql');
    if ($installer === false || hash('sha256', str_replace("\r\n", "\n", $installer)) !== '6260f83d236c4db5d17942c2db24fe1a4937944d5cd753e4d8f71b6b9f2cfc06') {
        throw new RuntimeException('The installer differs from the reviewed 3.8.7 schema');
    }
    $profiles = readPaymentProfiles($arguments['payments'] ?? null);
    $db = new PDO("mysql:unix_socket=$socket;dbname=$database;charset=utf8mb4", $user, getenv('MIGRATION_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION', SESSION foreign_key_checks=1, SESSION lock_wait_timeout=15");
    if ($apply) {
        $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([hash('sha256', $database . '/' . $prefix)]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration holds the advisory lock');
        }
    }
    $schema = schemaPlan($db, $prefix, $installer);
    [$payments, $unbound] = paymentPlan($db, $prefix, $profiles);
    $missingConfig = missingConfig($db, $prefix);
    printf("%s %s, prefix %s\n", $apply ? 'Applying to' : 'Preview for', $database, var_export($prefix, true));
    foreach ($schema as $ddl) {
        echo $ddl, ";\n";
    }
    foreach ($missingConfig as $key => $default) {
        echo "Add missing config $key = ", json_encode($default, JSON_UNESCAPED_UNICODE), "\n";
    }
    foreach ($payments as [$profile, $profileId, $ids]) {
        printf("%s payment profile for %s and bind channels %s\n", $profileId === 0 ? 'Create' : 'Reuse', $profile->handle, implode(', ', $ids));
    }
    if ($unbound !== []) {
        printf("Unbound payment channels: %s\n", implode(', ', $unbound));
        if (!$defer) {
            throw new RuntimeException('Provide a payment manifest, or explicitly defer payment setup with --defer-payments');
        }
    }
    if (!$apply) {
        echo "No changes applied.\n";
        exit(0);
    }
    foreach ($schema as $ddl) {
        $db->exec($ddl);
    }
    if (schemaPlan($db, $prefix, $installer) !== []) {
        throw new RuntimeException('Schema verification still reports pending operations');
    }
    if ($payments !== []) {
        applyPaymentPlan($db, $prefix, $profiles, $defer);
    }
    $insert = $db->prepare("INSERT INTO `{$prefix}config` (`key`, `value`) SELECT ?, ? WHERE NOT EXISTS (SELECT 1 FROM `{$prefix}config` WHERE `key` = ?)");
    foreach ($missingConfig as $key => $default) {
        $insert->execute([$key, $default, $key]);
    }
    if (missingConfig($db, $prefix) !== []) {
        throw new RuntimeException('Config verification still reports missing defaults');
    }
    [$pending, $unbound] = paymentPlan($db, $prefix, $profiles);
    if ($pending !== [] || ($unbound !== [] && !$defer)) {
        throw new RuntimeException('Payment verification still reports pending bindings');
    }
    echo $unbound === [] ? "Migration verified.\n" : "Schema verified. Payment bindings remain deferred.\n";
} catch (PDOException $error) {
    // Server errors can contain SQL parameters. Report only the SQLSTATE and numeric driver code.
    fprintf(STDERR, "Database operation failed (SQLSTATE %s, driver code %d). Earlier steps may have committed.\n", $error->getCode(), $error->errorInfo[1] ?? 0);
    exit(1);
} catch (Throwable $error) {
    fprintf(STDERR, "%s\n", $error->getMessage());
    exit(1);
}

function missingConfig(PDO $db, string $prefix): array
{
    $missing = [];
    $check = $db->prepare("SELECT `key` FROM `{$prefix}config` WHERE `key` = ?");
    foreach (NEW_CONFIG as $key => $value) {
        $check->execute([$key]);
        $existing = $check->fetchColumn();
        if ($existing === false) {
            $missing[$key] = $value;
        } elseif ($existing !== $key) {
            throw new RuntimeException("A local config key aliases $key under the database collation");
        }
    }
    return $missing;
}
