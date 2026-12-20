<?php

declare(strict_types=1);

namespace Orchestra\Seating\Tests\Unit;

use Orchestra\Seating\Seating\GridSize;
use Orchestra\Seating\Seating\Seat;
use Orchestra\Seating\Seating\SeatingInput;
use Orchestra\Seating\Seating\SeatingPlan;
use PHPUnit\Framework\TestCase;

final class SeatingInputTest extends TestCase
{
    private SeatingPlan $plan;

    protected function setUp(): void
    {
        $this->plan = new SeatingPlan(9, new GridSize(2, 4), [new Seat(1, 1, 1)], true);
    }

    public function testSeatsThePeople(): void
    {
        [$plan, $errors] = $this->apply(['seat' => [1 => '2-4', 2 => '1-1', 3 => '', 99 => '1-2']]);

        $this->assertSame([], $errors);
        $this->assertSame([[1, 2, 4], [2, 1, 1]], self::seats($plan));
    }

    public function testRejectsDoubleBookedAndOutsideSeats(): void
    {
        [$plan, $errors] = $this->apply(['seat' => [1 => '1-1', 2 => '1-1', 3 => '3-1']]);

        $this->assertSame(['Two people cannot sit on the same seat.', 'A seat is outside the grid.'], $errors);
        $this->assertSame($this->plan, $plan);
    }

    public function testInsertsAndDeletesRowsAndColumns(): void
    {
        [$plan] = $this->apply(['op' => 'insert_row-1', 'seat' => [1 => '1-1', 2 => '2-3']]);
        $this->assertSame([3, 4], self::gridSize($plan));
        $this->assertSame([[1, 2, 1], [2, 3, 3]], self::seats($plan), 'the submitted seats move back');

        [$plan] = $this->apply(['op' => 'delete_column-1', 'seat' => [1 => '1-1', 2 => '2-3']]);
        $this->assertSame([2, 3], self::gridSize($plan));
        $this->assertSame([[2, 2, 2]], self::seats($plan), 'the people of the column are not seated');

        $this->assertSame([2, 5], self::gridSize($this->apply(['op' => 'insert_column-5'])[0]));
    }

    public function testRejectsGridChangesOutsideTheGridAndItsLimits(): void
    {
        $this->assertSame(['This row or column does not exist.'], $this->apply(['op' => 'insert_row-4'])[1]);
        $this->assertSame(['This row or column does not exist.'], $this->apply(['op' => 'delete_column-5'])[1]);
        $this->assertSame(['This row or column does not exist.'], $this->apply(['op' => 'delete_row-0'])[1]);

        $single = new SeatingPlan(9, new GridSize(1, 30), [], true);
        $people = [1];
        $this->assertSame(
            ['The last row or column cannot be deleted.'],
            SeatingInput::apply(['op' => 'delete_row-1'], $single, $people, null)[1]
        );
        $this->assertSame(
            ['The grid cannot get any larger.'],
            SeatingInput::apply(['op' => 'insert_column-1'], $single, $people, null)[1]
        );
    }

    public function testInsertsAPersonBetweenTwoOthers(): void
    {
        $input = ['op' => 'insert_between', 'insert_person' => '3', 'insert_at' => '1-2'];
        [$plan, $errors] = $this->apply($input + ['seat' => [1 => '1-1', 2 => '1-2']]);

        $this->assertSame([], $errors);
        $this->assertSame([[1, 1, 1], [2, 1, 3], [3, 1, 2]], self::seats($plan));

        $this->assertSame(
            ['The person cannot be seated there.'],
            $this->apply(['insert_person' => '99'] + $input)[1],
            'only people of the seating'
        );
        $this->assertSame(['The person cannot be seated there.'], $this->apply(['insert_at' => '3-1'] + $input)[1]);
    }

    public function testDoesNotGrowTheGrid(): void
    {
        $plan = new SeatingPlan(9, new GridSize(1, 1), [], true);
        [$saved] = SeatingInput::apply(['seat' => [1 => '1-1']], $plan, [1, 2, 3], null);

        $this->assertSame([1, 1], self::gridSize($saved));
        $this->assertSame([2, 3], $saved->unseated([1, 2, 3]));
    }

    public function testDropsTheSeatsOfPeopleWhoDoNotTakePart(): void
    {
        [$plan] = SeatingInput::apply(['seat' => [1 => '1-1', 2 => '1-2']], $this->plan, [1], null);

        $this->assertSame([[1, 1, 1]], self::seats($plan));
    }

    public function testClearsTheSeating(): void
    {
        $this->assertSame([], $this->apply(['op' => 'clear', 'seat' => [1 => '1-1']])[0]->seats);
    }

    public function testTakesOverTheSeatingOfAnotherProject(): void
    {
        $seats = [new Seat(2, 1, 1), new Seat(3, 3, 3), new Seat(8, 2, 2)];
        $source = new SeatingPlan(5, new GridSize(3, 3), $seats, true);
        $sources = static fn (int $projectId): ?SeatingPlan => $projectId === 5 ? $source : null;

        [$plan, $errors] = SeatingInput::apply(
            ['op' => 'copy', 'copy_project' => '5', 'seat' => [1 => '1-1']],
            $this->plan,
            [1, 2, 3],
            $sources
        );

        $this->assertSame([], $errors);
        $this->assertSame([[2, 1, 1], [3, 2, 2]], self::seats($plan), 'only people of this project');
        $this->assertSame([2, 2], self::gridSize($plan));
        $this->assertSame(9, $plan->projectId);
    }

