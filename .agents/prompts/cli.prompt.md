---
agent: "lyra-expert"
description: "計畫 Lyra CLI command 與 service 工作"
---

依照使用者需求建立 Lyra CLI command、service 或 installer 的工作計畫，或依照既有計畫執行。

## 優先閱讀

- `../instructions/windwalker.instructions.md` Windwalker 開發指引
- `../instructions/architecture.instructions.md` 專案結構
- `../instructions/cli.instructions.md` CLI command 流程

## 注意事項

- 先確認是否要新增 command、修改既有 command，或抽出 service。
- 新 command 需同步更新 `etc/commands.php`、help description 與受影響測試。
- 一開始只要計畫就好，除非使用者要求執行。
