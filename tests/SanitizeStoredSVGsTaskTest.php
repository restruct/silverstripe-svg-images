<?php

namespace Restruct\Silverstripe\SVG\Tests;

use Restruct\Silverstripe\SVG\SVGImage;
use Restruct\Silverstripe\SVG\Tasks\SanitizeStoredSVGsTask;
use SilverStripe\Assets\File;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Versioned\Versioned;

/**
 * SanitizeStoredSVGsTask (#20): runs the sanitizer over SVGs already in the asset store.
 *
 * - dry run (default): lists what would change and what the sanitizer refuses; writes nothing;
 * - confirm: sanitizes and writes back, republishing only what was published (unchanged) before;
 * - refused files are left alone, unless unpublish-refused is given together with confirm, which
 *   unpublishes the published ones (never deletes).
 *
 * The version-specific entry points (run() on SS5, execute() on SS6) are thin wrappers; the tests
 * drive the shared sanitizeStored() body so they mean the same thing on both majors.
 */
class SanitizeStoredSVGsTaskTest extends SapphireTest
{
    use SVGTestHelpers;

    protected $usesDatabase = true;

    /**
     * Sanitizable, but not sanitizer output: the script element goes
     */
    private const DIRTY = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
        . '<script>alert(1)</script><rect width="10" height="10"/></svg>';

