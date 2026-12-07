<?php

declare(strict_types=1);

function check(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

function checkStorage(string $path, int $port): void
{
    $config = require $path;
    check(
        $config['host'] === '127.0.0.1'
            && (int) $config['port'] === $port
            && $config['database'] === 'acg_smoke'
            && $config['username'] === 'acg_smoke'
            && $config['prefix'] === 'acgsmoke_',
        'The saved database connection differs from the installer input'
    );
    $pdo = new PDO(
        "mysql:host=127.0.0.1;port=$port;dbname=acg_smoke;charset=utf8mb4",
        $config['username'],
        $config['password']
    );
    $manager = $pdo->query('SELECT email, nickname, status FROM acgsmoke_manage')->fetch(PDO::FETCH_ASSOC);
    check(
        is_array($manager)
            && $manager['email'] === 'smoke@example.test'
            && $manager['nickname'] === 'Smoke Admin'
            && (int) $manager['status'] === 1,
        'The installer did not persist the active administrator'
    );
    $shopName = $pdo->query("SELECT value FROM acgsmoke_config WHERE `key` = 'shop_name'")->fetchColumn();
    check(is_string($shopName) && $shopName !== '', 'The installer did not seed the shop configuration');
}

function checkResponse(string $step, string $path): void
{
    $response = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    check(is_array($response) && isset($response['code']), 'Expected an application JSON response with a code');
    if ($step === 'locked') {
        check($response['code'] === 0, 'An installed application must reject a second installation');
        return;
    }
    check($response['code'] === 200, 'Unexpected application code ' . json_encode($response['code']));
    $data = $response['data'] ?? [];
    switch ($step) {
        case 'environment':
            check(($data['install'] ?? false) === true, 'Missing PHP extensions or installation directories are not writable');
            break;
        case 'database':
            check(($data['ok'] ?? false) === true, 'Database preflight failed: ' . ($data['reason'] ?? 'unknown'));
            check(($data['server']['flavor'] ?? '') === 'MariaDB', 'Database preflight did not identify MariaDB');
            check(($data['server']['ok'] ?? false) === true, 'MariaDB version did not satisfy the installer');
            check(($data['tables']['total'] ?? -1) === 0, 'The smoke database must start empty');
            break;
        case 'installed':
            break;
        default:
            throw new InvalidArgumentException('Unknown smoke assertion: ' . $step);
    }
}

try {
    if ($argv[1] === 'storage') {
        checkStorage($argv[2], (int) $argv[3]);
    } else {
        checkResponse($argv[1], $argv[2]);
    }
    echo "OK $argv[1]\n";
} catch (Throwable $error) {
    fwrite(STDERR, "$argv[1]: {$error->getMessage()}\n");
    exit(1);
}
