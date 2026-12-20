<?php

declare(strict_types=1);

namespace Orchestra\Seating\Seating;

use Orchestra\Library\LibraryService;
use Orchestra\Library\Part\Part;
use Orchestra\Members\MembersService;
use Orchestra\Projects\Assignment\Assignment;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\ProjectsService;

/**
 * The seating of a project, put together from the participation and assignments of
 * orchestra-projects, the members of orchestra-members and the parts of orchestra-library.
 */
final class SeatingService
{
    /** The capability of orchestra-projects for changing assignments, which the voices are. */
    private const ASSIGNMENT_MANAGE = 'orchestra_projects_assignment_manage';
    /** The capability of orchestra-projects for seeing what members played before. */
    private const ASSIGNMENT_HISTORY_READ = 'orchestra_projects_assignment_history_read';
    /** The capability of orchestra-projects for seeing others' participation, e.g. who is new. */
    private const PARTICIPATION_READ_OTHERS = 'orchestra_projects_participation_read_others';

    public function __construct(
        private readonly SeatingRepository $repository,
        private readonly ProjectsService $projects,
        private readonly MembersService $members,
        private readonly LibraryService $library,
    ) {
    }

    /**
     * The saved seating, or a new one with a grid large enough for everyone. Seats of people who no
     * longer take part are left out. With a piece of the program that has a seating of its own,
     * that seating; otherwise the project seating, which every other piece uses.
     */
    public function plan(Project $project, ?int $pieceId = null): SeatingPlan
    {
        $plan = $pieceId !== null && \in_array($pieceId, $this->ownPieceIds($project->id), true)
            ? $this->repository->find($project->id, $pieceId)
            : $this->repository->find($project->id);
        if ($plan === null) {
            $plan = SeatingPlan::initial($project->id, \count($this->peopleIds($project->id)));
        }

        return $plan->arrangedFor($this->peopleIds($project->id));
    }

    /**
     * The pieces of the program with a seating of their own, in program order. Seatings of pieces
     * that were removed from the program are kept, but not used, until the piece is added again.
     *
     * @return list<int>
     */
    public function ownPieceIds(int $projectId): array
    {
        $own = $this->repository->pieceIdsWithPlan($projectId);

        return \array_values(\array_filter(
            $this->projects->programPieceIds($projectId),
            static fn (int $pieceId): bool => \in_array($pieceId, $own, true)
        ));
    }

    /**
     * Gives a piece a seating of its own, starting as a copy of the project seating.
     */
    public function createPiecePlan(Project $project, int $pieceId): void
    {
        $this->repository->save($this->plan($project)->forPiece($pieceId));
    }

    /**
     * Deletes the seating of a piece, which then uses the project seating again.
     */
    public function deletePiecePlan(int $projectId, int $pieceId): void
    {
        $this->repository->deletePiece($projectId, $pieceId);
    }

    /**
     * @return list<int> the people to seat
     */
    public function peopleIds(int $projectId): array
    {
        return Eligibility::people(
            $this->projects->participantIds($projectId, ParticipationStatus::Accepted),
            function (int $userId): ?array {
                $member = $this->members->member($userId);

                return $member === null || !$member->active ? null : $member->roles;
            }
        );
    }

    /**
     * @return list<Person> the people to seat with their voices in the pieces of the program,
     *         ordered by name
     */
    public function people(SeatingPlan $plan): array
    {
        $parts = [];
        foreach ($this->projects->programPieceIds($plan->projectId) as $pieceId) {
            foreach ($this->library->parts($pieceId) as $position => $part) {
                $parts[$part->id] = [$part->name, $position, $this->shortName($part)];
            }
        }
        $voices = [];
        $tones = [];
        $partIds = [];
        $shortVoices = [];
        foreach ($this->projects->assignments($plan->projectId) as $assignment) {
            if ($assignment->userId !== null && isset($parts[$assignment->partId])) {
                [$name, $tone, $shortName] = $parts[$assignment->partId];
                $voices[$assignment->userId][$assignment->pieceId] = $name;
                $tones[$assignment->userId][$assignment->pieceId] = $tone;
                $shortVoices[$assignment->userId][$assignment->pieceId] = $shortName;
                $partIds[$assignment->userId][$assignment->pieceId] = $assignment->partId;
            }
        }

        return $this->named(
            $this->peopleIds($plan->projectId),
            $voices,
            $tones,
            $partIds,
            $shortVoices
        );
    }

