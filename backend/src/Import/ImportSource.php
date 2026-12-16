<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use RuntimeException;
use Throwable;

/**
 * Owns a private CSV snapshot for trusted, application-managed local use.
 *
 * The caller owns its lifecycle and must call cleanup() only after all
 * reconciliation, Preview, and Apply operations using it have finished. Only
 * this class should receive a writable snapshot handle. Read-only permissions
 * and flock are cooperative protections, not absolute protection from another
 * process with write access.
 */
final readonly class ImportSource
{
    private const int COPY_CHUNK_SIZE = 65_536;

    private function __construct(
        public string $snapshotPath,
        public string $sha256,
    ) {
    }

    public static function create(string $sourcePath): self
    {
        $source = @fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new RuntimeException('CSV source could not be opened for reading.');
        }

        $snapshotPath = tempnam(sys_get_temp_dir(), 'moodle-enrolment-');
        if ($snapshotPath === false) {
            fclose($source);
            throw new RuntimeException('Temporary CSV snapshot could not be created.');
        }

        $snapshot = @fopen($snapshotPath, 'wb');
        if ($snapshot === false) {
            fclose($source);
            if (!@unlink($snapshotPath)) {
                throw new RuntimeException('Temporary CSV snapshot could not be opened or removed.');
            }

            throw new RuntimeException('Temporary CSV snapshot could not be opened for writing.');
        }

        try {
            $hash = hash_init('sha256');
            while (!feof($source)) {
                $chunk = fread($source, self::COPY_CHUNK_SIZE);
                if ($chunk === false) {
                    throw new RuntimeException('CSV source could not be read completely.');
                }

                if ($chunk === '') {
                    if (feof($source)) {
                        break;
                    }

                    throw new RuntimeException('CSV source returned an empty read before EOF.');
                }

                hash_update($hash, $chunk);
                self::writeAll($snapshot, $chunk);
            }

            if (!fflush($snapshot) || !fsync($snapshot)) {
                throw new RuntimeException('Temporary CSV snapshot could not be finalized.');
            }

            if (!fclose($snapshot)) {
                $snapshot = null;
                throw new RuntimeException('Temporary CSV snapshot could not be closed.');
            }
            $snapshot = null;

            if (!chmod($snapshotPath, 0400)) {
                throw new RuntimeException('Temporary CSV snapshot could not be made read-only.');
            }

            if (!fclose($source)) {
                $source = null;
                throw new RuntimeException('CSV source could not be closed after copying.');
            }
            $source = null;

            $importSource = new self($snapshotPath, hash_final($hash));
            $stream = $importSource->openVerifiedStream();
            $importSource->closeStream($stream);

            return $importSource;
        } catch (Throwable $error) {
            if (is_resource($snapshot)) {
                fclose($snapshot);
            }
            if (is_resource($source)) {
                fclose($source);
            }
            if (file_exists($snapshotPath) && !@unlink($snapshotPath)) {
                throw new RuntimeException(
                    'Incomplete CSV snapshot could not be removed.',
                    0,
                    $error,
                );
            }

            throw $error;
        }
    }

    /** @return resource */
    public function openVerifiedStream(): mixed
    {
        $stream = @fopen($this->snapshotPath, 'rb');
        if ($stream === false) {
            throw new RuntimeException('CSV snapshot could not be opened.');
        }

        if (!flock($stream, LOCK_SH)) {
            fclose($stream);
            throw new RuntimeException('CSV snapshot could not be locked for reading.');
        }

        try {
            $this->verifyStream($stream);
            return $stream;
        } catch (Throwable $error) {
            flock($stream, LOCK_UN);
            fclose($stream);
            throw $error;
        }
    }

    public function verify(): void
    {
        $stream = $this->openVerifiedStream();
        $this->closeStream($stream);
    }

    /** @param resource $stream */
    public function verifyStream(mixed $stream): void
    {
        if (!is_resource($stream) || fseek($stream, 0) !== 0) {
            throw new RuntimeException('CSV snapshot could not be rewound for verification.');
        }

        $hash = hash_init('sha256');
        while (!feof($stream)) {
            $chunk = fread($stream, self::COPY_CHUNK_SIZE);
            if ($chunk === false) {
                throw new RuntimeException('CSV snapshot could not be read for verification.');
            }

            if ($chunk === '') {
                if (feof($stream)) {
                    break;
                }

                throw new RuntimeException('CSV snapshot returned an empty read before EOF.');
            }

            hash_update($hash, $chunk);
        }

        if (!hash_equals($this->sha256, hash_final($hash))) {
            throw new RuntimeException('CSV snapshot digest does not match its expected SHA-256.');
        }

        if (fseek($stream, 0) !== 0) {
            throw new RuntimeException('CSV snapshot could not be rewound after verification.');
        }
    }

    /** @param resource $stream */
    public function closeStream(mixed $stream): void
    {
        if (!is_resource($stream)) {
            return;
        }

        $unlocked = flock($stream, LOCK_UN);
        $closed = fclose($stream);
        if (!$unlocked || !$closed) {
            throw new RuntimeException('CSV snapshot stream could not be closed cleanly.');
        }
    }

    /** Remove the snapshot after all operations using it have finished. */
    public function cleanup(): void
    {
        if (!file_exists($this->snapshotPath) && !is_link($this->snapshotPath)) {
            return;
        }

        if (!@unlink($this->snapshotPath)) {
            throw new RuntimeException('Temporary CSV snapshot could not be removed.');
        }
    }

    /** @param resource $stream */
    private static function writeAll(mixed $stream, string $chunk): void
    {
        $length = strlen($chunk);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Temporary CSV snapshot could not be written completely.');
            }

            $offset += $written;
        }
    }
}
