<?php

namespace Restruct\Silverstripe\SVG\Tasks;

use Psr\Log\LoggerInterface;
use Restruct\Silverstripe\SVG\SVGImage;
use Restruct\Silverstripe\SVG\UnsafeSVGException;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\Versioned\Versioned;

/**
 * SanitizeStoredSVGsTask - runs the sanitizer over SVGs that are already in the asset store.
 *
 * Before 3.0 nothing was sanitized on upload, and up to 3.0.0 a file the sanitizer could not parse
 * was stored as uploaded; 3.0+ sanitizes new and replaced files only (#20).
 *
 * Usage (Silverstripe 6):
 *   vendor/bin/sake tasks:SanitizeStoredSVGsTask                                  # dry run
 *   vendor/bin/sake tasks:SanitizeStoredSVGsTask --confirm
 *   vendor/bin/sake tasks:SanitizeStoredSVGsTask --confirm --unpublish-refused
 *
 * Usage (Silverstripe 5):
 *   vendor/bin/sake dev/tasks/SanitizeStoredSVGsTask
 *   vendor/bin/sake dev/tasks/SanitizeStoredSVGsTask confirm=1
 *   vendor/bin/sake dev/tasks/SanitizeStoredSVGsTask confirm=1 unpublish-refused=1
 *
 * Per File record holding an .svg (any class), draft and live versions:
 * - dry run: lists what would be sanitized and what the sanitizer refuses; writes nothing;
 * - confirm: writes the sanitized content back to the draft (a new version, as a replaced file
 *   would be) and publishes it again when the record was published with no pending draft
 *   changes, so draft/live state stays as it was. A published record whose draft has unpublished
 *   changes is not republished (that would publish those changes too): its draft is sanitized,
 *   the live version is listed as needing attention and left as it is;
 * - refused files are listed and left alone; with unpublish-refused (only together with
 *   confirm) a refused published version is unpublished. Nothing is ever deleted.
 *
 * Only the sanitizer (enshrined/svg-sanitize) reads the markup: nothing is rendered or rasterised.
 * Works through the records in chunks (chunk_size), and is idempotent: sanitizer output passes
 * through the sanitizer unchanged, so a second run finds nothing to do.
 *
 * The entry point (run() on SS5, execute() on SS6) and getDescription() come from
 * SanitizeStoredSVGsTaskEntryPoint; see ClearSVGVariantsTaskEntryPoint for why.
 */
class SanitizeStoredSVGsTask extends BuildTask
{
    use SanitizeStoredSVGsTaskEntryPoint;

    /**
     * Silverstripe 5 URL segment (dev/tasks/SanitizeStoredSVGsTask). Inert config on Silverstripe 6.
     *
     * @config
     */
    private static $segment = 'SanitizeStoredSVGsTask';

    /**
     * Records read per query
     *
     * @config
     */
    private static $chunk_size = 100;

    /**
     * Silverstripe 6 command name (sake tasks:SanitizeStoredSVGsTask); see ClearSVGVariantsTask
     */
    protected static string $commandName = 'SanitizeStoredSVGsTask';

    public function __construct()
    {
        parent::__construct();
        // Assigned rather than declared: BuildTask::$title is untyped on SS5 and `string` on SS6
        $this->title = 'Sanitize stored SVGs';
    }

