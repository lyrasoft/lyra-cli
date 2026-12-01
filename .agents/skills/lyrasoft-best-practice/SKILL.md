---
name: lyrasoft-best-practice
description: Lyra CLI 的 PHP、service、lint 與 review 最佳實踐。
---

# Skill: lyrasoft-best-practice

## 目的

提供 Lyra CLI 開發時需要的 PHP style、service 組織、lint 與 review 規範。

## 使用時機

- 撰寫或修改 LYRASOFT 專案程式碼時，遇到不確定的寫法或想確認是否符合專案規範。
- 審查專案是否符合公司開發規範

## 範圍與指引

- 程式碼規範（`references/cs/`）：
  - PHP 程式碼風格：`references/cs/php-cs.md`
- Lint 工具與使用方式（`references/cs/`）：
  - PHP Lint 與 PHP_CodeSniffer 使用方式：`references/cs/php-lint.md`
- 結構與命名（`references/organizing/`）：
  - PHP / Windwalker Service 組織方式：`references/organizing/php-service-organizing.md`
- 審查（`references/review/`）：
  - PHP 程式碼審查指引：`references/review/review-php.md`
- 刻意不涵蓋：Windwalker ORM、MVC、Vue、CSS/SCSS、前端資產、資料庫與部署設定

## 預期行為

- 先確認任務屬於哪個主題，再讀取對應的 reference。
- 以 Good 寫法為準，遇到 Bad 寫法時說明原因並提供修正方式。
- 詳細原理與完整說明依 reference 內的連結查閱，不在回覆中重複長篇內容。
- 讓結果保持簡潔、清楚，並符合專案慣例。

## 驗證

- 結果符合要求的任務與 repository 脈絡
- 沒有引入不必要或無關的變更
- 指示內容保持簡潔且可重用
