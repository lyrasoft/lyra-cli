# Flower MVC 工作計畫

- $stage: `Admin` 
- $subject: `Flower`

## 目標

<!-- agent: 簡述此功能要解決的問題 -->

## 參考文件

<!-- agent: 描述接下來產生 MVC 時，該 agent 應該閱讀的文件，路徑要從根目錄起始 -->

- [Windwalker MVC 架構文件](https://windwalker.io/documentation/unicorn/mvc-crud/mvc-concepts.md)
- `.agents/skills/windwalker/references/development-app/mvc-generation.md` MVC 產生指引

## 資料表（`flowers`）

| 欄位 | 型別 | PK  | Null | 預設 | 特殊型別  | 說明 |
| ---- | ---- |---| ---- | ---- |---| ---- |
| id | int AI | Y  | N | |   | PK |
| type   | varchar(255)       |    | N  | | enum:FlowerType  |    |
| prefix   | varchar(255)       |    | N  | |   |    |
| title | varchar(255) |   | N | '' |   | 名稱 |
| state | bool |   | N | 1 | enum:BasicState  | 發佈狀態 |
| details | json |   | N | 1 | FlowerDetails  | 細節 |
| ordering | int |   | N | 0 |   | 排序 |
| created | datetime |   | Y | |   | 建立時間 |
| created_by | int |   | N | 0 |   | 建立者 |
| modified | datetime |   | Y | |   | 修改時間 |
| modified_by | int |   | N | 0 |   | 修改者 |

### Indexes

<!-- agent: 盡量條列且結構化格式，讓 User 可以修改 -->

- Indexes
  - created
  - type,prefix
- Unique Keys
  - type,prefix

### 關聯表

<!-- agent: 依任務需求規劃關聯表，一樣要有 Entity 不能是純文字資料表名稱 -->

## Form Fields

<!-- agent: 盡量條列且結構化格式，讓 User 可以修改 -->
<!-- agent: Field 指示通常呈現成 Field class name，不存在的 Field 可能需要自訂，無法決定或規模太龐大時詢問 User 意見 -->

只列出手動指定的，其他欄位由產生器自動生成。

- type: `ListField` -> FlowerType enum
- prefix: `FlowerPrefixField`
- details: `RepeatableField`，可新增多個 `FlowerDetail`，每個 `FlowerDetail` 有：
  - title: `TextField`
  - description: `TextareaField`
  - date: `CalendarField`

<!-- agent: 後續章節依需求產生 -->

## 執行步驟

<!-- agent: 這邊的執行步驟也要根據實際計畫與文件建議產生，讓使用者決定一次執行到哪裡 -->

1. 建立 migration 與 Entity
2. 執行產生器
3. 調整 Form / View
4. 實作 Services 與其他邏輯
5. 測試