    /**
     * Refused by the sanitizer: entities declared in the DOCTYPE
     */
    private const REFUSED = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "b">]>'
        . '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->activateTestAssetStore();
    }

    protected function tearDown(): void
    {
        $this->resetTestAssetStore();
        parent::tearDown();
    }

    /**
     * Store an SVG the way it was stored before 3.0: without sanitizing
     */
    private function storeUnsanitized(string $content, string $name, bool $publish = true): SVGImage
    {
        SVGImage::config()->set('sanitize_on_upload', false);
        try {
            return $this->makeSVG($content, $name, $publish);
        } finally {
            SVGImage::config()->set('sanitize_on_upload', true);
        }
    }

    private function runTask(bool $confirm, bool $unpublishRefused = false): array
    {
        $lines = [];
        $result = SanitizeStoredSVGsTask::create()->sanitizeStored(
            $confirm,
            $unpublishRefused,
            true,
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            }
        );
        $result['lines'] = $lines;
        $result['text'] = implode("\n", $lines);

        return $result;
    }

    /**
     * The record as it is on a stage, fresh from the database
     */
    private function onStage(int $id, string $stage): ?File
    {
        return Versioned::get_by_stage(File::class, $stage)->byID($id);
    }

    private function contentOnStage(int $id, string $stage): ?string
    {
        $file = $this->onStage($id, $stage);
        return $file && $file->File->exists() ? $file->File->getString() : null;
    }

    public function testIsListedWithATitle(): void
    {
        $task = SanitizeStoredSVGsTask::create();

        $this->assertSame('Sanitize stored SVGs', $task->getTitle());
        $this->assertTrue($task->isEnabled());
    }

    public function testDryRunChangesNothing(): void
    {
        $svg = $this->storeUnsanitized(self::DIRTY, 'dry.svg');
        $refused = $this->storeUnsanitized(self::REFUSED, 'dry-refused.svg');
        $hash = $svg->getHash();
        $version = (int) $svg->Version;

        $result = $this->runTask(false, true);

        $this->assertSame(1, $result['dirty'], $result['text']);
        $this->assertSame(1, $result['refused']);
        $this->assertSame(0, $result['sanitized']);
        $this->assertSame(0, $result['unpublished']);
        $this->assertStringContainsString('svgtest/dry.svg', $result['text']);
        $this->assertStringContainsString('svgtest/dry-refused.svg', $result['text']);

        $this->assertSame(self::DIRTY, $this->contentOnStage($svg->ID, Versioned::DRAFT));
        $this->assertSame(self::DIRTY, $this->contentOnStage($svg->ID, Versioned::LIVE));
        $this->assertSame($hash, $this->onStage($svg->ID, Versioned::DRAFT)->getHash());
        $this->assertSame($version, (int) $this->onStage($svg->ID, Versioned::DRAFT)->Version);
        $this->assertTrue($this->onStage($refused->ID, Versioned::DRAFT)->isPublished());
    }

    public function testUnpublishRefusedWithoutConfirmDoesNothingAndSaysSo(): void
    {
        $refused = $this->storeUnsanitized(self::REFUSED, 'switch-only.svg');

        $result = $this->runTask(false, true);

        $this->assertStringContainsString('has no effect without', $result['text']);
        $this->assertSame(0, $result['unpublished']);
        $this->assertTrue($this->onStage($refused->ID, Versioned::DRAFT)->isPublished());
        $this->assertSame(self::REFUSED, $this->contentOnStage($refused->ID, Versioned::LIVE));
    }

    public function testConfirmSanitizesADraftAndKeepsItDraft(): void
    {
        $svg = $this->storeUnsanitized(self::DIRTY, 'draft.svg', false);

        $result = $this->runTask(true);

        $this->assertSame(1, $result['sanitized'], $result['text']);
        $this->assertSame(0, $result['republished']);
        $draft = $this->onStage($svg->ID, Versioned::DRAFT);
        $content = $draft->File->getString();
        $this->assertStringNotContainsString('<script', $content);
        $this->assertTrue(SVGImage::is_sanitize_stable($content));
        $this->assertFalse($draft->isPublished(), 'a draft stays a draft');
        $this->assertNull($this->onStage($svg->ID, Versioned::LIVE));
    }

    public function testConfirmSanitizesAPublishedFileAndKeepsItPublished(): void
    {
        $svg = $this->storeUnsanitized(self::DIRTY, 'published.svg');

        $result = $this->runTask(true);

        $this->assertSame(1, $result['sanitized'], $result['text']);
        $this->assertSame(1, $result['republished']);
        $draft = $this->onStage($svg->ID, Versioned::DRAFT);
        $this->assertTrue($draft->isPublished());
        $this->assertFalse($draft->isModifiedOnDraft(), 'published as it was: draft and live the same');
        $live = $this->contentOnStage($svg->ID, Versioned::LIVE);
        $this->assertStringNotContainsString('<script', $live);
        $this->assertTrue(SVGImage::is_sanitize_stable($live));
        $this->assertSame($draft->getHash(), $this->onStage($svg->ID, Versioned::LIVE)->getHash());
    }

    public function testPublishedFileWithUnpublishedDraftChangesKeepsItsState(): void
    {
        # published once, then a new draft (both unsanitized): the draft is sanitized; the live
        # version is not republished from it, because that would publish the pending draft too
        $svg = $this->storeUnsanitized(self::DIRTY, 'modified.svg');
        SVGImage::config()->set('sanitize_on_upload', false);
        $svg->setFromString(str_replace('width="10" height="10"/>', 'width="5" height="5"/>', self::DIRTY), $svg->getFilename());
        $svg->write();
        SVGImage::config()->set('sanitize_on_upload', true);
        $this->assertTrue($svg->isModifiedOnDraft());

        $result = $this->runTask(true);

        $this->assertSame(1, $result['sanitized'], $result['text']);
        $this->assertSame(0, $result['republished']);
        $this->assertSame(1, $result['attention']);
        $this->assertStringContainsString('svgtest/modified.svg', $result['text']);
        $draft = $this->onStage($svg->ID, Versioned::DRAFT);
        $this->assertTrue(SVGImage::is_sanitize_stable($draft->File->getString()));
        $this->assertTrue($draft->isPublished());
        $this->assertTrue($draft->isModifiedOnDraft());
        $this->assertSame(self::DIRTY, $this->contentOnStage($svg->ID, Versioned::LIVE), 'live left as it was');
    }

    public function testRefusedFileIsLeftAloneWithoutTheSwitch(): void
    {
        $refused = $this->storeUnsanitized(self::REFUSED, 'refused.svg');
        $hash = $refused->getHash();

        $result = $this->runTask(true);

        $this->assertSame(1, $result['refused'], $result['text']);
        $this->assertSame(0, $result['unpublished']);
        $this->assertStringContainsString('svgtest/refused.svg', $result['text']);
        $draft = $this->onStage($refused->ID, Versioned::DRAFT);
        $this->assertTrue($draft->isPublished());
        $this->assertSame($hash, $draft->getHash());
        $this->assertSame(self::REFUSED, $this->contentOnStage($refused->ID, Versioned::LIVE));
    }

    public function testRefusedPublishedFileIsUnpublishedWithTheSwitch(): void
    {
        $refused = $this->storeUnsanitized(self::REFUSED, 'unpublish.svg');
        $refusedDraft = $this->storeUnsanitized(self::REFUSED, 'unpublish-draft.svg', false);
        $hash = $refused->getHash();

        $result = $this->runTask(true, true);

        $this->assertSame(2, $result['refused'], $result['text']);
        $this->assertSame(1, $result['unpublished']);
        $this->assertNull($this->onStage($refused->ID, Versioned::LIVE), 'unpublished');
        # never deleted: the draft record and its bytes stay, for an editor to replace
        $draft = $this->onStage($refused->ID, Versioned::DRAFT);
        $this->assertNotNull($draft);
        $this->assertSame($hash, $draft->getHash());
        $this->assertSame(self::REFUSED, $draft->File->getString());
        # a refused draft has nothing to unpublish and is left as it is
        $this->assertSame(self::REFUSED, $this->contentOnStage($refusedDraft->ID, Versioned::DRAFT));
    }

    public function testCleanFilesAreNotWritten(): void
    {
        $svg = $this->makeSVG(null, 'clean.svg');
        $version = (int) $svg->Version;

        $result = $this->runTask(true);

        $this->assertSame(1, $result['clean'], $result['text']);
        $this->assertSame(0, $result['sanitized']);
        $this->assertSame($version, (int) $this->onStage($svg->ID, Versioned::DRAFT)->Version);
    }

    public function testSecondRunIsANoOp(): void
    {
        $svg = $this->storeUnsanitized(self::DIRTY, 'twice.svg');
        $this->runTask(true);
        $version = (int) $this->onStage($svg->ID, Versioned::DRAFT)->Version;

        $result = $this->runTask(true);

        $this->assertSame(0, $result['dirty'], $result['text']);
        $this->assertSame(0, $result['sanitized']);
        $this->assertSame(1, $result['clean']);
        $this->assertSame($version, (int) $this->onStage($svg->ID, Versioned::DRAFT)->Version);
    }

    public function testWorksInChunks(): void
    {
        SanitizeStoredSVGsTask::config()->set('chunk_size', 2);
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = $this->storeUnsanitized(self::DIRTY, "chunk-{$i}.svg", $i % 2 === 0)->ID;
        }

        $result = $this->runTask(true);

        $this->assertSame(5, $result['scanned'], $result['text']);
        $this->assertSame(5, $result['sanitized']);
        $this->assertSame(2, $result['republished']);
        foreach ($ids as $id) {
            $this->assertTrue(SVGImage::is_sanitize_stable($this->contentOnStage($id, Versioned::DRAFT)));
        }
    }

    public function testSummaryReportsTheCounts(): void
    {
        $this->storeUnsanitized(self::DIRTY, 'count.svg');
        $result = $this->runTask(true);

        $this->assertMatchesRegularExpression('/Scanned:\D*1\b/', $result['text']);
        $this->assertMatchesRegularExpression('/Sanitized:\D*1\b/', $result['text']);
        $this->assertMatchesRegularExpression('/Republished:\D*1\b/', $result['text']);
    }
}
