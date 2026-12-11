# MultiHostConfig for Laravel

Load host-specific settings before Laravel starts. Requires PHP 8.3+ and Laravel 13.

## Installation

```sh
composer config repositories.laravel-multi-host-config git https://github.com/NANOVISIONPL/laravel-multi-host-config.git
composer config repositories.signed-cache git https://github.com/NANOVISIONPL/signed-cache.git
composer require nanovisionpl/laravel-multi-host-config:dev-main nanovisionpl/signed-cache:dev-main
```

## Usage

Return the host settings as a PHP array in `config/hosts/<host>.php.inc`. In `bootstrap/app.php`, run Setup before creating the Laravel application.

```php
use Nanovision\MultiHostConfig\Setup;

$appSetup = new Setup(dirname(__DIR__));
```
