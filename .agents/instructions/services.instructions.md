# Service 與 DI 指引

建立、拆分或注入 service 時適用。

- `../skills/windwalker/references/knowledge/di-injection.md` DI 與服務註冊
- `../skills/lyrasoft-best-practice/references/organizing/php-service-organizing.md` PHP service 組織

本專案的 service 主要位於 `src/Services/`，由 `src/Provider/AppProvider.php` 或 application
container 註冊。Vue service、ORM repository、model 與 host app package service 不適用。

- 類別依職責命名，例如 `SshKeyReader`、`PstormConfigFinder`、`PstormCsFixerConfigurator`。
- 聚合多項操作的對外入口可使用 `Facade` 或 `Service`，例如 `DevInitFacade`、`GithubService`。
