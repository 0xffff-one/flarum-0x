<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    /**
     * Run the migrations.
     *
     * Same rule as the history table: keep an existing archive table when its
     * shape is compatible, fail explicitly otherwise. Foreign keys are only
     * added when absent so a re-run does not lose or duplicate anything.
     */
    'up' => function (Builder $schema) {
        $connection = $schema->getConnection();
        $prefix = $connection->getTablePrefix();

        if ($schema->hasTable('post_edit_histories_archive')) {
            $required = ['id', 'post_id', 'archive_no', 'revision_count', 'contents'];
            $missing = array_values(array_filter($required, function ($column) use ($schema) {
                return ! $schema->hasColumn('post_edit_histories_archive', $column);
            }));

            if ($missing) {
                throw new RuntimeException(
                    'post_edit_histories_archive already exists with an incompatible shape; missing columns: '.implode(', ', $missing).'. Refusing to modify or drop existing archives.'
                );
            }
        } else {
            $schema->create('post_edit_histories_archive', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('post_id')->unsigned();
                $table->unsignedTinyInteger('archive_no')->unsigned()->default('1');
                // total revisions inside this archive (including revision 0 - the original content)
                $table->unsignedSmallInteger('revision_count')->unsigned()->default('1');
                $table->binary('contents')->nullable();
                $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade')->onUpdate('cascade');
            });
        }

        if (! $schema->hasColumn('post_edit_histories', 'archive_id')) {
            throw new RuntimeException('post_edit_histories.archive_id is missing; cannot link the archive table.');
        }

        $foreignKey = $prefix.'post_edit_histories_archive_id_foreign';
        $exists = $connection->selectOne(
            'select constraint_name from information_schema.table_constraints where table_schema = database() and table_name = ? and constraint_name = ?',
            [$prefix.'post_edit_histories', $foreignKey]
        );

        if (! $exists) {
            $schema->table('post_edit_histories', function (Blueprint $table) {
                $table->foreign('archive_id')->references('id')->on('post_edit_histories_archive')->onUpdate('set null')->onDelete('set null');
            });
        }

        // Widen to MEDIUMBLOB only when needed; never run it on every migration
        // replay and never shrink a larger column.
        $column = $connection->selectOne('show columns from '.$prefix.'post_edit_histories_archive like \'contents\'');
        $type = strtolower($column->Type ?? '');

        if ($type === 'blob') {
            $connection->statement('ALTER TABLE '.$prefix.'post_edit_histories_archive MODIFY contents MEDIUMBLOB');
        }
    },

    /**
     * Reverse the migrations.
     */
    'down' => function (Builder $schema) {
        $connection = $schema->getConnection();
        $prefix = $connection->getTablePrefix();

        // Drop the history -> archive foreign key first, otherwise MySQL refuses
        // to drop the archive table while the history table still references it.
        if ($schema->hasTable('post_edit_histories') && $schema->hasColumn('post_edit_histories', 'archive_id')) {
            $foreignKey = $prefix.'post_edit_histories_archive_id_foreign';
            $exists = $connection->selectOne(
                'select constraint_name from information_schema.table_constraints where table_schema = database() and table_name = ? and constraint_name = ?',
                [$prefix.'post_edit_histories', $foreignKey]
            );

            if ($exists) {
                $connection->statement('ALTER TABLE '.$prefix.'post_edit_histories DROP FOREIGN KEY '.$foreignKey);
            }

            // archive_id belongs to the first migration; down() here must not drop it.
        }

        $schema->dropIfExists('post_edit_histories_archive');
    },
];
