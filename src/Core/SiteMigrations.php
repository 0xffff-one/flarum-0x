<?php

namespace Flarum0x\Core;

use Flarum\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use RuntimeException;

final class SiteMigrations
{
    private const TABLE = 'site_migrations';
    private const PLAN = [
        '2023_10_22_235959_allocate_post_numbers' => 'pre-core',
        '2026_12_16_000000_add_first_post_approval_counted_to_posts' => 'post',
    ];

    public function __construct(private Connection $db)
    {
    }

    // Both startup and migration use the same database-scoped advisory lock.
    // It cannot stop an older release. Drain all writers before --offline.
    private function exclusive(callable $work, int $waitSeconds = 0): void
    {
        if ($this->db->getDriverName() !== 'mysql') {
            throw new RuntimeException('Site migrations require MySQL');
        }
        $key = hash('sha256', 'site-migrate:'.$this->db->getDatabaseName());
        if ((int) $this->db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$key, $waitSeconds], false)->acquired !== 1) {
            throw new RuntimeException('Site migration lock busy');
        }
        // A transparent reconnect would lose the session lock mid-DDL.
        $this->db->setReconnector(static function () {
            throw new RuntimeException('Migration connection lost');
        });
        try {
            $work();
        } finally {
            $this->db->selectOne('SELECT RELEASE_LOCK(?)', [$key], false);
        }
    }

    public function check(): void
    {
        $this->exclusive(fn () => $this->assertReady(), waitSeconds: 5);
    }

    public function migrate(bool $fresh, callable $official): void
    {
        $this->exclusive(function () use ($fresh, $official) {
            $schema = $this->db->getSchemaBuilder();
            if ($fresh && ($this->version() !== Application::VERSION
                || $schema->hasColumn('discussions', 'post_number_index')
                || $this->db->table('discussions')->exists() || $this->db->table('posts')->exists()
                || $this->db->table('discussion_user')->exists())) {
                throw new RuntimeException('Fresh mode requires an empty installation of the target core');
            }

            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function (Blueprint $table) {
                    $table->string('id', 150)->primary();
                    $table->string('stage', 16);
                    $table->string('status', 16);
                    $table->char('checksum', 64);
                    $table->timestamp('completed_at')->nullable();
                });
            }
            // Detect drift before allowing core to remove the legacy counter.
            foreach (self::PLAN as $id => $stage) {
                $this->complete($id, $stage);
            }
            $this->stage('pre-core', $fresh);
            $this->assertColumn('discussions', 'allocated_number', 'int unsigned', false, '0');
            if (!$fresh) {
                $official();
            }
            if ($this->version() !== Application::VERSION || $schema->hasColumn('discussions', 'post_number_index')) {
                throw new RuntimeException('Core upgrade incomplete');
            }
            $this->stage('post', $fresh);
            $this->assertReady();
        });
    }

    private function version(): ?string
    {
        return $this->db->table('settings')->where('key', 'version')->value('value');
    }

    private function stage(string $stage, bool $fresh): void
    {
        $schema = $this->db->getSchemaBuilder();
        foreach (self::PLAN as $id => $phase) {
            if ($phase !== $stage) {
                continue;
            }
            $complete = $this->complete($id, $stage);
            $file = $this->file($id, $stage);
            if ($stage === 'pre-core') {
                $legacy = $schema->hasColumn('discussions', 'post_number_index');
                if (!$legacy && !$fresh && (!$complete || !$schema->hasColumn('discussions', 'allocated_number'))) {
                    throw new RuntimeException('No trusted post number high-water mark. Restore a pre-upgrade snapshot');
                }
                // A crash may have left a completed checkpoint before the core drop.
                if ($complete && $legacy) {
                    (require $file)($schema);
                }
            }
            if ($complete) {
                continue;
            }

            $this->db->table(self::TABLE)->updateOrInsert(['id' => $id], [
                'stage' => $stage, 'status' => 'running', 'checksum' => hash_file('sha256', $file),
            ]);
            (require $file)($schema);
            $this->db->table(self::TABLE)->where('id', $id)->update(['status' => 'done', 'completed_at' => new \DateTimeImmutable()]);
            echo "Site $stage completed $id\n";
        }
    }

    private function file(string $id, string $stage): string
    {
        return dirname(__DIR__, 2)."/migrations/$stage/$id.php";
    }

    private function complete(string $id, string $stage): bool
    {
        $row = $this->db->table(self::TABLE)->where('id', $id)->first();
        if (!$row) {
            return false;
        }
        if ($row->stage !== $stage || $row->checksum !== hash_file('sha256', $this->file($id, $stage))
            || !in_array($row->status, ['running', 'done'], true)) {
            throw new RuntimeException("Invalid site migration record: $id");
        }

        return $row->status === 'done' && $row->completed_at !== null;
    }

    private function assertColumn(string $table, string $name, string $type, bool $nullable, ?string $default): void
    {
        foreach ($this->db->getSchemaBuilder()->getColumns($table) as $column) {
            if ($column['name'] === $name && $column['type'] === $type
                && $column['nullable'] === $nullable && $column['default'] === $default) {
                return;
            }
        }
        throw new RuntimeException("Invalid site column: $table.$name");
    }

    private function assertReady(): void
    {
        $schema = $this->db->getSchemaBuilder();
        if ($this->version() !== Application::VERSION || !$schema->hasTable(self::TABLE)
            || $schema->hasColumn('discussions', 'post_number_index')) {
            throw new RuntimeException('Site schema incomplete');
        }
        $this->assertColumn('discussions', 'allocated_number', 'int unsigned', false, '0');
        $this->assertColumn('posts', 'first_post_approval_counted', 'tinyint unsigned', true, null);
        foreach (self::PLAN as $id => $stage) {
            if (!$this->complete($id, $stage)) {
                throw new RuntimeException("Incomplete site migration: $id");
            }
        }
    }
}
