# PHP 程式碼審查指引

審查 CLI 變更時，依下列順序檢查：

1. 正確性：command registration、input/options、exit status、例外與邊界條件。
2. 安全性：路徑穿越、shell/process injection、未驗證的 GitHub input、token/credential 外洩。
3. 資源生命週期：HTTP client、process、temporary files 與環境變數是否正確清理。
4. 可測試性：外部 HTTP/process 是否可 mock，成功與失敗路徑是否有 regression test。
5. 專案規範：PHP 型別、strict types、既有 `IOInterface`、service 與 process pattern。
6. 風格：使用 `references/cs/php-cs.md` 與 repository 的 PHP_CodeSniffer 設定。

## CLI 專屬檢查

- 不要在 command 內直接建立不可替換的外部 client、process 或 home-directory 路徑。
- `--no-interaction` 必須能明確失敗，不可等待 prompt 或靜默使用危險預設值。
- stdout 用於正常結果，stderr/error style 用於錯誤；錯誤必須回傳非零 status。
- GitHub token、SSH key、環境變數與完整 process command line 不得寫入輸出或測試 fixture。
- 使用者提供的 repository、branch、target path 與 filename 必須驗證，並限制在預期目錄。
- 不要用 broad catch 隱藏失敗；若有 fallback，需輸出可診斷的 warning 並驗證 fallback 結果。