    /**
     * Version-neutral body of the task.
     *
     * Counts are per record: scanned, clean (nothing to do), dirty (draft not sanitizer output),
     * sanitized (draft written back), republished, refused (draft or live refused by the
     * sanitizer), unpublished, attention (live version not sanitized but left, see the class
     * docblock), missing (no stored file to read).
     *
     * @param bool $confirm Sanitize and write back (false = dry run)
     * @param bool $unpublishRefused Unpublish refused published versions (only with $confirm)
     * @param bool $verbose Also list clean and missing files
     * @param callable $writeln function (string $line): void - lines may carry <info>/<comment> tags
     * @return array<string, int>
     */
    public function sanitizeStored(bool $confirm, bool $unpublishRefused, bool $verbose, callable $writeln): array
    {
        $counts = array_fill_keys(
            ['scanned', 'clean', 'dirty', 'sanitized', 'republished', 'refused', 'unpublished', 'attention', 'missing'],
            0
        );

        if (!$confirm) {
            $writeln('<comment>DRY RUN - nothing is written. Add ' . $this->confirmHint() . ' to sanitize.</comment>');
            if ($unpublishRefused) {
                $writeln('<comment>' . $this->unpublishHint() . ' has no effect without ' . $this->confirmHint()
                    . ': nothing is unpublished.</comment>');
            }
            $writeln('');
        }

        $staged = File::has_extension(Versioned::class) && File::singleton()->hasStages();
        $chunkSize = max(1, (int)static::config()->get('chunk_size'));

        foreach (array_chunk($this->svgFileIDs($staged), $chunkSize) as $ids) {
            $drafts = $this->recordsByID($ids, $staged ? Versioned::DRAFT : null);
            $lives = $staged ? $this->recordsByID($ids, Versioned::LIVE) : [];
            foreach ($ids as $id) {
                $this->processRecord($drafts[$id] ?? null, $lives[$id] ?? null, $staged, $confirm, $unpublishRefused, $verbose, $writeln, $counts);
            }
            # one chunk's records are not needed any more
            unset($drafts, $lives);
            gc_collect_cycles();
        }

        $writeln('');
        $writeln('<info>Summary</info>' . ($confirm ? '' : ' (dry run)'));
        $writeln("Scanned: <comment>{$counts['scanned']}</comment>");
        $writeln("Clean: <comment>{$counts['clean']}</comment>");
        if ($confirm) {
            $writeln("Sanitized: <comment>{$counts['sanitized']}</comment>");
            $writeln("Republished: <comment>{$counts['republished']}</comment>");
        } else {
            $writeln("Would be sanitized: <comment>{$counts['dirty']}</comment>");
        }
        $writeln("Refused by the sanitizer: <comment>{$counts['refused']}</comment>");
        if ($confirm && $unpublishRefused) {
            $writeln("Unpublished: <comment>{$counts['unpublished']}</comment>");
        }
        $writeln("Published version left unsanitized (needs attention): <comment>{$counts['attention']}</comment>");
        $writeln("No stored file: <comment>{$counts['missing']}</comment>");

        if ($confirm) {
            # a record of what a real run changed, for whoever reads the logs later
            Injector::inst()->get(LoggerInterface::class)->info(sprintf(
                'SanitizeStoredSVGsTask: scanned %d, sanitized %d, republished %d, refused %d, unpublished %d, attention %d, missing %d',
                $counts['scanned'],
                $counts['sanitized'],
                $counts['republished'],
                $counts['refused'],
                $counts['unpublished'],
                $counts['attention'],
                $counts['missing']
            ));
        }

        return $counts;
    }

    /**
     * IDs of every File record whose file name ends in .svg (any case), on either stage
     *
     * @return int[]
     */
    protected function svgFileIDs(bool $staged): array
    {
        $stages = $staged ? [Versioned::DRAFT, Versioned::LIVE] : [null];
        $ids = [];
        foreach ($stages as $stage) {
            $list = $stage ? Versioned::get_by_stage(File::class, $stage) : File::get();
            foreach ($list->filter('FileFilename:EndsWith:nocase', '.svg')->column('ID') as $id) {
                $ids[(int)$id] = (int)$id;
            }
        }
        ksort($ids);

        return array_values($ids);
    }

    /**
     * @param int[] $ids
     * @return array<int, File>
     */
    protected function recordsByID(array $ids, ?string $stage): array
    {
        $list = $stage ? Versioned::get_by_stage(File::class, $stage) : File::get();
        $records = [];
        foreach ($list->byIDs($ids) as $record) {
            $records[(int)$record->ID] = $record;
        }

        return $records;
    }

