<?php

declare(strict_types=1);

namespace Orchestra\Seating\Tests\Unit;

use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use Orchestra\Seating\Seating\CopySources;
use PHPUnit\Framework\TestCase;

final class CopySourcesTest extends TestCase
{
    public function testListsOtherProjectsWithASeatingExceptThoseCompletedMoreThanAYearAgo(): void
    {
        $projects = [
            self::project(1, ProjectStatus::Open, '2026-11-01'), // the project itself
            self::project(2, ProjectStatus::Preparation, '2026-10-01'),
            self::project(3, ProjectStatus::Completed, '2026-01-05'), // 11 months ago
            self::project(4, ProjectStatus::Completed, '2025-11-05'), // 13 months ago
            self::project(5, ProjectStatus::Completed, null), // without dates
            self::project(6, ProjectStatus::PartsAssigned, '2024-05-01'), // not completed
            self::project(7, ProjectStatus::Completed, '2026-06-01'), // no saved seating
        ];

        $sources = CopySources::filter($projects, [1, 2, 3, 4, 5, 6], 1, '2026-12-05');

        $this->assertSame([2, 3, 5, 6], \array_map(static fn (Project $project): int => $project->id, $sources));
    }

    public function testKeepsAProjectCompletedExactlyOneYearAgo(): void
    {
        $project = self::project(3, ProjectStatus::Completed, '2025-12-05');

        $sources = CopySources::filter([$project], [3], 1, '2026-12-05');

        $this->assertCount(1, $sources);
    }

    private static function project(int $id, ProjectStatus $status, ?string $lastDay): Project
    {
        return new Project($id, 'Project ' . $id, '', $status, $lastDay, $lastDay);
    }
}
