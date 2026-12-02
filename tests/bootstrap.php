<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

$package = dirname(__DIR__);
$local = $package . '/vendor/autoload.php';
$integration = dirname($package) . '/interceptor-app/integration/vendor/autoload.php';
require is_file($local) ? $local : $integration;
$loader = new ClassLoader();
$manifest = json_decode(file_get_contents($package . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
foreach (['autoload', 'autoload-dev'] as $section) {
    foreach ($manifest[$section]['psr-4'] ?? [] as $prefix => $paths) {
        $loader->addPsr4($prefix, array_map(static fn (string $path): string => $package . '/' . $path, (array) $paths), true);
    }
}
$loader->register(true);
