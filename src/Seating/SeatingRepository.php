<?php

declare(strict_types=1);

namespace Orchestra\Seating\Seating;

use Orchestra\Core\Database\Row;
use Orchestra\Seating\Database\Schema;
use wpdb;

/**
 * The seatings of the projects: per project the project seating (piece_id 0) and the seatings of
 * the pieces that have their own.
 */
final class SeatingRepository
{
    public function __construct(private readonly wpdb $wpdb, private readonly Schema $schema)
    {
    }

    /**
     * The project seating, or with a piece the seating of that piece; null if it has not been saved.
     */
    public function find(int $projectId, ?int $pieceId = null): ?SeatingPlan
    {
        $piece = $pieceId ?? 0;
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE project_id = %d AND piece_id = %d',
                $this->schema->plansTable(),
                $projectId,
                $piece
            ),
            ARRAY_A
        );
        if (!\is_array($row)) {
            return null;
        }

        $seats = \array_map(static fn (array $seat): Seat => new Seat(
            Row::int($seat, 'user_id'),
            Row::int($seat, 'seat_row'),
            Row::int($seat, 'seat_column'),
        ), Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE project_id = %d AND piece_id = %d ORDER BY seat_row, seat_column',
                $this->schema->seatsTable(),
                $projectId,
                $piece
            ),
            ARRAY_A
        )));

        return new SeatingPlan(
            $projectId,
            new GridSize(\max(1, Row::int($row, 'grid_rows')), \max(1, Row::int($row, 'grid_columns'))),
            $seats,
            true,
            $pieceId
        );
    }

    /**
     * @return list<int> the projects whose project seating has been saved
     */
    public function savedProjectIds(): array
    {
        return \array_map(
            static fn (array $row): int => Row::int($row, 'project_id'),
            Row::all($this->wpdb->get_results(
                $this->wpdb->prepare('SELECT project_id FROM %i WHERE piece_id = 0', $this->schema->plansTable()),
                ARRAY_A
            ))
        );
    }

    /**
     * @return list<int> the pieces of the project that have a seating of their own
     */
    public function pieceIdsWithPlan(int $projectId): array
    {
        return \array_map(
            static fn (array $row): int => Row::int($row, 'piece_id'),
            Row::all($this->wpdb->get_results(
                $this->wpdb->prepare(
                    'SELECT piece_id FROM %i WHERE project_id = %d AND piece_id <> 0',
                    $this->schema->plansTable(),
                    $projectId
                ),
                ARRAY_A
            ))
        );
    }

    public function save(SeatingPlan $plan): void
    {
        $piece = $plan->pieceId ?? 0;
        $this->wpdb->replace($this->schema->plansTable(), [
            'project_id' => $plan->projectId,
            'piece_id' => $piece,
            'grid_rows' => $plan->grid->rows,
            'grid_columns' => $plan->grid->columns,
            'updated_at' => \current_time('mysql', true),
        ], ['%d', '%d', '%d', '%d', '%s']);

        $this->wpdb->delete(
            $this->schema->seatsTable(),
            ['project_id' => $plan->projectId, 'piece_id' => $piece],
            ['%d', '%d']
        );
        foreach ($plan->seats as $seat) {
            $this->wpdb->insert($this->schema->seatsTable(), [
                'project_id' => $plan->projectId,
                'piece_id' => $piece,
                'user_id' => $seat->userId,
                'seat_row' => $seat->row,
                'seat_column' => $seat->column,
            ], ['%d', '%d', '%d', '%d', '%d']);
        }
    }

    /**
     * Deletes the seating of a piece; the piece then uses the project seating again.
     */
    public function deletePiece(int $projectId, int $pieceId): void
    {
        if ($pieceId === 0) {
            return;
        }
        $where = ['project_id' => $projectId, 'piece_id' => $pieceId];
        $this->wpdb->delete($this->schema->seatsTable(), $where, ['%d', '%d']);
        $this->wpdb->delete($this->schema->plansTable(), $where, ['%d', '%d']);
    }

    /**
     * Deletes every seating of the project, also those of its pieces.
     */
    public function deleteProject(int $projectId): void
    {
        $this->wpdb->delete($this->schema->seatsTable(), ['project_id' => $projectId], ['%d']);
        $this->wpdb->delete($this->schema->plansTable(), ['project_id' => $projectId], ['%d']);
    }

    public function deleteUser(int $userId): void
    {
        $this->wpdb->delete($this->schema->seatsTable(), ['user_id' => $userId], ['%d']);
    }

    /**
     * @return list<array{project_id: int, piece_id: int, row: int, column: int}> the seats of a user,
     *         for the personal data export; piece_id 0 is the project seating
     */
    public function seatsOfUser(int $userId): array
    {
        return \array_map(static fn (array $row): array => [
            'project_id' => Row::int($row, 'project_id'),
            'piece_id' => Row::int($row, 'piece_id'),
            'row' => Row::int($row, 'seat_row'),
            'column' => Row::int($row, 'seat_column'),
        ], Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE user_id = %d ORDER BY project_id, piece_id',
                $this->schema->seatsTable(),
                $userId
            ),
            ARRAY_A
        )));
    }
}
