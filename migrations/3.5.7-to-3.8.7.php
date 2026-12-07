<?php
declare(strict_types=1);

// Only these tables and columns may be added. Definitions come from the pinned target installer.
const NEW_TABLES = ['card_file', 'manage_session', 'manage_webauthn', 'price_template', 'pay_config',
    'user_session', 'user_log', 'user_webauthn', 'user_ip_whitelist', 'ticket', 'ticket_message',
    'system_message', 'user_message', 'lang'];
const NEW_COLUMNS = [
    'business' => ['premium', 'premium_rounding'],
    'commodity' => ['delivery_auto', 'shared_premium_template', 'tags', 'substation_disable', 'ban',
        'ban_reason', 'shared_leave_message_sync', 'promote_ratio'],
    'manage' => ['google_secret'],
    'order' => ['leave_message', 'gateway_amount', 'refund_status', 'refund_amount', 'refund_time', 'shared_error'],
    'pay' => ['pay_config_id', 'archived', 'min_amount', 'max_amount'],
    'shared' => ['currency', 'currency_rate', 'protocol', 'factory_base'],
    'user' => ['totp_secret', 'totp_recovery', 'fund_2fa'],
    'user_category' => ['premium', 'rounding', 'premium_exempt'],
    'user_commodity' => ['description', 'rounding', 'premium_exempt'],
    'user_recharge' => ['gateway_amount', 'pay_cost'],
];
const NEW_CONFIG = ['user_center_mobile_theme' => '0', 'callback_ip_whitelist' => '0',
    'callback_ip_whitelist_rules' => '', 'force_login' => '0', 'admin_login_verification' => '1',
    'request_log' => '0', 'admin_entrance' => '', 'lang_version' => '0', 'currency_code' => 'CNY',
    'currency_symbol' => '¥', 'currency_rate' => '1', 'currency_decimals' => '2', 'csp_mode' => 'enforce'];

