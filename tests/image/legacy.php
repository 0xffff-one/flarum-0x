<?php

declare(strict_types=1);

use Flarum0x\Extend\LegacyXml;

$c = (require 'site.php')->bootApp()->getContainer();
$f = $c->make('flarum.formatter');
$img = '<IMG src="https://example.org/a.png" title="" alt="test" height="2" width="3">';
$code = '<r><CODE>example</CODE></r>';
$tail = "\n".'<p>after</p></r>';
$broken = $code.$tail;
$validImage = '<r><p>'.$img.'text</IMG></p></r>';
foreach ([
    [$broken, '<r><CODE>example</CODE>'.$tail],
    ['<r><p>'.$img.'</p></r>', '<r><p>'.substr($img, 0, -1).'/></p></r>'],
    [$code, $code],
    [$validImage, $validImage],
    [$broken.'</x>', $broken.'</x>'],
    [$code.'<r>other</r>', $code.'<r>other</r>'],
] as [$source, $expected]) {
    if (LegacyXml::normalize($source) !== $expected || LegacyXml::normalize($expected) !== $expected) {
        throw new RuntimeException('Legacy XML changed unexpectedly');
    }
}
$html = $f->render($broken);
if (!str_contains($html, 'example') || !str_contains($html, 'after')) {
    throw new RuntimeException('Lost content after a legacy code block');
}

$db = $c->make('db')->connection();
$schema = $db->getSchemaBuilder();
$schema->table('discussions', fn ($t) => $t->unsignedInteger('post_number_index')->default(0));
$files = glob('vendor/flarum/core/migrations/*_allocate_post_numbers.php');
if (count($files) !== 1 || basename($files[0]) >= '2023_10_23_000000_drop_post_number_index_column_from_discussions_table.php') {
    throw new RuntimeException('Allocator must run before the old counter is removed');
}
$up = (require $files[0])['up'];
$discussion = $db->table('discussions')->where('id', 1);
$discussion->update(['post_number_index' => 10]);
$up($schema);
if ((int) $discussion->value('allocated_number') !== 10) {
    throw new RuntimeException('Lost legacy high-water mark');
}
$db->table('discussion_user')->updateOrInsert(['discussion_id' => 1, 'user_id' => 1], ['last_read_post_number' => 12]);
$up($schema);
$schema->dropColumns('discussions', ['post_number_index']);
$up($schema);
if ((int) $discussion->value('allocated_number') !== 12) {
    throw new RuntimeException('Next reply could be marked as read');
}
echo "Legacy XML and post number backfill passed\n";
