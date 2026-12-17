<?php

namespace TheTurk\Diff\Api;

use Flarum\Extension\ExtensionManager;
use Flarum\Formatter\Formatter;
use Flarum\Settings\SettingsRepositoryInterface;
use Jfcherng\Diff\Differ;
use Jfcherng\Diff\Factory\RendererFactory;
use Symfony\Contracts\Translation\TranslatorInterface;
use TheTurk\Diff\Models\Diff;
use TheTurk\Diff\Repositories\DiffArchiveRepository;

/**
 * Flarum 2.x replacement for the removed DiffSerializer attribute builder.
 * Keeps the exact 1.x attribute keys and the comparison/archive behaviour.
 */
class DiffPresenter
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Formatter $formatter,
        protected ExtensionManager $extensions,
        protected TranslatorInterface $translator,
        protected DiffArchiveRepository $archive
    ) {
    }

    public function attributes(Diff $diff): array
    {
        $attributes = [
            'revision' => (int) $diff->revision,
            'createdAt' => optional($diff->created_at)->toIso8601String(),
            'deletedAt' => optional($diff->deleted_at)->toIso8601String(),
            'rollbackedAt' => optional($diff->rollbacked_at)->toIso8601String(),
            'canDeleteEditHistory' => false,
            'inlineHtml' => null,
            'sideBySideHtml' => null,
            'combinedHtml' => null,
            'previewHtml' => null,
            'comparisonBetween' => null,
        ];

        if ($diff->deleted_at !== null) {
            return $attributes;
        }

        $subject = Diff::where('post_id', $diff->post_id);
        $revisionCount = (int) $subject->max('revision');
        $currentRevision = $diff->content;

        if ($diff->archive_id !== null) {
            $currentRevision = $this->archive->getArchivedContent($diff->archive_id, $diff->id);
        }

        $comparison = ['new' => ['revision' => $diff->revision, 'diffId' => $diff->id]];
        $oldRevision = '';

        if ($diff->revision == $revisionCount && $currentRevision === null) {
            $currentRevision = \Flarum\Post\Post::findOrFail($diff->post_id)->content;
        }

        $attributes['previewHtml'] = $this->render($currentRevision ?? '');

        $compareWith = $subject->where('revision', '<', $diff->revision)
            ->where('deleted_at', null)
            ->orderBy('revision', 'DESC')->first();

        if ($diff->revision == 0 || ($diff->revision == $revisionCount && $compareWith === null)) {
            $comparison['old'] = ['revision' => $diff->revision, 'diffId' => $diff->id];
        } else {
            if ($compareWith === null) {
                $oldRevision = \Flarum\Post\Post::findOrFail($diff->post_id)->content;
                $comparison['old'] = ['revision' => -1, 'diffId' => null];
            } else {
                $oldRevision = $compareWith->archive_id !== null
                    ? $this->archive->getArchivedContent($compareWith->archive_id, $compareWith->id)
                    : $compareWith->content;
                $comparison['old'] = ['revision' => $compareWith->revision, 'diffId' => $compareWith->id];
            }

            $ignoreCase = $ignoreWhiteSpace = false;
            if ($this->extensions->isEnabled('the-turk-quiet-edits')) {
                $ignoreCase = $this->settings->get('the-turk-quiet-edits.ignoreCase', true);
                $ignoreWhiteSpace = $this->settings->get('the-turk-quiet-edits.ignoreWhitespace', true);
            }

            $differ = new Differ(explode("\n", $oldRevision ?? ''), explode("\n", $currentRevision ?? ''), [
                'context' => (int) $this->settings->get('the-turk-diff.neighborLines', 2),
                'ignoreCase' => $ignoreCase,
                'ignoreWhitespace' => $ignoreWhiteSpace,
            ]);

            $rendererOptions = [
                'detailLevel' => $this->settings->get('the-turk-diff.detailLevel', 'line'),
                'separateBlock' => (bool) $this->settings->get('the-turk-diff.separateBlock', true),
                'lineNumbers' => false,
                'wrapperClasses' => ['TheTurkDiff', 'CustomDiff', 'diff-wrapper'],
                'resultForIdenticals' => '<div class="noDiff"><p>'.$this->translator->trans('the-turk-diff.forum.noDiff').'</p></div>',
                'mergeThreshold' => \TheTurk\Diff\Jobs\ArchiveDiffs::sanitizeFloat($this->settings->get('the-turk-diff.mergeThreshold', 0.8)),
            ];

            $attributes['inlineHtml'] = RendererFactory::make('Inline', $rendererOptions)->render($differ);
            $attributes['sideBySideHtml'] = RendererFactory::make('SideBySide', $rendererOptions)->render($differ);
            $attributes['combinedHtml'] = RendererFactory::make('Combined', $rendererOptions)->render($differ);
        }

        $attributes['comparisonBetween'] = json_encode($comparison);

        return $attributes;
    }

    public function render(string $content): string
    {
        if ($this->settings->get('the-turk-diff.textFormatting', true)) {
            return $this->formatter->render($this->formatter->parse($content));
        }

        return htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
    }
}
