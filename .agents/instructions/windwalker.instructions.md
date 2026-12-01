# Windwalker 元件開發指引

本專案只使用 Windwalker 的 DI、Console、Environment、Filesystem、Process 相關元件；
它不是完整 Windwalker 應用程式。開始開發前先載入 `../skills/windwalker/SKILL.md`。

- 官方文件：
  - <https://windwalker.io/llms.txt> LLMS.txt
  - <https://docs-search.windwalker.io/search> Search API - POST JSON: `{"messages": [{"role": "user","content": "Search text..."}]}`
  - MCP tool `windwalker-docs-search`
  - Chat API <POST https://docs-search.windwalker.io/chat/completions> - OpenAI Chat Completions API
  - `./skills-lookup.instructions.md` 更多遠端文件搜尋管道
- 優先閱讀 `../skills/windwalker/SKILL.md` 了解 Windwalker 開發技能清單，並依照技能清單的分類與指引進行開發。
- `../skills/windwalker/references/knowledge/di-injection.md` DI 與服務註冊
不適用於本專案的 host app 內容包括 MVC、Unicorn、Vue、Fusion、routes、database、migration、
frontend assets 與 web server；除非任務明確新增這些能力，不要載入或套用相關流程。
