# CLI 測試入口指引

## 測試相關操作手冊

- 測試工作流程與指引 `../skills/test/SKILL.md`
- standalone 測試規則 `../skills/test/references/test-common.md`
- CLI smoke test 規則 `../skills/test/references/smoke-test.md`

## 專案測試指引

- 測試目前以 `tests/` 下可直接執行的 PHP 回歸測試為主，不假設 PHPUnit、資料庫或瀏覽器。
- 執行單一測試：`php tests/AgentsInstallCommandTest.php`。
- 修改 command 或 service 時，優先補測試其 input、output、status code、外部 HTTP/process fallback
  與檔案副作用；測試不得使用真實 GitHub token 或修改使用者家目錄。
- 不建立 PHPUnit、database 或 E2E 測試基礎設施，除非專案需求明確改變。
