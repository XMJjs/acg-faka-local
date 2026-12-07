# 3.8.7 RC5 源码包审计

以通过 SHA-256 校验的 RC4 归档为输入，在独立目录解包检查。原 RC4 和上游检出目录没有改动。

| 发现 | 处理 |
| --- | --- |
| ACG-FAKA 专有混淆插件内核 | RC4 包内没有这个上游文件的原始内容。核对 `kernel/Plugin.php` 的哈希和启动入口后，确认交付版使用可读的本地启停实现，Hook 发现位于 `kernel/Plugin/Hook.php`。没有解密或执行上游混淆件，也没有对其内部行为下结论。 |
| `vendor/symfony/console/Resources/bin/hiddeninput.exe` | Windows 隐藏输入工具，非应用商店代码。RC5 删除，Windows CLI 不能通过此工具隐藏输入；需要隐藏且禁止明文回退的调用会失败。未执行此文件。 |
| HTMLPurifier 的三份 `.ser` 定义缓存 | RC5 删除。运行时可再生；交付包不包含站点 `runtime` 中的缓存。 |
| HTMLPurifier 的 `ConfigSchema/schema.ser` | 不是加密代码。使用随包配置定义和上游构建器重建后，序列化字节与包内文件完全一致，SHA-256 为 `79c1ea75788594676c18bdc33683da2d17fa76facf680b5971455d1d6f24669a`。这是库所需的配置数据，保留。 |
| 字体、图片、压缩 JS/CSS | 并非加密执行载荷，不按后缀一律删除。构建产物的完整可复现性及第三方素材的开放授权未确认；不将整个 ZIP 标成所有资产均开源。Font Awesome 6 Duotone 和 HarmonyOS 字体需单独核验许可。 |

按实际文件类型、常见 PHP 混淆加载器和编码执行模式，以及已知 ACG-FAKA 官方请求路径复核。未发现 RC5 带有已知的上游加密执行组件或原官方商店请求入口。静态检查不能证明没有未知恶意代码，也不覆盖后装扩展或整站运行时出站流量。按前一轮确认保留 Google Fonts。正常的密码哈希、日志与会话加密等保护不变。
