<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Raasaad\Resilience\App;

try {
    App::connect()->migrate();
    fwrite(STDOUT, "Resilience schema is up to date.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
