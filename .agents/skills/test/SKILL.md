---
name: test
description: Lyra CLI 的 PHP command/service 測試流程與測試資源入口。
---

# 技能：test

## 目的

當使用者要求執行或編寫 Lyra CLI 測試時使用，優先覆蓋 command 的輸入輸出、status code、
外部 API/process fallback 與檔案副作用。

由於專案可能擁有多重混和技術棧，測試相關的指令、文件與技能可能分散在不同的路徑下，這個技能提供一個統一的入口，讓 agent 可以快速找到測試相關的資源。

## 使用時機

- 編寫或執行 `tests/` 下的 PHP 測試時
- 修改 command、service、GitHub API 或 process integration 時
- 需要判斷是否應使用 PHPUnit 或 standalone regression test 時

## 範圍

本 Skill 以 standalone PHP regression test 為預設；個別專案若有專屬指令，優先參考
`.agents/instructions/test.instructions.md`。本 repository 沒有 web app、資料庫或前端測試基礎設施。

## 測試相關知識與規範

- standalone PHP regression test：`references/test-common.md`、`references/smoke-test.md`
- 不使用 PHPUnit、database、E2E、Playwright 或 frontend test references；若測試架構改變，
  應先更新本 skill 與 `instructions/test.instructions.md`。

## 驗證

- 使用隔離的 temporary directory、HTTP mock 或 process stub，不依賴真實 GitHub、token、home directory。
- 執行受影響的測試，例如 `php tests/AgentsInstallCommandTest.php`。
- 變更 command contract 時，同時驗證成功、非互動失敗與外部服務失敗路徑。
