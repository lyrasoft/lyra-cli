# Code Style 指引

## 規範文件

撰寫或修改程式碼前，依語言載入對應規範：

- PHP `../skills/lyrasoft-best-practice/references/cs/php-cs.md`

## PHP Lint

本 repository 以 PHP_CodeSniffer 為主要檢查工具；若任務沒有指定其他設定，
優先使用 `vendor/bin/phpcs`，並依 `composer.json` 與既有 PStorm Sniffer 設定執行。

詳細使用方式請見 `../skills/lyrasoft-best-practice/references/cs/php-lint.md`。
