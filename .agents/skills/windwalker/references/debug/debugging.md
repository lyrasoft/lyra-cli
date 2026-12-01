# Windwalker Debug 方法

## App Mode / Env

Windwalker 提供以下 Env variables:

```dotenv
APP_ENV=dev|prod
APP_DEBUG=0|1
APP_VERBOSITY=0-3
```

用以控制應用程式的除錯狀態與輸出等級。細節請見:
- [Environment Variables](https://windwalker.io/documentation/framework/core-concepts/applications/environment-variables.md)
- [Exceptions](https://windwalker.io/documentation/framework/core-concepts/http-routing/exceptions.md)

## 錯誤回報

- Config `etc/conf/error-reporting.config.php` 可以設定錯誤抑制的等級，Windwalker 會依照設定的等級來決定要回報哪些錯誤。
- Config `etc/conf/error.config.php` 可以設定錯誤處理機制，Report Level 等，Report Level match 到才會用內建的錯誤畫面，否則就會使用 PHP 內建的錯誤處理機制，或者依照 ini 設定來隱藏資訊。

細節請見:
- [Debugging](https://windwalker.io/documentation/guides/start/debugging.md)
- [Error Handling](https://windwalker.io/documentation/framework/core-concepts/error-handling.md)

## MCP 伺服器

如果專案有安裝 Windwalker MCP，則有一系列可用的 Debug 工具。

- `doc_search`：Search the official Windwalker documentation
- `chat`：Ask a question and get an AI answer based on the official docs
- `application_info`：Environment, paths, versions, packages and console commands
- `database_connections`：List available database connections
- `database_query`：Run a SQL query (non-read-only statements need user confirmation)
- `database_schema`：Show table schemas (columns and indexes)
- `last_error`：Most recent error log entries with stack trace
- `read_logs`：Query the application log files (Monolog, rotating by day)
- `debugger_history`：Local web profiler request history (filter by method/url/status)
- `debugger_data`：One profiler record: db/routing/http/profiler/events/system, with `keyword`, `minTime`, `connection`, `includeBacktrace`, `limit` filters and `sort=time` (slowest first)

### 常用 filter 參數建議

以下預設值取自 `lyrasoft/agents` 原始碼，避免第一次呼叫就超出輸出上限：

- `debugger_history`：預設 `limit=20`（上限 100）。建議 `limit=10`，並用 `since="-10 minutes"` 限縮時間；只找錯誤時加 `status=500`。
- `debugger_data`：預設 `limit=50`、`maxLength=20000`、`section=basic`。建議 `section="db"`、`sort="time"`、`limit=10`、`includeBacktrace=false`。
- `system` section 很大，請用 `path` 指定欄位，例如 `path="response.status"`。
- `minTime` 單位為毫秒，只在找慢查詢時使用，例如 `minTime=100`。
- 指定 `path` 時，`keyword`、`minTime`、`sort`、`limit` 會被忽略。

詳細文件請見: <https://github.com/lyrasoft/agents/blob/main/README.md>

## Commands

Windwalker 也提供了 `windwalker debug:*` 系列命令，可以提供一些設定檔案的 compiled 結果。建議優先使用過濾參數，避免一次返回過量資訊

- `debug:routes`：列出所有已編譯的路由，包含名稱、HTTP 方法、路徑、handler、中介層與群組等資訊。
  - `debug:routes`：預設輸出為群組樹狀結構，可加 `-t` 改為表格，或加 `--json` 方便解析。
  - 用 `-s <關鍵字>` 搜尋名稱、路徑、handler、中介層或群組；需要精準時用 `--name`、`--pattern`、`--handler`。
  - 找特定功能時用 `-S <stage>`（如 `admin`）、`-g <group>`、`-M POST` 縮小範圍。
- `debug:config`：列出所有已編譯的設定，可用 dot path 只看其中一部分。
  - `debug:config`：用 dot path 指定區段，例如 `php windwalker debug:config database.connections.local`。
  - 用 `-s <關鍵字>` 搜尋設定，並搭配 `-f`（flat）或 `-D 2`（限制展開深度）。
  - 敏感值（`password`、`secret`、`token`）預設會被遮罩；除非必要，不要使用 `--reveal`，且輸出不應貼到工單、聊天或共用日誌。

以上 commands 皆具備大量過濾器。詳細使用上可以用 `--help` 或參考文件: <https://windwalker.io/documentation/framework/console/commands/debug.md>
