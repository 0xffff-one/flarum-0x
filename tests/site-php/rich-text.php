<?php

declare(strict_types=1);

// Compare visible content and structural tags. Ignore generated scripts and styling.
function structure(string $html): string
{
    $html = preg_replace('~<script\\b[^>]*>.*?</script>~is', '', $html);
    return preg_replace('~<([a-z0-9]+)\\s[^>]*>~i', '<$1>', $html);
}

$formatter = (require 'site.php')->bootApp()->getContainer()->make('flarum.formatter');
$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (array_column($cases, 0) !== ['issue-54', 'issue-35', 'quote-list', 'code', 'image', 'cjk-link']) {
    throw new RuntimeException('Incomplete historical corpus');
}

$failed = false;
foreach ($cases as [$id, $body, $xml, $expected]) {
    $html = $formatter->render($xml);
    $parse = $formatter->parse($body) === $xml;
    $render = structure($html) === $expected;
    $render = $render && match ($id) {
        "quote-list" => str_contains($html, 'href="https://example.org/a"'),
        "cjk-link" => str_contains($html, 'href="https://example.org/path?q=1"'),
        "image" => str_contains($html, 'alt="示意图"') && str_contains($html, 'src="https://example.org/test.png'),
        default => true,
    };
    printf("%s parse=%s render=%s\n", $id, $parse ? 'ok' : 'FAIL', $render ? 'ok' : 'FAIL');
    $failed = $failed || !$parse || !$render;
}

exit($failed ? 1 : 0);
