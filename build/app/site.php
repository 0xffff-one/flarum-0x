<?php

require __DIR__ . "/vendor/autoload.php";

$paths = [
    "base" => __DIR__,
    "public" => __DIR__ . "/public",
    // modify storage path
    "storage" => "/data/flarum/storage",
];

if (getenv("FLARUM_CONFIG_MODE") === "env") {
    if (!class_exists("EnvCompiledSite", false)) {
        final class EnvCompiledSite extends Flarum\Foundation\Site
        {
            private const RUNTIME_CONFIG = "/run/flarum/config.php";

            protected static function hasConfigFile(string $basePath): bool
            {
                return is_file(self::RUNTIME_CONFIG);
            }

            protected static function loadConfig(string $basePath): Flarum\Foundation\Config
            {
                $config = include self::RUNTIME_CONFIG;
                if (!is_array($config)) {
                    throw new RuntimeException("Compiled runtime config must return an array");
                }

                return new Flarum\Foundation\Config($config);
            }
        }
    }

    return EnvCompiledSite::fromPaths($paths);
}

return Flarum\Foundation\Site::fromPaths($paths);
