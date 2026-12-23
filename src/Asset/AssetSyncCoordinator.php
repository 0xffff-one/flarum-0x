<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Foundation\Paths;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AssetSyncCoordinator
{
    private const REQUESTED = 'flarum_0x.assets.requested_generation';
    private const PUBLISHED = 'flarum_0x.assets.published_generation';

    private string $phpBinary;

    public function __construct(
        private ConnectionInterface $db,
        private Paths $paths,
        ?string $phpBinary = null,
    ) {
        $this->phpBinary = $phpBinary ?? (PHP_SAPI === 'cli' ? PHP_BINARY : 'php');
    }

    private function settingsTable(): string
    {
        return $this->db->getQueryGrammar()->wrapTable('settings');
    }

    public function requestSync(): int
    {
        $table = $this->settingsTable();
        $this->db->statement(
            "INSERT INTO {$table} (`key`, `value`) VALUES (?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE `value` = LAST_INSERT_ID(CAST(`value` AS UNSIGNED) + 1)",
            [self::REQUESTED]
        );

        return (int) $this->db->selectOne('SELECT LAST_INSERT_ID() AS generation')->generation;
    }

    public function hasPendingSync(): bool
    {
        $published = (int) ($this->db->table('settings')->where('key', self::PUBLISHED)->value('value') ?? 0);
        $requested = (int) ($this->db->table('settings')->where('key', self::REQUESTED)->value('value') ?? 0);

        return $requested > $published;
    }

    /** @return array{status: string, more_pending: bool} */
    public function runSync(?callable $runner = null, int $timeoutSeconds = 120, int $maxPasses = 3): array
    {
        $basePath = $this->paths->base;
        $runner ??= function () use ($basePath, $timeoutSeconds): int {
            $process = new Process([$this->phpBinary, $basePath . '/src/Asset/sync-assets-s3.php', '--lock-timeout=5'], $basePath);
            $process->setTimeout($timeoutSeconds);
            $limit = 8192;
            $output = '';
            $process->run(static function (string $type, string $chunk) use (&$output, $limit, $process): void {
                $output = substr($output . $chunk, -$limit);
                $process->clearOutput();
                $process->clearErrorOutput();
            });

            return $process->getExitCode() ?? 1;
        };

        $published = (int) ($this->db->table('settings')->where('key', self::PUBLISHED)->value('value') ?? 0);
        $requested = (int) ($this->db->table('settings')->where('key', self::REQUESTED)->value('value') ?? 0);
        if ($published >= $requested) {
            return ['status' => 'up_to_date', 'more_pending' => false];
        }

        $table = $this->settingsTable();
        for ($pass = 0; $pass < max(1, $maxPasses); $pass++) {
            $target = $requested;
            $exit = $runner($target, $timeoutSeconds);
            if ($exit === 75) {
                return ['status' => 'contended', 'more_pending' => true];
            }
            if ($exit !== 0) {
                throw new RuntimeException("S3 asset sync subprocess failed with exit code {$exit}");
            }

            $this->db->statement(
                "INSERT INTO {$table} (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = GREATEST(CAST(`value` AS UNSIGNED), CAST(? AS UNSIGNED))",
                [self::PUBLISHED, (string) $target, (string) $target]
            );
            $published = $target;
            $requested = (int) ($this->db->table('settings')->where('key', self::REQUESTED)->value('value') ?? 0);
            if ($published >= $requested) {
                return ['status' => 'synced', 'more_pending' => false];
            }
        }

        return ['status' => 'synced', 'more_pending' => $requested > $published];
    }
}
