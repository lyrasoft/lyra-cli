# 程式碼品質指引

## 避免塞邏輯在單行

一行一行將邏輯寫清楚，不需要節省變數，除非是簡易邏輯:

```php
// Bad
foreach ([
    'foo',
    'bar',
    'baz',
    'qux',
] as $item) { ... }

// OK
foreach ([3, 7, 9, 11] as $id) { ... }

// Good
$items = [...];

foreach ($items as $item) { ... }
```

相似的邏輯不需要刻意迴圈，可以一行一行寫清楚:

```php
// Bad
foreach (['tab1', 'tab2', 'tab3'] as $tab) {
    $tabManager->createTab(id: $tab, title: ucfirst($tab), icon: 'icon-' . $tab);
}

// Good
$tabManager->createTab(id: 'tab1', title: 'Tab 1', icon: 'icon-tab1');
$tabManager->createTab(id: 'tab2', title: 'Tab 2', icon: 'icon-tab2');
$tabManager->createTab(id: 'tab3', title: 'Tab 3', icon: 'icon-tab3');
```

## 集中宣告參數與 service

參數與 service 盡量在區塊上方宣告，避免塞在單行:

```php
// Bad
$foo = $this->app->retrieve(FooService::class)->getFoo($io->getArgument('foo'));

// Good
$foo = $io->getArgument('foo');
$bar = $io->getArgument('bar');

$fooService = $this->app->retrieve(FooService::class);
$barService = $this->app->retrieve(BarService::class);

$foo = $fooService->getFoo($foo);
```

但如果多個區塊有自己的邏輯與任務，可以個別成一組 (Vue composition 也可以這樣寫):

```php
// Foo
$foo = $io->getArgument('foo');

$fooService = $this->app->retrieve(FooService::class);
$foo = $fooService->getFoo($foo);

// Bar
$bar = $io->getArgument('bar');

$barService = $this->app->retrieve(BarService::class);
$bar = $barService->getBar($bar);
```

## 不要多重三元運算

```php
// Bad
$foo = $bar ? ($baz ? 'foo' : 'bar') : 'baz';

// Good
if ($bar) {
    $foo = $baz ? 'foo' : 'bar';
} else {
    $foo = 'baz';
}
```

## 每個功能，可以語意搜尋 Windwalker 標準作法

例如檔案寫入:

```php
// 當發現 filesystem 操作
mkdir(dirname($file));
file_put_contents($file, $content);

// 可以用 `filesystem` 搜尋 Windwalker 標準作法
\Windwalker\Filesystem\Filesystem::write($file, $content); // Auto create folders
```

例如 CURL or Http 呼叫:

```php
// 當發現 curl 操作
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
// ...

// 可以用 `http client` or `CURL` 搜尋 Windwalker 標準作法
$http = new \Windwalker\Http\HttpClient();
$res = $http->get($url);
```
