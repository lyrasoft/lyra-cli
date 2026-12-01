---
applyTo: '**'
---
# 技能查找指引

開始任務前，先依任務類型判斷相關技能，並閱讀對應的 `SKILL.md` 與 references，再開始實作、回答或審查。同一任務可能涉及多個技能，應全部載入。

## 專案可用知識搜尋指引

- Windwalker 官方文件：
  - LLMS.txt <https://windwalker.io/llms.txt>
  - Search API <https://docs-search.windwalker.io/search> - POST JSON: `{"messages": [{"role": "user","content": "Search text..."}]}`
  - Chat API <https://docs-search.windwalker.io/chat/completions> - OpenAI Chat Completions API
  - MCP tool `windwalker-docs-search`
- Confluence / LYRASOFT Wiki 搜尋：
  - MCP tool `com.atlassian/atlassian-mcp-server`
- GitHub 搜尋 `lyrasoft` org 歷史程式碼：
  - MCP tool `io.github.github/github-mcp-server`

## 撰寫、修改、執行或審查測試

撰寫、修改、執行或審查測試（PHPUnit、Windwalker / PHP、E2E）

- `./review.instructions.md` 代碼審查指引與安全審查指引。
- `./test.instructions.md` 測試指引。

## PHP / Windwalker CLI 開發工作

Lyra CLI 的 PHP、Symfony Console、Windwalker DI、Filesystem、Process 與 GitHub integration

- `./windwalker.instructions.md` Windwalker 開發指引。
- `./cli.instructions.md` CLI 可用指令指引。
- `./cs.instructions.md` 程式碼規範指引。
- `./debugging.instructions.md` 除錯工作指引。
- `./services.instructions.md` Windwalker 服務組織指引。
- `../skills/windwalker/SKILL.md` 查看 CLI 使用的 Windwalker 元件技能清單。
- `../skills/lyrasoft-best-practice/SKILL.md` 查看 LYRASOFT 最佳實踐技能清單。

若任務明確新增 web app、ORM 或前端能力，再額外載入對應 reference；這些不是本 CLI 的預設開發面。

## 使用 git worktree 執行任務時

- `./worktree.instructions.md` Worktree 模式指引（命名、每次變更提交、squash 合併、vendor 連結）。

## 建立或編輯 instructions / skills / docs 時

- `./instruction.instructions.md` instructions / skills / docs 編寫指引。

## 不確定的任務類型

請閱讀所有 instructions 與相關技能的 `SKILL.md` 與 references，並在回覆中說明你認為最適合的任務類型與技能，並說明理由。

## 任務類型對應

- `../instructions` 查看完整指引清單。
- `../skills/index.md` 查看完整技能清單。

## 原則

- 同時符合多種任務類型時，全部相關技能都要載入，不要只取其中一個。
- 技能與專案指引衝突時，以專案內的指引為準，並在回覆中說明差異。
- 只載入與當前任務相關的 references，避免一次讀取整個技能資料夾。
- 新增技能後，請同步更新 `skills/index.md` 與本指引的對應表。
