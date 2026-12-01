# PHP Code Style

## 基本規則

- 所有 PHP 檔案使用 `declare(strict_types=1);`。
- 遵循 PER Coding Style 與 repository 既有格式。
- 字串預設使用單引號；需要插值時才使用雙引號。
- 優先使用明確的參數、回傳型別與 `readonly` dependency。
- 多行參數、陣列與 chained call 保持一致縮排，長行不要犧牲可讀性。
- 使用嚴格比較（`===` / `!==`），除非確實需要寬鬆型別轉換。
- 不要加入重述程式碼的註解；只註解不明顯的 CLI、process 或安全限制。

## CLI 程式碼

- Command 遵循既有 `CommandInterface`、`CommandWrapper` 與 `IOInterface` 寫法。
- 正常訊息、警告與錯誤使用既有 output style，不直接 `echo` 或 `var_dump`。
- Service 與 process helper 使用明確型別，避免用 `mixed` 隱藏外部輸入形狀。

## 驗證

依 repository 設定使用 PHP-CS-Fixer 檢查或修正 PHP：

```shell
composer cs-check
composer cs-fix
```

若只處理特定檔案：

```shell
composer cs-check -- --path-mode=intersection src/SomeClass.php
composer cs-fix -- --path-mode=intersection src/SomeClass.php
```

修正後重新執行 lint 並檢查 diff。
