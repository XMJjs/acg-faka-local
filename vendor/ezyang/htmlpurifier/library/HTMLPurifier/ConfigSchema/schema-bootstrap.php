<?php
declare(strict_types=1);

// HTMLPurifier 4.18.0 结构定义的文本重建器。
//
// 上游发行包内附一份二进制 schema.ser（PHP serialize 格式）加速启动。
// 本地化构建删除该文件，改为在首次使用时从同目录的 schema/*.txt 文本定义重建；
// 重建结果与 v4.18.0 原 schema.ser 的 serialize() 输出逐字节一致。
//
// 该文件被 ConfigSchema.php 以 require 方式加载并直接调用返回的闭包，
// 因此这里只负责保证所需类已就绪，不在自动加载器尚未完全初始化的阶段新建对象。

return static function (?string $dir = null): \HTMLPurifier_ConfigSchema {
    // $dir 必须为 null：只有 null 时 buildFromDirectory() 才读取
    // HTMLPURIFIER_PREFIX/HTMLPurifier/ConfigSchema/schema 下的文本定义。
    $interchange = \HTMLPurifier_ConfigSchema_InterchangeBuilder::buildFromDirectory($dir);
    return (new \HTMLPurifier_ConfigSchema_Builder_ConfigSchema())->build($interchange);
};
