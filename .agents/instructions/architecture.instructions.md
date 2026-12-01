# CLI 專案結構

## 專案定位

- Composer package `lyrasoft/cli`，`type` 為 `tool`，最低 PHP 版本為 8.2。
- 執行入口是根目錄的 `lyra`，autoload 由 `src/bootstrap.php` 載入。
- 這個 repository 沒有 Windwalker host app 的 `www/`、`resources/registry`、routes、entities 或 frontend build。

## 主要目錄

- `src/`：CLI application、commands、services、DI provider、process helpers。
- `windwalker/console/`：本專案維護的 Windwalker Console 相容層與 input/output helper。
- `etc/commands.php`：自訂 command name 與 command class 的註冊表。
- `bin/`：開發與 release 輔助腳本。
- `tests/`：可直接由 PHP 執行的整合／回歸測試；目前不假設完整 host app。
- `resources/installer/`：安裝器資源。
- `.agents/`：本專案自己的 agent instructions、skills、prompts；內容必須以 CLI 開發為中心。

## 修改慣例

- 新增 command：在 `src/Command/` 建立 class，使用既有 `CommandInterface` / `CommandWrapper` 模式，
  再於 `etc/commands.php` 註冊。
- 可重用外部操作放在 `src/Services/` 或 `src/Process/`，不要把 process、HTTP 或檔案系統細節塞進 command。
- 先保留既有互動式行為，再補上 `--no-interaction` 可用的錯誤路徑與明確 status code。
- 避免修改 `vendor/`；需修改本套件內嵌的 Console 元件時，才改 `windwalker/console/`。
