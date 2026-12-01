# Code Style 指引

## 規範文件

撰寫或修改程式碼前，依語言載入對應規範：

- PHP `../skills/lyrasoft-best-practice/references/cs/php-cs.md`

## PHP-CS-Fixer

本 repository 使用 PHP-CS-Fixer 檢查與修正程式碼：

```shell
composer cs-check
composer cs-fix
```

可將檔案路徑傳入 Composer script，只檢查或修正指定檔案：

```shell
composer cs-check -- --path-mode=intersection src/SomeClass.php
composer cs-fix -- --path-mode=intersection src/SomeClass.php
```

`composer prepare-hooks` 可選擇啟用 staged PHP 檔案的 pre-commit 整理；
如需停用，執行 `composer remove-hooks`。PHP_CodeSniffer 仍供 `lyra pstorm:sniffer`
設定 PhpStorm 使用，不是本 repository 的主要檢查工具。

詳細使用方式請見 `../skills/lyrasoft-best-practice/references/cs/php-lint.md`。
