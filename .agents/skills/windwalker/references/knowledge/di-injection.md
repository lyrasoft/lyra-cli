# Windwalker DI 與注入

本 CLI 使用 Windwalker DI 建立 application 與 provider，command/service 應沿用既有 container pattern。

## 使用原則

- 優先使用建構子注入，讓 command/service 的依賴可在測試中替換。
- 服務註冊集中在 `src/Provider/AppProvider.php` 或既有 application boot 流程。
- 只有 container 建立的物件會被注入；不要在 service 內建立第二個 container。
- 不要以全域變數或靜態 singleton 隱藏依賴。
- 介面沒有明確 binding 時，不要假設 container 能自動建立其實作。

## CLI 範例

```php
final class ExampleCommand implements CommandInterface
{
    public function __construct(
        private readonly GithubService $github,
    ) {
    }
}
```

修改 provider 或 service binding 後，至少執行 `php lyra list` 與受影響的 standalone test。

官方參考：

- <https://windwalker.io/documentation/components/di/index.md>
- <https://windwalker.io/documentation/components/di/basic-usage.md>
