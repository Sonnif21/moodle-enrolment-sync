<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use Generator;
use LogicException;

final class InFileClassifier
{
    public function __construct(private readonly RecordValidator $validator)
    {
    }

    /**
     * The source must return a fresh iterable on each call. It is read twice so that
     * every valid row in a conflicting email/course group can be reported as a conflict.
     *
     * @param callable(): iterable<CsvRecord> $recordSource
     * @return Generator<int, InFileDecision>
     */
    public function classify(callable $recordSource): Generator
    {
        $pairStates = [];
        foreach ($recordSource() as $record) {
            $validation = $this->validator->validate($record);
            if ($validation->fields === null) {
                continue;
            }

            $key = $this->pairKey($validation->fields);
            $pairStates[$key] ??= new InFilePairState();
            $pairStates[$key]->addRole($validation->fields['role']);
        }

        foreach ($recordSource() as $record) {
            $validation = $this->validator->validate($record);
            if ($validation->fields === null) {
                if ($validation->reason === null) {
                    throw new LogicException('Invalid records must include a reason.');
                }

                yield new InFileDecision(
                    $record->rowNumber,
                    null,
                    'skip',
                    $validation->reason,
                    $record->fields,
                );
                continue;
            }

            $fields = $validation->fields;
            $pairState = $pairStates[$this->pairKey($fields)];
            if ($pairState->hasRoleConflict()) {
                yield new InFileDecision(
                    $record->rowNumber,
                    null,
                    'conflict',
                    'role_conflict_in_file',
                    $record->fields,
                );
                continue;
            }

            $classification = $pairState->classifySourceUpdatedAt($fields['source_updated_at']);
            if ($classification === 'candidate') {
                yield new InFileDecision($record->rowNumber, $fields, null, 'ok');
                continue;
            }

            yield new InFileDecision(
                $record->rowNumber,
                null,
                'skip',
                $classification,
                $record->fields,
            );
        }
    }

    /** @param array<string, string|null> $fields */
    private function pairKey(array $fields): string
    {
        $email = $fields['email'];
        $courseCode = $fields['course_code'];

        return pack('N', strlen($email)) . $email . $courseCode;
    }
}
