---
applyTo: '**'
---
# Worktree 模式指引

以下規則只適用於任務在 git worktree（worktree 隔離模式）中執行的情況。

- **命名**：在 worktree 模式下開始新任務時，先詢問使用者是否要自訂 worktree / 分支名稱，再建立。使用者沒有偏好時，依任務內容自動命名。
- **每次變更都提交**：每完成一項變更，直接在 worktree 內 commit，不留下未提交的工作。
- **合併**：使用者要求將 worktree 合併回目前的工作分支時，把 worktree 內所有 commit squash 成單一 commit，並依實際變更自行撰寫 commit message，不需再詢問。
- **延續工作**：合併後若使用者還有後續指示，持續在同一個 worktree 工作（每次變更仍要 commit），只有在使用者要求時才再次 squash 合併。
- **Vendor 供測試使用**：新建的 worktree 沒有 `vendor/`。寫完程式碼後若需要執行測試，先將主 repo 的 `vendor` 以符號連結方式建立在 worktree 內（`ln -s <主 repo>/vendor vendor`）。若連結造成無法有效解決的路徑問題，或主 repo 沒有 `vendor`，則移除連結並改執行 `composer install`。`vendor/` 不可提交。
- **連結保留到最後**：若需要執行 `composer cs-check` 或測試，新 worktree 可暫時連結主 repo 的
  `vendor/`；`vendor/` 不可提交。提交前一律用 `git status` 確認沒有暫存到 `vendor/`。
