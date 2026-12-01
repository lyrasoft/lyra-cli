---
name: windwalker
description: Windwalker 元件技能，聚焦 Lyra CLI 使用的 DI、Console、Filesystem 與 Process。
---

# Skill: windwalker

## 目的

當 agent 要修改 Lyra CLI 的 command、service、DI 或 process integration 時使用，
讓 agent 遵循本 repository 的 CLI 邊界，而不是套用完整 Windwalker host app 流程。

## 使用時機

- 修改 CLI command、service、provider 或 Windwalker Console 相容層時。
- 需要確認 DI、process、filesystem 或 console API 時。
- 檢查本專案的 PHP 程式碼、文件或指令時。

## 範圍

本專案是 Composer `tool`，使用 Symfony Console 作為 application shell，
並以 Windwalker DI、Console、Environment、Filesystem、Event 與 Utilities 提供元件。
核心程式位於 `src/`，內嵌 Console 相容層位於 `windwalker/console/`，command 註冊位於 `etc/commands.php`。

## 預期行為

- 確認任務只涉及本專案實際使用的 Windwalker 元件。
- 先查閱 `.agents/instructions/architecture.instructions.md` 與 `cli.instructions.md`。
- 依需要載入 DI 或 debugging reference，不要預設載入 host app 文件。
- 依照任務需求，使用本 skill 內的相關 references、文件與指令。

## 相關文件

- Windwalker 官方文件: <https://windwalker.io/llms.txt>
  - Windwalker Search API: <https://docs-search.windwalker.io/search> - POST JSON: `{"messages": [{"role": "user","content": "Search text..."}]}`
  - Chat API <POST https://docs-search.windwalker.io/chat/completions> - OpenAI Chat Completions API
  - Search MCP Tools: `windwalker-docs-search`
- 核心知識 `references/knowledge/`
  - CLI command 設計與 repository 入口：`../../instructions/cli.instructions.md`
  - DI 容器與服務註冊: `references/knowledge/di-injection.md`
- Process、Filesystem 等元件依實際 source 與官方文件查閱。
- 除錯
  - CLI 除錯方法: `references/debug/debugging.md`
## 驗證

- 重新查閱 CLI 與 architecture instructions，確認沒有引入 host app 的路徑、命令或依賴。
