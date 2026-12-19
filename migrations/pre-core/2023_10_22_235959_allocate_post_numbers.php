<?php

use Illuminate\Database\Schema\Builder;

return static function (Builder $schema): void {
    $db = $schema->getConnection();
    if (!$schema->hasColumn('discussions', 'allocated_number')) {
        $schema->table('discussions', fn ($table) => $table->unsignedInteger('allocated_number')->default(0));
    }

    // DDL is not transactional on MySQL. Always resume the data step.
    $grammar = $db->getQueryGrammar();
    $posts = $grammar->wrapTable('posts');
    $discussions = $grammar->wrapTable('discussions');
    $reads = $grammar->wrapTable('discussion_user');
    $legacy = $schema->hasColumn('discussions', 'post_number_index') ? 'd.post_number_index' : '0';
    $floor = "GREATEST(COALESCE($legacy, 0), COALESCE(d.last_post_number, 0),
        COALESCE((SELECT MAX(last_read_post_number) FROM $reads WHERE discussion_id = d.id), 0),
        COALESCE((SELECT MAX(number) FROM $posts WHERE discussion_id = d.id), 0))";
    $behind = "d.allocated_number IS NULL OR d.allocated_number < $floor";
    $db->update("UPDATE $discussions d SET allocated_number = $floor WHERE $behind");
    if ($db->selectOne("SELECT 1 FROM $discussions d WHERE $behind LIMIT 1")) {
        throw new RuntimeException('Post number high-water check failed');
    }
};