    /**
     * Whether the current user may change the voices in the seating of the project: the
     * assignments can be changed in its status, the user manages assignments in orchestra-projects,
     * and orchestra-projects is 0.27 or later.
     */
    public function voicesEditable(Project $project): bool
    {
        // Plugins are updated one by one, so an older orchestra-projects may still be running.
        return \in_array('setPart', \get_class_methods($this->projects), true)
            && $project->status->assignmentsEditable()
            && \current_user_can(self::ASSIGNMENT_MANAGE);
    }

    /**
     * The notice of orchestra-projects 0.35 about parts changed since the members were last
     * informed, or its review when the page asks for it ({@see reviewingPartChanges()}). Voices
     * changed in the seating are part changes, so the seating tab shows it like the assignments tab.
     */
    public function partChanges(Project $project): string
    {
        // Plugins are updated one by one, so an older orchestra-projects may still be running.
        return \in_array('partChanges', \get_class_methods($this->projects), true)
            ? $this->projects->partChanges($project)
            : '';
    }

    /**
     * Whether the page asks for the review of the changed parts.
     */
    public function reviewingPartChanges(): bool
    {
        return \in_array('reviewingPartChanges', \get_class_methods($this->projects), true)
            && ProjectsService::reviewingPartChanges();
    }

    /**
     * The parts that can be chosen as voices, per piece of the program.
     *
     * @return array<int, list<VoiceChoice>> piece ID => parts in the order of the piece
     */
    public function voiceChoices(int $projectId): array
    {
        $choices = [];
        foreach ($this->projects->programPieceIds($projectId) as $pieceId) {
            $choices[$pieceId] = [];
            foreach ($this->library->parts($pieceId) as $position => $part) {
                $choices[$pieceId][] = new VoiceChoice($part->id, $part->name, $position, $this->shortName($part));
            }
        }

        return $choices;
    }

    /**
     * The parts the people played in other projects, to group the voice choices: `true` for the part
     * they played last time, `false` for parts they played before. Empty with an orchestra-projects
     * older than 0.30 or for users who may not see the assignment history.
     *
     * @return array<int, array<int, array<int, bool>>> piece ID => user ID => part ID => latest
     */
    public function playedParts(int $projectId): array
    {
        if (
            !\in_array('playedParts', \get_class_methods($this->projects), true)
            || !\current_user_can(self::ASSIGNMENT_HISTORY_READ)
        ) {
            return [];
        }

        $played = [];
        foreach ($this->projects->programPieceIds($projectId) as $pieceId) {
            $played[$pieceId] = $this->projects->playedParts($projectId, $pieceId);
        }

        return $played;
    }

    /**
     * The projects whose seating can be taken over into the project, newest first.
     *
     * @return list<Project>
     */
    public function copySources(Project $project): array
    {
        return CopySources::filter(
            $this->projects->projects(),
            $this->repository->savedProjectIds(),
            $project->id,
            \wp_date('Y-m-d') ?: \gmdate('Y-m-d')
        );
    }

    /**
     * The saved seating of a project, as it was arranged; null if it has never been saved. With a
     * piece, the seating of that piece if the project has one, otherwise its project seating.
     */
    public function savedPlan(int $projectId, ?int $pieceId = null): ?SeatingPlan
    {
        return ($pieceId === null ? null : $this->repository->find($projectId, $pieceId))
            ?? $this->repository->find($projectId);
    }

    /**
     * The voices taken over from another project: in every piece of both programs, the people get
     * the part they had there. People without a part there keep theirs; parts they already have are
     * left out. With a piece, only in that piece (the seating of a piece was taken over).
     *
     * @param list<int> $userIds
     * @return list<array{pieceId: int, userId: int, partId: ?int}>
     */
    public function copiedVoices(
        int $sourceProjectId,
        int $targetProjectId,
        array $userIds,
        ?int $pieceId = null,
    ): array {
        $pieceIds = \array_intersect(
            $this->projects->programPieceIds($targetProjectId),
            $this->projects->programPieceIds($sourceProjectId),
            $pieceId === null ? $this->projects->programPieceIds($targetProjectId) : [$pieceId]
        );
        $current = self::partsByPiece($this->projects->assignments($targetProjectId));
        $changes = [];
        foreach (self::partsByPiece($this->projects->assignments($sourceProjectId)) as $pieceId => $parts) {
            if (!\in_array($pieceId, $pieceIds, true)) {
                continue;
            }
            foreach ($parts as $userId => $partId) {
                if (\in_array($userId, $userIds, true) && ($current[$pieceId][$userId] ?? null) !== $partId) {
                    $changes[] = ['pieceId' => $pieceId, 'userId' => $userId, 'partId' => $partId];
                }
            }
        }

        return $changes;
    }

