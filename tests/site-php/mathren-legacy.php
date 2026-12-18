<?php

declare(strict_types=1);

// From a configured test installation root, pipe the legacy fixture into this script.
$formatter = (require 'site.php')->bootApp()->getContainer()->make('flarum.formatter');
$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (count($cases) !== 6) {
    throw new RuntimeException('Expected six MathRen fixtures');
}

$failed = false;
foreach ($cases as [$label, $body, $xml, $inline, $block]) {
    $html = $formatter->render($xml);
    $same = $formatter->parse($body) === $xml;
    $renders = substr_count($html, 'class="mathren-inline"') === $inline
        && substr_count($html, 'class="mathren-block"') === $block;
    printf("%s parse=%s render=%s\n", $label, $same ? 'ok' : 'FAIL', $renders ? 'ok' : 'FAIL');
    $failed = $failed || !$same || !$renders;
}

exit($failed ? 1 : 0);
