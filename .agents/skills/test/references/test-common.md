---
applyTo: "**/{test,Test,tests,Tests}/**/*.php"
---

# CLI 測試規則

- 目前測試是可直接執行的 PHP regression test，不假設 PHPUnit 或完整 host app。
- 測試 command 的成功、非互動失敗、錯誤輸出與 exit status；不要只比對成功文字。
- 使用 mock HTTP response、process stub 與 isolated temporary directory。
- 不連線真實 GitHub、不使用真實 token、不寫入使用者 home directory。
- 測試 fixture 應清楚說明用途，測試結束時清理建立的檔案與環境變數。
- 修改既有測試時，維持該檔案的 standalone coding style，不要為了套用 PHPUnit API 而重寫測試。