    /**
     * One File record: its draft (null when deleted from draft) and live version (null when not
     * published, or when File is not staged)
     *
     * @param array<string, int> $counts
     */
    protected function processRecord(
        ?File $draft,
        ?File $live,
        bool $staged,
        bool $confirm,
        bool $unpublishRefused,
        bool $verbose,
        callable $writeln,
        array &$counts
    ): void {
        $record = $draft ?? $live;
        if (!$record) {
            return;
        }
        $counts['scanned']++;
        $label = "#{$record->ID} {$record->getFilename()}";

        # Live serves exactly the draft's file: then the record is "published, no pending changes"
        $liveIsDraft = $draft && $live
            && $draft->getFilename() === $live->getFilename()
            && $draft->getHash() === $live->getHash();

        $draftCheck = $draft ? $this->check($draft) : null;
        $liveCheck = $live && !$liveIsDraft ? $this->check($live) : null;
        $refused = false;
        $flagged = false;

        # --- the draft (or the only version, when File is not staged) ---
        if ($draftCheck) {
            switch ($draftCheck['status']) {
                case 'missing':
                    $counts['missing']++;
                    $flagged = true;
                    if ($verbose) {
                        $writeln("{$label} - no stored file, skipped");
                    }
                    break;
                case 'dirty':
                    $counts['dirty']++;
                    $flagged = true;
                    $republish = $liveIsDraft;
                    if ($confirm) {
                        $this->writeBack($draft, $draftCheck['clean'], $republish, $staged);
                        $counts['sanitized']++;
                        if ($republish) {
                            $counts['republished']++;
                        }
                        $writeln("{$label} - <info>sanitized</info>" . ($republish ? ' and republished' : ''));
                    } else {
                        $writeln("{$label} - would be sanitized" . ($republish ? ' and republished' : ''));
                    }
                    break;
                case 'refused':
                    $refused = true;
                    $flagged = true;
                    $this->handleRefused($draft, $label, $draftCheck['reason'], $liveIsDraft, $confirm, $unpublishRefused, $writeln, $counts);
                    break;
            }
        }

        # --- a live version that differs from the draft (or the only one left) ---
        if ($liveCheck) {
            switch ($liveCheck['status']) {
                case 'dirty':
                    $counts['attention']++;
                    $flagged = true;
                    $writeln("{$label} - <comment>the published version is not sanitized</comment>, but "
                        . ($draft ? 'the draft has unpublished changes' : 'the file was deleted from draft')
                        . ', so it is not republished: left as it is. Review and publish (or replace) it.');
                    break;
                case 'refused':
                    $flagged = true;
                    $refused = true;
                    $this->handleRefused($draft ?? $live, "{$label} (published version)", $liveCheck['reason'], true, $confirm, $unpublishRefused, $writeln, $counts);
                    break;
            }
        }

        if ($refused) {
            $counts['refused']++;
        }
        if (!$flagged) {
            $counts['clean']++;
            if ($verbose) {
                $writeln("{$label} - clean");
            }
        }
    }

    /**
     * A version the sanitizer refuses: listed, and unpublished only when asked to and confirmed
     *
     * @param bool $published Whether this version is the one Live serves
     * @param array<string, int> $counts
     */
    protected function handleRefused(
        File $record,
        string $label,
        string $reason,
        bool $published,
        bool $confirm,
        bool $unpublishRefused,
        callable $writeln,
        array &$counts
    ): void {
        $line = "{$label} - <comment>refused by the sanitizer</comment>: {$reason}";
        if (!$published) {
            $writeln("{$line} Left as it is (not published).");
            return;
        }
        if ($confirm && $unpublishRefused) {
            $record->doUnpublish();
            $counts['unpublished']++;
            $writeln("{$line} <info>Unpublished</info> (the draft is kept).");
            return;
        }
        $writeln("{$line} Left as it is; it is published: " . $this->confirmHint() . ' ' . $this->unpublishHint()
            . ' unpublishes it.');
    }

    /**
     * What the sanitizer makes of a stored version
     *
     * @return array{status: string, clean?: string, reason?: string}
     */
    protected function check(File $file): array
    {
        if (!$file->File->exists()) {
            return ['status' => 'missing'];
        }
        $content = (string)$file->File->getString();
        if ($content === '') {
            return ['status' => 'missing'];
        }
        try {
            $clean = SVGImage::sanitize_content(
                $content,
                (bool)SVGImage::config()->get('sanitize_remove_remote_references')
            );
        } catch (UnsafeSVGException $e) {
            return ['status' => 'refused', 'reason' => $e->getMessage()];
        }

        return $clean === $content ? ['status' => 'clean'] : ['status' => 'dirty', 'clean' => $clean];
    }

    /**
     * Write sanitized content back to the draft, as replacing the file would, and publish it
     * again when the record was published with no pending changes. The draft is a new version;
     * the unsanitized bytes are handled by core as for any replaced file (see README).
     */
    protected function writeBack(File $draft, string $clean, bool $republish, bool $staged): void
    {
        $write = function () use ($draft, $clean, $republish): void {
            $draft->setFromString($clean, $draft->getFilename());
            $draft->write();
            if ($republish) {
                $draft->publishSingle();
            }
        };

        if (!$staged) {
            $write();
            return;
        }
        # the draft is written in draft mode, whatever mode the task runs in (a CLI request reads Live)
        Versioned::withVersionedMode(function () use ($write): void {
            Versioned::set_stage(Versioned::DRAFT);
            $write();
        });
    }
}
