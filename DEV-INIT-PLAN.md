# `dev:init` 工作計畫

## 目標與範圍

- 要達成的目標：替 Windwalker 專案建立團隊專屬的工作環境與檢核機制，並提供互動操作介面。
- 不包含的工作：非 Windwalker 專案初始化；不覆寫衝突的 MCP 設定，除非明確提供 `--force`。

## 工作內容

- [x] 從目前目錄的 `composer.json` 與 `composer.lock` 確認 Windwalker 專案及 `windwalker/core` 或 `windwalker/framework` 版本；不符合時顯示訊息並停止。
- [x] Windwalker 4.2 以上可選擇執行 `pstorm:cs-fixer`，以及透過 `composer prepare-hooks` 註冊 `.githooks/pre-commit`。
- [x] Windwalker 4.1 以下略過 PHP CS Fixer 與 pre-commit 設定。
- [x] 可選擇安裝 agents 設定並選擇 `zh-TW` 或 `en`；4.2 以上且專案已安裝 `lyrasoft/agents` 時使用 `windwalker agents:install`，否則使用 `lyra agents:install`。
- [x] 可選擇安裝 Windwalker 文件 MCP；符合 agents 套件條件時使用 `windwalker agents:mcp:install`，否則合併設定至 `.github/mcp.json` 的 `servers.windwalker-docs`。

## 指令行為

- 執行目錄與前置條件：從 Windwalker 專案根目錄執行；需有 `composer.json` 和含有 `windwalker/core` 或 `windwalker/framework` 版本的 `composer.lock`。
- 參數與選項：`--cs-fixer=ask|yes|no`、`--git-hook=ask|yes|no`、`--agents=ask|yes|no`、`--mcp=ask|yes|no`、`--lang=ask|zh-TW|en`；可用 `--force` 取代衝突的 MCP 設定。所有互動選擇透過 `askSelect()`。
- 非互動模式（`--no-interaction`）：`ask` 類選項不執行安裝；語言預設 `zh-TW`。要執行項目需明確指定 `yes`，例如 `--agents=yes --lang=en`。啟動的子指令一律加上 `--no-interaction`，避免隱含提示。
- 重複執行與覆寫規則：MCP 設定相同時不重複寫入；同名但內容不同時停止，除非提供 `--force`。agents 安裝遵從其 installer 的既有檔案處理規則。
- 失敗時的處理：非 Windwalker 目錄、版本無法判定、設定檔無效、已選擇安裝 agents 但未取得語言選擇，或任何子指令失敗時回傳非零狀態；後續步驟不再執行。

## 驗收條件

- [x] 涵蓋非 Windwalker 專案、4.1 與 4.2+ 分流、agents 命令選擇、所有選項預設值及子程序失敗。
- [x] MCP 設定保留既有項目，能安全重複執行，並只在 `--force` 時覆寫衝突項目。
