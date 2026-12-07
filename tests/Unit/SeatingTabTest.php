<?php

declare(strict_types=1);

namespace Orchestra\Seating\Tests\Unit;

use Orchestra\Seating\Ui\SeatingTab;
use PHPUnit\Framework\TestCase;

final class SeatingTabTest extends TestCase
{
    public function testComesBeforeTheAssignments(): void
    {
        $tabs = ['overview' => 'Overview', 'program' => 'Program', 'assignments' => 'Assignments', 'extra' => 'Extra'];

        $this->assertSame(
            ['overview', 'program', 'seating', 'assignments', 'extra'],
            \array_keys(SeatingTab::withTab($tabs))
        );
    }

    public function testComesLastWithoutTheAssignments(): void
    {
        $this->assertSame(['overview', 'seating'], \array_keys(SeatingTab::withTab(['overview' => 'Overview'])));
    }
}
