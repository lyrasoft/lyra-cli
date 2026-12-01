# PHP Lint

本 repository 的 `composer.json` 直接依賴 PHP_CodeSniffer。修改 PHP 後，優先使用：

```shell
vendor/bin/phpcs
```

若只檢查變更檔案，將檔案路徑傳給 `phpcs`。規則以 repository 現有設定與
`lyra pstorm:sniffer` 安裝的 PStorm Sniffer 設定為準；不要為本 CLI 引入 PHP-CS-Fixer、
前端 formatter 或 host app 專用的 lint 設定。
