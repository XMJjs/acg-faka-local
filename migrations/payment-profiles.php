<?php
declare(strict_types=1);

// The manifest is data only. Never require an old plugin's Config.php or print credentials.
function readPaymentProfiles(?string $path): array
{
    if ($path === null) {
        return [];
    }
    $contents = @file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Cannot read the payment manifest');
    }
    $profiles = json_decode($contents, false, 32, JSON_THROW_ON_ERROR);
    if (!is_array($profiles)) {
        throw new RuntimeException('Payment manifest must contain a JSON list');
    }
    $ids = [];
    foreach ($profiles as $profile) {
        if (!$profile instanceof stdClass || count(get_object_vars($profile)) !== 4
            || !is_string($profile->handle ?? null) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $profile->handle)
            || !is_string($profile->name ?? null) || !preg_match('/\A.{1,32}\z/u', $profile->name)
            || trim($profile->name) !== $profile->name
            || !is_array($profile->pay_ids ?? null) || $profile->pay_ids === []
            || !(($profile->config ?? null) instanceof stdClass) || property_exists($profile->config, 'top')) {
            throw new RuntimeException('Invalid payment profile entry');
        }
        foreach ($profile->config as $value) {
            if ($value !== null && !is_scalar($value)) {
                throw new RuntimeException('Payment profile configuration must be a flat JSON object');
            }
        }
        foreach ($profile->pay_ids as $id) {
            if (!is_int($id) || $id < 1 || $id > 4294967295 || isset($ids[$id])) {
                throw new RuntimeException('Payment channel IDs must be positive and unique in the manifest');
            }
            $ids[$id] = true;
        }
    }
    return $profiles;
}

function paymentPlan(PDO $db, string $prefix, array $profiles): array
{
    $query = $db->prepare('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = ? AND COLUMN_NAME = ?) OR TABLE_NAME = ?)');
    $query->execute([$prefix . 'pay', 'pay_config_id', $prefix . 'pay_config']);
    $visible = array_column($query->fetchAll(), 'COLUMN_NAME', 'TABLE_NAME');
    $configId = isset($visible[$prefix . 'pay']) ? '`pay_config_id`' : '0';
    $channels = $db->query("SELECT `id`, `handle`, `code`, $configId AS `profile_id` FROM `{$prefix}pay` ORDER BY `id`")->fetchAll(PDO::FETCH_UNIQUE);
    $findProfile = null;
    if (isset($visible[$prefix . 'pay_config'])) {
        $findProfile = $db->prepare("SELECT `id`, `handle`, `name`, `config` FROM `{$prefix}pay_config` WHERE `handle` = ? AND `name` = ?");
        if (isset($visible[$prefix . 'pay'])) {
            $link = $db->query("SELECT p.`id` FROM `{$prefix}pay` p LEFT JOIN `{$prefix}pay_config` c ON p.`pay_config_id`=c.`id` WHERE p.`pay_config_id`<>0 AND (c.`id` IS NULL OR BINARY c.`handle`<>BINARY p.`handle`) LIMIT 1")->fetchColumn();
            if ($link !== false) {
                throw new RuntimeException("Channel $link has an invalid existing payment profile link");
            }
        }
    } elseif ($db->query("SELECT `id` FROM `{$prefix}pay` WHERE $configId <> 0 LIMIT 1")->fetchColumn() !== false) {
        throw new RuntimeException('Payment profile links exist without a profile table');
    }
    $unbound = [];
    foreach ($channels as $id => $row) {
        if ($row['handle'] !== '#system' && (int)$row['profile_id'] === 0) {
            $unbound[$id] = true;
        }
    }
    $work = [];
    $names = [];
    foreach ($profiles as $profile) {
        // Resolve each manifest name using the database's profile collation to detect aliases.
        $alias = $db->prepare('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_general_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_general_ci');
        foreach ($names as $known) {
            $alias->execute([$profile->handle . '/' . $profile->name, $known]);
            if ((int)$alias->fetchColumn() === 1) {
                throw new RuntimeException('Duplicate payment profile name under the database collation');
            }
        }
        $names[] = $profile->handle . '/' . $profile->name;
        $existing = false;
        if ($findProfile !== null) {
            $findProfile->execute([$profile->handle, $profile->name]);
            $existing = $findProfile->fetch();
        }
        if ($existing !== false && ($existing['handle'] !== $profile->handle || $existing['name'] !== $profile->name
            || !matchingConfig($existing['config'], $profile->config))) {
            throw new RuntimeException('A payment profile already uses a manifest name with a different definition');
        }
        $profileId = $existing === false ? 0 : (int)$existing['id'];
        $pending = [];
        foreach ($profile->pay_ids as $id) {
            if (!isset($channels[$id]) || $channels[$id]['handle'] !== $profile->handle
                || $channels[$id]['code'] === '#system') {
                throw new RuntimeException("Manifest handle does not match payment channel $id");
            }
            $current = (int)$channels[$id]['profile_id'];
            if ($current !== 0 && $current !== $profileId) {
                throw new RuntimeException("Manifest would change the existing profile for payment channel $id");
            }
            if ($current === 0) {
                $pending[] = $id;
                unset($unbound[$id]);
            }
        }
        if ($pending !== []) {
            $work[] = [$profile, $profileId, $pending];
        }
    }
    return [$work, array_keys($unbound)];
}

function matchingConfig(?string $stored, stdClass $requested): bool
{
    $stored = json_decode($stored ?? '');
    if (!$stored instanceof stdClass) {
        return false;
    }
    $before = get_object_vars($stored);
    $after = get_object_vars($requested);
    ksort($before);
    ksort($after);
    return $before === $after;
}

function applyPaymentPlan(PDO $db, string $prefix, array $profiles, bool $defer): void
{
    $db->beginTransaction();
    try {
        [$work, $unbound] = paymentPlan($db, $prefix, $profiles);
        if ($unbound !== [] && !$defer) {
            throw new RuntimeException('Payment channels still require explicit profile bindings');
        }
        $insert = $db->prepare("INSERT INTO `{$prefix}pay_config` (`handle`,`name`,`config`,`create_time`) VALUES (?,?,?,CURRENT_TIMESTAMP)");
        $bind = $db->prepare("UPDATE `{$prefix}pay` SET `pay_config_id`=? WHERE `id`=? AND BINARY `handle`=BINARY ? AND `pay_config_id`=0");
        foreach ($work as [$profile, $profileId, $ids]) {
            if ($profileId === 0) {
                $insert->execute([$profile->handle, $profile->name, json_encode($profile->config, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)]);
                $profileId = (int)$db->lastInsertId();
            }
            foreach ($ids as $id) {
                $bind->execute([$profileId, $id, $profile->handle]);
                if ($bind->rowCount() !== 1) {
                    throw new RuntimeException("Payment channel $id changed during migration");
                }
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}
