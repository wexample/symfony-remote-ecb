## Installation

```php
// config/bundles.php
Wexample\SymfonyRemote\WexampleSymfonyRemoteBundle::class => ['all' => true],
Wexample\SymfonyMoney\WexampleSymfonyMoneyBundle::class => ['all' => true],
Wexample\SymfonyRemoteEcb\WexampleSymfonyRemoteEcbBundle::class => ['all' => true],
```

Nothing to configure: the public ECB feed is the default (`wexample_symfony_remote_ecb.url` to point elsewhere). Feeds are cached in `cache.app` for six hours. `wexample_symfony_remote_ecb.options` takes php-api's `ClientOptions`, as every remote of symfony-remote does: a `timeout`, `retries` for a feed that drops now and then.
