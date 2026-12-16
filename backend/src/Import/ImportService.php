<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use DateTimeImmutable;
use LogicException;
use MoodleEnrolmentSync\Database\EnrolmentRepository;
use RuntimeException;

final class ImportService
{
    public function __construct(
        private readonly CsvReader $csvReader,
        private readonly InFileClassifier $classifier,
        private readonly EnrolmentRepository $repository,
    ) {
    }

    /**
     * Streams provisional row outcomes; successful return means the read-only
     * transaction and final snapshot verification completed.
     *
     * @param callable(InFileDecision): void $resultSink
     */
    public function preview(ImportSource $source, callable $resultSink): void
    {
        $stream = $source->openVerifiedStream();
        try {
            $this->repository->withReadOnlySnapshot(function () use (
                $source,
                $stream,
                $resultSink,
            ): void {
                $this->process($source, $stream, $resultSink, false);
                $source->closeStream($stream);
            });
        } finally {
            $source->closeStream($stream);
        }
    }

    /**
     * Result callbacks are provisional until this method returns after commit.
     * Callers that publish a report should finalize it only after successful return.
     *
     * @param callable(InFileDecision): void $resultSink
     */
    public function apply(ImportSource $source, callable $resultSink): void
    {
        $stream = $source->openVerifiedStream();
        try {
            $this->repository->withImportLock(function () use (
                $source,
                $stream,
                $resultSink,
            ): void {
                $this->process($source, $stream, $resultSink, true);
                $source->closeStream($stream);
            });
        } finally {
            $source->closeStream($stream);
        }
    }

    /** @param callable(InFileDecision): void $resultSink */
    private function process(
        ImportSource $source,
        mixed $stream,
        callable $resultSink,
        bool $persist,
    ): void {
        $recordSource = function () use ($stream): iterable {
            if (fseek($stream, 0) !== 0) {
                throw new RuntimeException('CSV snapshot could not be rewound for parsing.');
            }

            yield from $this->csvReader->records($stream);
        };

        foreach ($this->classifier->classify($recordSource) as $decision) {
            if ($decision->action === null && $decision->fields === null) {
                throw new LogicException('A candidate decision must contain validated fields.');
            }

            $finalDecision = $decision->action === null
                ? $this->reconcileCandidate($decision, $persist)
                : $decision;
            $resultSink($finalDecision);
        }

        $source->verifyStream($stream);
    }

    private function reconcileCandidate(InFileDecision $decision, bool $persist): InFileDecision
    {
        $fields = $decision->fields;
        $stored = $this->repository->find($fields['email'], $fields['course_code']);

        if ($stored === null) {
            if ($persist) {
                $this->repository->insert($fields);
            }
            return new InFileDecision(
                $decision->rowNumber,
                $fields,
                'create',
                'ok',
                $decision->sourceFields,
            );
        }

        return $this->reconcileAgainstStored($decision, $stored, $persist);
    }

    /** @param array<string, mixed> $stored */
    private function reconcileAgainstStored(
        InFileDecision $decision,
        array $stored,
        bool $persist,
    ): InFileDecision
    {
        $fields = $decision->fields;
        $incomingTimestamp = new DateTimeImmutable($fields['source_updated_at']);
        $storedTimestamp = new DateTimeImmutable((string) $stored['source_updated_at']);

        if ($incomingTimestamp < $storedTimestamp) {
            return new InFileDecision(
                $decision->rowNumber,
                null,
                'skip',
                'stale_source',
                $decision->sourceFields,
            );
        }

        $sameFields = $this->hasSamePersistedFields($fields, $stored);
        if ($this->sameTimestamp($incomingTimestamp, $storedTimestamp) && $sameFields) {
            return new InFileDecision(
                $decision->rowNumber,
                $fields,
                'unchanged',
                'ok',
                $decision->sourceFields,
            );
        }

        if (!$persist) {
            return new InFileDecision(
                $decision->rowNumber,
                $fields,
                'update',
                'ok',
                $decision->sourceFields,
            );
        }

        if (!$this->repository->updateIfNotOlder($fields)) {
            $latest = $this->repository->find($fields['email'], $fields['course_code']);
            if ($latest === null) {
                throw new RuntimeException('Enrolment disappeared during reconciliation.');
            }

            $latestTimestamp = new DateTimeImmutable((string) $latest['source_updated_at']);
            if ($incomingTimestamp < $latestTimestamp) {
                return new InFileDecision(
                    $decision->rowNumber,
                    null,
                    'skip',
                    'stale_source',
                    $decision->sourceFields,
                );
            }

            if (
                $this->sameTimestamp($incomingTimestamp, $latestTimestamp)
                && $this->hasSamePersistedFields($fields, $latest)
            ) {
                return new InFileDecision(
                    $decision->rowNumber,
                    $fields,
                    'unchanged',
                    'ok',
                    $decision->sourceFields,
                );
            }

            throw new RuntimeException('Enrolment changed during reconciliation.');
        }

        return new InFileDecision(
            $decision->rowNumber,
            $fields,
            'update',
            'ok',
            $decision->sourceFields,
        );
    }

    /** @param array<string, string|null> $incoming
     * @param array<string, mixed> $stored
     */
    private function hasSamePersistedFields(array $incoming, array $stored): bool
    {
        foreach (['first_name', 'last_name', 'role', 'status'] as $field) {
            if ($incoming[$field] !== $stored[$field]) {
                return false;
            }
        }

        foreach (['starts_at', 'ends_at'] as $field) {
            $incomingTimestamp = new DateTimeImmutable($incoming[$field]);
            $storedTimestamp = new DateTimeImmutable((string) $stored[$field]);
            if (!$this->sameTimestamp($incomingTimestamp, $storedTimestamp)) {
                return false;
            }
        }

        if (array_key_exists('notes', $incoming)) {
            $incomingNotes = $incoming['notes'] === '' ? null : $incoming['notes'];
            if ($incomingNotes !== $stored['notes']) {
                return false;
            }
        }

        return true;
    }

    private function sameTimestamp(DateTimeImmutable $left, DateTimeImmutable $right): bool
    {
        return $left->format('U.u') === $right->format('U.u');
    }
}
