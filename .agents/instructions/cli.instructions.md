# Lyra CLI 指引

執行、修改或新增本 repository 的 CLI command 時適用。

- 先用 `php lyra list`、`php lyra help <command>` 確認實際 command 與參數。
- 入口與 command 註冊：根目錄 `lyra`、`src/Application.php`、`etc/commands.php`。
- command class 放在 `src/Command/`，以 `#[CommandWrapper(...)]` 提供描述，
  實作 `Windwalker\Console\CommandInterface`，透過 `IOInterface` 取得 input/output。
- 長時間或外部程序使用 `src/Process/` 的既有 runner；GitHub、SSH、PStorm 操作優先放在對應 service。
- 非互動模式必須不依賴 prompt；缺少必要輸入時輸出 error 並回傳非零 status。
- 不要使用 `php windwalker ...`、`windwalker g`、`pkg:install`、`mig:*` 或 MVC generator；
  這些是另一個 Windwalker host app 的流程，不屬於本專案。

## 驗證

- `php lyra list`
- `php lyra help <changed-command>`
- 變更 command 後執行 `composer test -- --filter <RelatedTest>` 或 `composer test`。