function schemaPlan(PDO $db, string $prefix, string $installer): array
{
    $tables = [];
    $indexes = [];
    $foreign = [];
    $columns = [];
    foreach ($db->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $row) {
        $tables[$row['TABLE_NAME']] = [$row['TABLE_TYPE'], strtoupper((string)$row['ENGINE'])];
    }
    foreach ($db->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, COLUMN_COMMENT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
        $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
    }
    foreach ($db->query('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, COLLATION, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY SEQ_IN_INDEX') as $row) {
        $indexes[$row['TABLE_NAME']][$row['INDEX_NAME']][] = $row;
    }
    foreach ($db->query('SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.TABLE_NAME=k.TABLE_NAME AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.ORDINAL_POSITION') as $row) {
        $foreign[$row['TABLE_NAME']][$row['CONSTRAINT_NAME']][] = $row;
    }
    preg_match_all('/^CREATE TABLE (?:IF NOT EXISTS )?`__PREFIX__(\w+)`\s*\(\R(.*?)^\h*\) (ENGINE\h*=\h*(\w+)[^;]*);/ms', $installer, $definitions, PREG_SET_ORDER);
    if (count($definitions) !== 36) {
        throw new RuntimeException('Unexpected 3.8.7 installer table count');
    }
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    $maria = stripos($db->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false;
    $plan = [];
    foreach ($definitions as [, $table, $body, $options, $engine]) {
        $name = $prefix . $table;
        if (strlen($name) > 64) {
            throw new RuntimeException('Table name too long');
        }
        $body = str_replace('__PREFIX__', $prefix, $body);
        if (preg_match_all('/CONSTRAINT `([^`]+)`/', $body, $constraintNames) && max(array_map('strlen', $constraintNames[1])) > 64) {
            throw new RuntimeException('Foreign-key name too long');
        }
        if (!isset($tables[$name]) && in_array($table, NEW_TABLES, true)) {
            $plan[] = "CREATE TABLE `$name` (\n$body) $options";
            continue;
        }
        if (($tables[$name] ?? null) !== ['BASE TABLE', strtoupper($engine)]) {
            throw new RuntimeException("Missing or incompatible table $name (expected $engine base table)");
        }
        $adds = [];
        foreach (explode("\n", trim($body)) as $line) {
            $definition = rtrim(trim($line), ',');
            if (!preg_match('/^`(\w+)` (.+)$/', $definition, $parts)) {
                checkConstraint($definition, $name, $database, $indexes[$name] ?? [], $foreign[$name] ?? []);
                continue;
            }
            [, $column, $type] = $parts;
            $actual = $columns[$name][$column] ?? null;
            if ($actual === null && in_array($column, NEW_COLUMNS[$table] ?? [], true)) {
                $adds[] = "ADD COLUMN $definition";
                continue;
            }
            if ($actual === null) {
                throw new RuntimeException("Missing required column $name.$column");
            }
            if ($table === 'pay' && $column === 'name' && strtolower($actual['COLUMN_TYPE']) === 'varchar(16)') {
                checkColumn($name, $column, str_replace('varchar(64)', 'varchar(16)', $type), $actual, $maria);
                if ($actual['COLUMN_COMMENT'] !== '支付名称' || !str_starts_with($type, 'varchar(64) ')) {
                    throw new RuntimeException("Unexpected old or target definition for $name.$column");
                }
                $adds[] = "MODIFY COLUMN $definition";
                continue;
            }
            if ($table === 'pay' && $column === 'name' && preg_match('/^varchar\((\d+)\)$/i', $actual['COLUMN_TYPE'], $width) && (int)$width[1] > 64) {
                $type = str_replace('varchar(64)', strtolower($actual['COLUMN_TYPE']), $type);
            }
            checkColumn($name, $column, $type, $actual, $maria);
        }
        if ($adds !== []) {
            $plan[] = "ALTER TABLE `$name`\n  " . implode(",\n  ", $adds);
        }
    }
    return $plan;
}

function checkColumn(string $table, string $column, string $definition, array $actual, bool $maria): void
{
    $definition = preg_replace('/\s+COMMENT\s+.*$/i', '', $definition);
    preg_match('/^([a-z]+(?:\([\d, ]+\))?(?: unsigned)?)/i', $definition, $expected);
    $normalizeType = static fn(string $type): string => preg_replace('/\b(tinyint|smallint|int|bigint)\(\d+\)/', '$1', str_replace(' ', '', strtolower($type)));
    $collation = static fn(?string $value): ?string => $value === null ? null : str_replace('utf8mb3_', 'utf8_', strtolower($value));
    $type = $normalizeType($expected[1]);
    $actualType = $normalizeType($actual['COLUMN_TYPE']);
    preg_match('/\bCOLLATE (\w+)/i', $definition, $collationMatch);
    preg_match("/\\bDEFAULT (NULL|'[^']*'|-?[0-9]+(?:\\.[0-9]+)?)/i", $definition, $defaultMatch);
    $expectedDefault = $defaultMatch[1] ?? null;
    $expectedDefault = strtoupper((string)$expectedDefault) === 'NULL' ? null : $expectedDefault;
    $actualDefault = $actual['COLUMN_DEFAULT'];
    if ($maria && $actualDefault === 'NULL') {
        $actualDefault = null;
    }
    if ($expectedDefault !== null && $expectedDefault[0] === "'") {
        $expectedDefault = substr($expectedDefault, 1, -1);
        if ($maria && $actualDefault !== null && preg_match("/^'(.*)'$/s", $actualDefault, $quoted)) {
            $actualDefault = $quoted[1];
        }
    } elseif ($expectedDefault !== null && is_numeric($actualDefault)) {
        $actualDefault = (string)(float)$actualDefault;
        $expectedDefault = (string)(float)$expectedDefault;
    }
    $jsonAlias = $type === 'json' && $maria && $actualType === 'longtext' && $actual['COLLATION_NAME'] === 'utf8mb4_bin';
    if (($type !== $actualType && !$jsonAlias)
        || (isset($collationMatch[1]) && $collation($collationMatch[1]) !== $collation($actual['COLLATION_NAME']))
        || ($actual['IS_NULLABLE'] === 'NO') !== (bool)preg_match('/\bNOT NULL\b/i', $definition)
        || $expectedDefault !== $actualDefault
        || strtolower($actual['EXTRA']) !== (stripos($definition, 'AUTO_INCREMENT') === false ? '' : 'auto_increment')) {
        throw new RuntimeException("Incompatible column $table.$column (type, collation, nullability, default or attributes)");
    }
}

function checkConstraint(string $definition, string $table, string $database, array $indexes, array $foreign): void
{
    if (preg_match('/^(PRIMARY KEY|(?:(?:UNIQUE )?(?:INDEX|KEY)) `([^`]+)`)\s*\(([^)]+)\)(?: USING BTREE)?$/i', $definition, $match)) {
        $index = $match[2] ?: 'PRIMARY';
        $unique = $index === 'PRIMARY' || str_starts_with(strtoupper($match[1]), 'UNIQUE');
        preg_match_all('/`([^`]+)`(?: (ASC|DESC))?/i', $match[3], $parts, PREG_SET_ORDER);
        $expected = array_map(static fn(array $part): array => [$part[1], ($part[2] ?? 'ASC') === 'DESC' ? 'D' : 'A', null, (int)!$unique, 'BTREE'], $parts);
        foreach ($indexes as $rows) {
            $actual = array_map(static fn(array $row): array => [$row['COLUMN_NAME'], $row['COLLATION'], $row['SUB_PART'], (int)$row['NON_UNIQUE'], $row['INDEX_TYPE']], $rows);
            if ($actual === $expected && ($index !== 'PRIMARY' || $rows[0]['INDEX_NAME'] === 'PRIMARY')) {
                return;
            }
        }
        throw new RuntimeException("Missing or incompatible index $table.$index");
    }
    if (preg_match('/^CONSTRAINT `([^`]+)` FOREIGN KEY \(`([^`]+)`\) REFERENCES `([^`]+)`\s*\(`([^`]+)`\) ON DELETE (CASCADE|SET NULL)(?: ON UPDATE (RESTRICT))?$/i', $definition, $match)) {
        foreach ($foreign as $rows) {
            if (count($rows) !== 1) {
                continue;
            }
            $row = $rows[0];
            if ($row['COLUMN_NAME'] === $match[2] && $row['REFERENCED_TABLE_SCHEMA'] === $database
                && $row['REFERENCED_TABLE_NAME'] === $match[3] && $row['REFERENCED_COLUMN_NAME'] === $match[4]
                && $row['DELETE_RULE'] === $match[5] && in_array($row['UPDATE_RULE'], ['RESTRICT', 'NO ACTION'], true)) {
                return;
            }
        }
        throw new RuntimeException("Missing or incompatible foreign key $table.$match[1]");
    }
    throw new RuntimeException("Unrecognized installer definition in $table");
}
