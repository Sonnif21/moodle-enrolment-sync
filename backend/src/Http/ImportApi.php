<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Http;

use InvalidArgumentException;
use LengthException;
use MoodleEnrolmentSync\Import\CsvFormatException;
use MoodleEnrolmentSync\Import\ImportService;
use MoodleEnrolmentSync\Import\ImportSource;
use MoodleEnrolmentSync\Import\InFileDecision;
use PDOException;
use RuntimeException;
use Throwable;

final class ImportApi
{
    private const int MAX_UPLOAD_BYTES = 128 * 1024 * 1024;

    public function __construct(private readonly ImportService $importService)
    {
    }

    /** @param array<string, string> $server
     * @param array<string, mixed> $files
     */
    public function handle(string $method, string $requestUri, array $server, array $files): void
    {
        $path = parse_url($requestUri, PHP_URL_PATH);
        $mode = match ($path) {
            '/api/import/preview' => 'preview',
            '/api/import/apply' => 'apply',
            default => null,
        };

        if ($mode === null) {
            $this->sendError(404, 'Endpoint not found.');
            return;
        }

        if ($method !== 'POST') {
            header('Allow: POST');
            $this->sendError(405, 'Method not allowed.');
            return;
        }

        $source = null;
        $report = false;
        $failureStatus = null;
        $failureMessage = null;

        try {
            $uploadPath = $this->uploadedFilePath($server, $files);
            $source = ImportSource::create($uploadPath);
            $report = tmpfile();
            if ($report === false) {
                throw new RuntimeException('Temporary response could not be created.');
            }

            $this->writeAll($report, '{"rows":[');
            $firstRow = true;
            $resultSink = function (InFileDecision $decision) use ($report, &$firstRow): void {
                if (!$firstRow) {
                    $this->writeAll($report, ',');
                }
                $firstRow = false;

                $row = [
                    'line' => $decision->rowNumber,
                    'action' => $decision->action,
                    'reason' => $decision->reason,
                ];
                if (in_array($decision->action, ['skip', 'conflict'], true)) {
                    $row['source'] = $decision->sourceFields;
                }
                $this->writeAll($report, json_encode($row, JSON_THROW_ON_ERROR));
            };

            if ($mode === 'preview') {
                $this->importService->preview($source, $resultSink);
            } else {
                $this->importService->apply($source, $resultSink);
            }

            $this->writeAll($report, ']}');
        } catch (LengthException $error) {
            $failureStatus = 413;
            $failureMessage = $error->getMessage();
        } catch (InvalidArgumentException $error) {
            $failureStatus = 400;
            $failureMessage = $error->getMessage();
        } catch (CsvFormatException) {
            $failureStatus = 422;
            $failureMessage = 'CSV is malformed or its headers or rows are invalid.';
        } catch (PDOException) {
            $failureStatus = 500;
            $failureMessage = 'Database operation failed.';
        } catch (Throwable) {
            $failureStatus = 500;
            $failureMessage = 'Import could not be completed.';
        }

        if ($source instanceof ImportSource) {
            try {
                $source->cleanup();
                $source = null;
            } catch (Throwable) {
                if ($failureStatus === null) {
                    $failureStatus = 500;
                    $failureMessage = 'Temporary source could not be removed.';
                }
            }
        }

        if ($failureStatus !== null) {
            $this->sendError($failureStatus, $failureMessage ?? 'Request failed.');
            if (is_resource($report)) {
                fclose($report);
            }
            return;
        }

        try {
            if (!is_resource($report) || !fflush($report) || fseek($report, 0) !== 0) {
                throw new RuntimeException('Temporary response could not be finalized.');
            }

            $this->sendStream($report);
        } catch (Throwable) {
            if (!headers_sent()) {
                $this->sendError(500, 'Response could not be prepared.');
            }
        } finally {
            if (is_resource($report)) {
                fclose($report);
            }
        }
    }

    /** @param array<string, string> $server
     * @param array<string, mixed> $files
     */
    private function uploadedFilePath(array $server, array $files): string
    {
        if (!isset($files['file'])) {
            $contentLength = (int) ($server['CONTENT_LENGTH'] ?? 0);
            $postLimit = $this->iniSizeBytes((string) ini_get('post_max_size'));
            if ($postLimit > 0 && $contentLength > $postLimit) {
                throw new LengthException('Uploaded request exceeds the configured size limit.');
            }
            throw new InvalidArgumentException('Upload field "file" is required.');
        }

        $file = $files['file'];
        if (!is_array($file) || !isset($file['error']) || !is_int($file['error'])) {
            throw new InvalidArgumentException('Upload field "file" is invalid.');
        }

        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            throw new LengthException('Uploaded file exceeds the configured size limit.');
        }
        if ($file['error'] === UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('Upload field "file" is required.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('The uploaded file could not be received.');
        }

        $temporaryPath = $file['tmp_name'] ?? null;
        if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
            throw new InvalidArgumentException('Uploaded file is invalid.');
        }

        $actualSize = filesize($temporaryPath);
        if ($actualSize === false) {
            throw new RuntimeException('Uploaded file size could not be checked.');
        }
        if ($actualSize > self::MAX_UPLOAD_BYTES) {
            throw new LengthException('Uploaded file exceeds the 128 MiB limit.');
        }

        return $temporaryPath;
    }

    private function iniSizeBytes(string $value): int
    {
        if (preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $value, $matches) !== 1) {
            return 0;
        }

        $unit = strtoupper($matches[2]);
        $multiplier = match ($unit) {
            'K' => 1024,
            'M' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            default => 1,
        };
        $number = (int) $matches[1];
        if ($number > intdiv(PHP_INT_MAX, $multiplier)) {
            return PHP_INT_MAX;
        }

        return $number * $multiplier;
    }

    /** @param resource $report */
    private function sendStream(mixed $report): void
    {
        $stat = fstat($report);
        if ($stat === false || !isset($stat['size'])) {
            throw new RuntimeException('Temporary response size could not be checked.');
        }

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . $stat['size']);
        header('X-Content-Type-Options: nosniff');

        while (!feof($report)) {
            $chunk = fread($report, 65_536);
            if ($chunk === false) {
                throw new RuntimeException('Temporary response could not be read.');
            }
            if ($chunk === '') {
                if (feof($report)) {
                    break;
                }
                throw new RuntimeException('Temporary response ended unexpectedly.');
            }
            echo $chunk;
        }
    }

    private function sendError(int $status, string $message): void
    {
        $body = json_encode(['error' => ['message' => $message]], JSON_THROW_ON_ERROR);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        header('X-Content-Type-Options: nosniff');
        echo $body;
    }

    /** @param resource $stream */
    private function writeAll(mixed $stream, string $content): void
    {
        $length = strlen($content);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Temporary response could not be written.');
            }
            $offset += $written;
        }
    }
}
