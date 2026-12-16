<?php

declare(strict_types=1);

namespace MoodleEnrolmentSync\Import;

use LogicException;

final class InFilePairState
{
    private const int STUDENT = 1;

    private const int TEACHER = 2;

    private const int ASSISTANT = 4;

    private int $roleMask = 0;

    public ?string $latestSourceUpdatedAt = null;

    public function addRole(string $role): void
    {
        $this->roleMask |= match ($role) {
            'student' => self::STUDENT,
            'teacher' => self::TEACHER,
            'assistant' => self::ASSISTANT,
            default => throw new LogicException('Only validated roles can be classified.'),
        };
    }

    public function hasRoleConflict(): bool
    {
        return ($this->roleMask & ($this->roleMask - 1)) !== 0;
    }

    public function classifySourceUpdatedAt(string $sourceUpdatedAt): string
    {
        if ($this->latestSourceUpdatedAt === null) {
            $this->latestSourceUpdatedAt = $sourceUpdatedAt;
            return 'candidate';
        }

        if (strcmp($sourceUpdatedAt, $this->latestSourceUpdatedAt) < 0) {
            return 'stale_source';
        }

        if (strcmp($sourceUpdatedAt, $this->latestSourceUpdatedAt) > 0) {
            $this->latestSourceUpdatedAt = $sourceUpdatedAt;
        }

        return 'duplicate_in_file';
    }
}
