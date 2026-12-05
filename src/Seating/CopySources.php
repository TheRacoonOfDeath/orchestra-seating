<?php

declare(strict_types=1);

namespace Orchestra\Seating\Seating;

use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;

/**
 * The projects whose seating can be taken over: every other project with a saved seating, except
 * completed projects whose last day is more than a year ago.
 */
final class CopySources
{
    /**
     * @param list<Project> $projects newest first
     * @param list<int> $savedProjectIds The projects whose seating has been saved
     * @param string $today Y-m-d
     * @return list<Project> in the given order
     */
    public static function filter(array $projects, array $savedProjectIds, int $currentProjectId, string $today): array
    {
        $oneYearAgo = (new \DateTimeImmutable($today))->modify('-1 year')->format('Y-m-d');

        return \array_values(\array_filter(
            $projects,
            static fn (Project $project): bool => $project->id !== $currentProjectId
                && \in_array($project->id, $savedProjectIds, true)
                && !($project->status === ProjectStatus::Completed && $project->endedBefore($oneYearAgo))
        ));
    }
}
