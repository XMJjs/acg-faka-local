<?php
declare(strict_types=1);

// 由 vendor/composer/autoload_files.php 在应用引导时加载。
// 作用：让净化器结构定义只依赖随包的文本 schema/*.txt，不依赖预生成的二进制 schema.ser。

if (!defined('ACG_SCHEMA_SOURCE')) {
    define('ACG_SCHEMA_SOURCE', __DIR__ . '/HTMLPurifier/ConfigSchema/schema-bootstrap.php');
}
