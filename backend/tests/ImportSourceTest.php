<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Tests;

use MoodleEnrolmentSync\Import\ImportSource;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportSourceTest extends TestCase
{
    private string $originalPath;

    /** @var list<ImportSource> */
    private array $snapshots = [];

    protected function setUp(): void
    {
        $this->originalPath = tempnam(sys_get_temp_dir(), 'enrolment-sync-source-');
        self::assertNotFalse(file_put_contents($this->originalPath, "header\nrow,one\n"));
    }

    protected function tearDown(): void
    {
        foreach ($this->snapshots as $snapshot) {
            $snapshot->cleanup();
        }

        if (is_file($this->originalPath)) {
            unlink($this->originalPath);
        }
    }

    public function testSnapshotBytesAndSha256MatchTheSource(): void
    {
        $source = $this->snapshot();

        self::assertSame(
            file_get_contents($this->originalPath),
            file_get_contents($source->snapshotPath),
        );
        self::assertSame(hash_file('sha256', $this->originalPath), $source->sha256);
        $source->verify();
    }

    public function testChangingOriginalAfterSnapshotDoesNotChangeSnapshotBytes(): void
    {
        $source = $this->snapshot();
        file_put_contents($this->originalPath, "different source\n");

        $source->verify();

        self::assertSame("header\nrow,one\n", file_get_contents($source->snapshotPath));
        self::assertFileExists($this->originalPath);
    }

    public function testSnapshotTamperingIsDetected(): void
    {
        $source = $this->snapshot();
        self::assertTrue(chmod($source->snapshotPath, 0600));
        self::assertNotFalse(file_put_contents($source->snapshotPath, "tampered\n"));

        $this->expectException(RuntimeException::class);
        $source->verify();
    }

    public function testMissingSourceIsRejectedWithoutDeletingCallerFile(): void
    {
        $missingPath = $this->originalPath . '-missing';

        try {
            ImportSource::create($missingPath);
            self::fail('Missing input must not produce a snapshot.');
        } catch (RuntimeException) {
            self::assertFileExists($this->originalPath);
        }
    }

    public function testUnreadableSourceIsRejectedWhenPermissionsCanEnforceIt(): void
    {
        if (!chmod($this->originalPath, 0000) || is_readable($this->originalPath)) {
            chmod($this->originalPath, 0600);
            self::markTestSkipped('The current test user can still read mode-0000 files.');
        }

        try {
            ImportSource::create($this->originalPath);
            self::fail('Unreadable input must not produce a snapshot.');
        } catch (RuntimeException) {
            self::assertFileExists($this->originalPath);
        } finally {
            chmod($this->originalPath, 0600);
        }
    }

    public function testCleanupRemovesOnlyTheOwnedSnapshot(): void
    {
        $source = $this->snapshot();
        $snapshotPath = $source->snapshotPath;

        $source->cleanup();

        self::assertFileDoesNotExist($snapshotPath);
        self::assertFileExists($this->originalPath);
        $source->cleanup();
    }

    public function testVerificationRejectsSnapshotThatCannotBeOpened(): void
    {
        $source = $this->snapshot();
        $source->cleanup();

        $this->expectException(RuntimeException::class);
        $source->verify();
    }

    private function snapshot(): ImportSource
    {
        $source = ImportSource::create($this->originalPath);
        $this->snapshots[] = $source;
        return $source;
    }
}
