<?php

use Illuminate\Database\Schema\Builder;

return static function (Builder $schema): void {
    // Historical posts remain unmarked until their first subsequent approval.
    if (!$schema->hasColumn('posts', 'first_post_approval_counted')) {
        $schema->table('posts', fn ($table) => $table->unsignedTinyInteger('first_post_approval_counted')->nullable());
    }
};
