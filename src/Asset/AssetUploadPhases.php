<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

final class AssetUploadPhases
{
    public static function isEntryBundle(string $path): bool
    {
        return $path === basename($path)
            && preg_match('/^(?:forum|admin|common)(?:-[^\/]+)?\.(?:js|css)$/', $path) === 1;
    }

    /** @return array{0: list<string>, 1: list<string>} */
    public static function split(array $paths): array
    {
        $phaseOne = $phaseTwo = [];
        foreach ($paths as $path) {
            if (self::isEntryBundle($path)) {
                $phaseTwo[] = $path;
            } else {
                $phaseOne[] = $path;
            }
        }
        return [$phaseOne, $phaseTwo];
    }
}