    public function testTakesOverIntoTheSeatingOfAPiece(): void
    {
        $piecePlan = $this->plan->forPiece(12);
        $source = new SeatingPlan(5, new GridSize(1, 1), [new Seat(2, 1, 1)], true, 12);

        [$plan] = SeatingInput::apply(
            ['op' => 'copy', 'copy_project' => '5'],
            $piecePlan,
            [1, 2],
            static fn (int $projectId): SeatingPlan => $source
        );

        $this->assertSame([[2, 1, 1]], self::seats($plan));
        $this->assertSame(12, $plan->pieceId, 'it stays the seating of the piece');
    }

    public function testKeepsTheSeatsWhenAPieceGetsItsOwnSeating(): void
    {
        [$plan, $errors] = $this->apply(['op' => 'piece_own-12', 'seat' => [1 => '2-2']]);

        $this->assertSame([], $errors);
        $this->assertSame([[1, 2, 2]], self::seats($plan), 'the project seating is saved first');
    }

    public function testReadsThePieceOfTheFormAndOfTheButton(): void
    {
        $this->assertSame(12, SeatingInput::piece(['piece' => '12']));
        $this->assertNull(SeatingInput::piece(['piece' => '0']), 'the project seating');
        $this->assertNull(SeatingInput::piece(['piece' => '-3']));
        $this->assertNull(SeatingInput::piece([]));

        $this->assertSame(12, SeatingInput::ownPiece('piece_own-12'));
        $this->assertNull(SeatingInput::ownPiece('piece_own-'));
        $this->assertNull(SeatingInput::ownPiece('piece_project'));
        $this->assertNull(SeatingInput::ownPiece(['piece_own-12']));
    }

    public function testRefusesToTakeOverAnUnknownSeating(): void
    {
        $people = [1, 2, 3];
        $copy = fn (string $projectId, ?\Closure $sources): array => SeatingInput::apply(
            ['op' => 'copy', 'copy_project' => $projectId],
            $this->plan,
            $people,
            $sources
        );
        $unknown = static fn (int $projectId): ?SeatingPlan => null;
        $error = [$this->plan, ['Choose a project whose seating can be taken over.']];

        $this->assertSame($error, $copy('5', $unknown));
        $this->assertSame($error, $copy('x', $unknown));
        $this->assertSame($error, $copy('5', null));

        $outsider = new SeatingPlan(5, new GridSize(1, 1), [new Seat(8, 1, 1)], true);
        $nobody = static fn (int $projectId): ?SeatingPlan => $outsider;
        $error = [$this->plan, ['Nobody who is seated there takes part in this project.']];
        $this->assertSame($error, $copy('5', $nobody));
    }

    public function testVoiceChangesOnlyContainChangedSelects(): void
    {
        $input = [
            'voice' => [10 => [1 => '7', 2 => '', 3 => '8'], 11 => [1 => '9']],
            'voice_was' => [10 => [1 => '6', 2 => '5', 3 => '8'], 11 => [1 => '']],
        ];

        $this->assertSame(
            [
                ['pieceId' => 10, 'userId' => 1, 'partId' => 7],
                ['pieceId' => 10, 'userId' => 2, 'partId' => null],
                ['pieceId' => 11, 'userId' => 1, 'partId' => 9],
            ],
            SeatingInput::voiceChanges($input, [1, 2, 3], [10, 11])
        );
    }

    public function testVoiceChangesIgnoreUnknownPeopleAndPiecesAndInvalidValues(): void
    {
        $input = [
            'voice' => [10 => [1 => '7', 4 => '7', 2 => 'x'], 12 => [1 => '7']],
            'voice_was' => [10 => [1 => '6', 4 => '6', 2 => '6'], 12 => [1 => '6']],
        ];

        $this->assertSame(
            [['pieceId' => 10, 'userId' => 1, 'partId' => 7]],
            SeatingInput::voiceChanges($input, [1, 2], [10])
        );
        $this->assertSame([], SeatingInput::voiceChanges(['voice' => [10 => [1 => '7']]], [1], [10]));
    }

    /**
     * @param array<string, mixed> $input
     * @return array{SeatingPlan, list<string>}
     */
    private function apply(array $input): array
    {
        $people = [1, 2, 3];

        return SeatingInput::apply(
            $input,
            $this->plan,
            $people
        );
    }

    /**
     * @return list<array{int, int, int}>
     */
    private static function seats(SeatingPlan $plan): array
    {
        return \array_map(static fn (Seat $seat): array => [$seat->userId, $seat->row, $seat->column], $plan->seats);
    }

    /**
     * @return array{int, int}
     */
    private static function gridSize(SeatingPlan $plan): array
    {
        return [$plan->grid->rows, $plan->grid->columns];
    }
}
