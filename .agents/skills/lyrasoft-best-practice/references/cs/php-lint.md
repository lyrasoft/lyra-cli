# PHP-CS-Fixer

本 repository 使用 PHP-CS-Fixer。修改 PHP 後，執行檢查：

```shell
composer cs-check
```

修正格式則使用：

```shell
composer cs-fix
```

可透過 `--path-mode=intersection` 限定檔案，例如：

```shell
composer cs-check -- --path-mode=intersection src/SomeClass.php
```

`.php-cs-fixer.dist.php` 載入 repository 內的 `.php-cs-fixer.rules.php`，規則複製自
Windwalker Core。使用 `lyra pstorm:cs-fixer` 設定 PhpStorm 的 PHP CS Fixer 檢查。
