<?php
// The e2e app server (tests/e2e/save_and_backtest.sh): `php artisan serve` drops LARAVEL_STORAGE_PATH and php -S leaves
// $_ENV empty, so the throw-away storage folder is set here before Laravel's own router runs. Without it, approving a
// rule rewrote the tracked storage/bot-sentinel/strategy-ir exports.
$_ENV['LARAVEL_STORAGE_PATH'] = getenv('LARAVEL_STORAGE_PATH') ?: exit("LARAVEL_STORAGE_PATH missing\n");
$_SERVER['LARAVEL_STORAGE_PATH'] = $_ENV['LARAVEL_STORAGE_PATH'];
// `return`: the framework router answers false for a file in public/ (CSS, JS), and only the router's own return makes php -S serve it
return require __DIR__.'/../../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
