# CLI Smoke Test

## 適用範圍

用來驗證 command wiring、autoload、外部 process integration 或實際 CLI output，
但不取代針對邏輯的 regression test。

## 建議流程

1. 從 repository 根目錄執行 `php lyra list`，確認 application 能啟動。
2. 執行 `php lyra help <command>`，確認 command 已註冊且 help 可讀。
3. 以 `--no-interaction` 驗證自動化路徑，並檢查實際 exit code。
4. 需要 verbose 診斷時使用 `-v`、`-vv` 或 `-vvv`。
5. 外部 GitHub、SSH 或 process 操作使用 mock/stub；不要在 smoke test 中使用真實 credentials。

暫存檔案只能寫入測試建立的 temporary directory，測試後清理，不要建立 host app 的
`www/`、routes、database 或 frontend 資產。
