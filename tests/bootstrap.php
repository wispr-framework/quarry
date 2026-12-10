<?php

declare(strict_types=1);

require __DIR__ . '/Harness.php';

spl_autoload_register(static function (string $class): void {
    $prefix = 'Wispr\\Quarry\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
