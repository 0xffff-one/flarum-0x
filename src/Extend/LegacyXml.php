<?php

declare(strict_types=1);

namespace Flarum0x\Extend;

use DOMDocument;
use s9e\TextFormatter\Renderer;

/** Repair two legacy serialization defects in memory, before image processing. */
final class LegacyXml
{
    public function __invoke(Renderer $renderer, mixed $context, string $xml): string
    {
        return self::normalize($xml);
    }

    public static function normalize(string $xml): string
    {
        if (!str_starts_with($xml, '<r>') || !str_ends_with($xml, '</r>')
            || str_contains($xml, '<!') || str_contains($xml, '<?')) {
            return $xml;
        }

        $candidate = $xml;
        if (str_contains($xml, '</CODE></r>')) {
            $candidate = preg_replace('~</CODE></r>(?=\s*<(?:p|H[123])>)~', '</CODE>', $xml) ?? $xml;
        }

        if (str_contains($xml, '<IMG ') && !str_contains($xml, '</IMG>')) {
            $candidate = preg_replace(
                '~(<IMG src="[^"<>]*" title="[^"<>]*" alt="[^"<>]*"(?: height="\d+" width="\d+")?)>~',
                '$1/>',
                $candidate
            ) ?? $xml;
        }

        if ($candidate === $xml) {
            return $xml;
        }

        $doc = new DOMDocument();
        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;

        return $doc->loadXML($candidate, $flags) && !$doc->loadXML($xml, $flags) ? $candidate : $xml;
    }
}
