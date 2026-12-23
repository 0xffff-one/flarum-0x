<?php

declare(strict_types=1);

namespace Flarum0x\Asset;

use Flarum\Frontend\Compiler\VersionerInterface;

final class BufferedVersioner implements VersionerInterface
{
    /** @var array<string, ?string> */
    private array $pending = [];

    public function __construct(private VersionerInterface $inner) {}

    public function putRevision(string $file, ?string $revision): void
    {
        $this->pending[$file] = $revision;
    }

    public function getRevision(string $file): ?string
    {
        return array_key_exists($file, $this->pending)
            ? $this->pending[$file]
            : $this->inner->getRevision($file);
    }

    public function allRevisions(): array
    {
        $revisions = $this->inner->allRevisions();
        foreach ($this->pending as $file => $rev) {
            if ($rev === null) {
                unset($revisions[$file]);
            } else {
                $revisions[$file] = $rev;
            }
        }

        return $revisions;
    }

    public function deferWrites(): void {}

    public function flushWrites(): void {}

    public function commitToInner(): void
    {
        if ($this->pending === []) {
            return;
        }

        $this->inner->deferWrites();
        try {
            foreach ($this->pending as $file => $revision) {
                $this->inner->putRevision($file, $revision);
            }
        } finally {
            $this->inner->flushWrites();
        }
        $this->pending = [];
    }
}