    /**
     * @param list<Assignment> $assignments
     * @return array<int, array<int, int>> piece ID => user ID => part ID
     */
    private static function partsByPiece(array $assignments): array
    {
        $parts = [];
        foreach ($assignments as $assignment) {
            if ($assignment->userId !== null) {
                $parts[$assignment->pieceId][$assignment->userId] = $assignment->partId;
            }
        }

        return $parts;
    }

    /**
     * The people who play their first project (orchestra-projects 0.49), for conductors and
     * organizers; empty with an older orchestra-projects or for users who may not see others'
     * participation.
     *
     * @return array<int, true> user ID => true
     */
    public function newMemberIds(int $projectId): array
    {
        // Plugins are updated one by one, so an older orchestra-projects may still be running.
        if (
            !\in_array('newMemberIds', \get_class_methods($this->projects), true)
            || !\current_user_can(self::PARTICIPATION_READ_OTHERS)
        ) {
            return [];
        }

        return \array_fill_keys($this->projects->newMemberIds($projectId), true);
    }

    /**
     * Changes the voices, with the rules of the assignments of orchestra-projects.
     *
     * @param list<array{pieceId: int, userId: int, partId: ?int}> $changes
     * @return list<string> error messages; the other changes are made
     */
    public function changeVoices(Project $project, array $changes, int $actorId): array
    {
        $errors = [];
        foreach ($changes as ['pieceId' => $pieceId, 'userId' => $userId, 'partId' => $partId]) {
            $error = $this->projects->setPart($project->id, $pieceId, $userId, $partId, $actorId);
            if ($error !== null) {
                $errors[] = $error;
            }
        }

        return \array_values(\array_unique($errors));
    }

    /**
     * @param list<int> $userIds
     * @param array<int, array<int, string>> $voices user ID => piece ID => voice
     * @param array<int, array<int, int>> $tones user ID => piece ID => tone
     * @param array<int, array<int, int>> $parts user ID => piece ID => part ID
     * @param array<int, array<int, string>> $shortVoices user ID => piece ID => short voice
     * @return list<Person> ordered by name
     */
    private function named(
        array $userIds,
        array $voices,
        array $tones,
        array $parts = [],
        array $shortVoices = [],
    ): array {
        $people = [];
        foreach ($userIds as $userId) {
            $member = $this->members->member($userId);
            if ($member !== null) {
                $people[] = new Person(
                    $userId,
                    $member->displayName,
                    $voices[$userId] ?? [],
                    $tones[$userId] ?? [],
                    $parts[$userId] ?? [],
                    $shortVoices[$userId] ?? []
                );
            }
        }
        \usort($people, static fn (Person $a, Person $b): int => \strcasecmp($a->name, $b->name));

        return $people;
    }

    /**
     * The part with the short name of its instrument, e.g. "Git 1" (orchestra-library 0.11); the
     * name with an older orchestra-library.
     */
    private function shortName(Part $part): string
    {
        // Plugins are updated one by one, so an older orchestra-library may still be running.
        return \in_array('shortName', \get_class_methods($this->library), true)
            ? $this->library->shortName($part)
            : $part->name;
    }

    /**
     * @return array<int, string> piece ID => title, in program order
     */
    public function programPieces(int $projectId): array
    {
        $pieces = [];
        foreach ($this->projects->programPieceIds($projectId) as $pieceId) {
            $pieces[$pieceId] = $this->library->piece($pieceId)->title ?? '#' . $pieceId;
        }

        return $pieces;
    }

    public function save(SeatingPlan $plan): void
    {
        $this->repository->save($plan);
    }

    /**
     * Seatings exist only for projects, so nothing is deleted for other posts. Projects in the trash
     * are not found by orchestra-projects any more, hence no check of the post type.
     *
     * @internal Hooked to `before_delete_post`.
     */
    public function deleteProject(int $postId): void
    {
        $this->repository->deleteProject($postId);
    }

    /**
     * @internal Hooked to `deleted_user`.
     */
    public function deleteUser(int $userId): void
    {
        $this->repository->deleteUser($userId);
    }
}
