# PHP Service 組織

- Command 放在 `src/Command/`，只處理 CLI contract、input/output 與 status code。
- 可重用的 GitHub、SSH、PStorm、environment 或檔案操作放在 `src/Services/`。
- 外部 process 的共用執行邏輯放在 `src/Process/`，沿用既有 interface/trait。
- Service 透過 `src/Provider/AppProvider.php` 或既有 container pattern 註冊，不在 command 內自行建立 container。
- 方法應有明確型別與單一責任；需要多步驟流程時拆成可隔離測試的 private/protected helper。
- Service 不應直接輸出終端訊息；由 command 或 `IOInterface` 統一處理使用者可見輸出。
