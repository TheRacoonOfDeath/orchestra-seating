<?php

declare(strict_types=1);

namespace Orchestra\Seating\Database;

use wpdb;

/**
 * Creates and migrates the tables of orchestra-seating.
 */
final class Schema
{
    /** Increase whenever a table definition changes; dbDelta() applies the difference. */
    public const VERSION = 5;

    public const OPTION_VERSION = 'orchestra_seating_schema_version';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    public function plansTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_seating_plans';
    }

    public function seatsTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_seating_seats';
    }

    public function migrateIfOutdated(): void
    {
        $installed = \get_option(self::OPTION_VERSION, 0);
        if (\is_numeric($installed) && (int) $installed >= self::VERSION) {
            return;
        }
        $installed = \is_numeric($installed) ? (int) $installed : 0;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charsetCollate = $this->wpdb->get_charset_collate();

        // Version 2: the seating no longer stored a piece. dbDelta() never drops columns. Runs before
        // version 5, which brought back a column of that name for the seatings of single pieces.
        if ($installed < 2 && $this->hasColumn($this->plansTable(), 'piece_id')) {
            $this->wpdb->query("ALTER TABLE {$this->plansTable()} DROP COLUMN piece_id");
        }

        // Version 5: a piece can have a seating of its own (piece_id 0 is the project seating).
        // dbDelta() can neither change a primary key nor an existing index, hence the keys by hand.
        if ($this->hasTable($this->plansTable()) && !$this->hasColumn($this->plansTable(), 'piece_id')) {
            $this->wpdb->query("ALTER TABLE {$this->plansTable()}"
                . ' ADD COLUMN piece_id bigint(20) unsigned NOT NULL DEFAULT 0 AFTER project_id,'
                . ' DROP PRIMARY KEY, ADD PRIMARY KEY (project_id,piece_id)');
        }
        if ($this->hasTable($this->seatsTable()) && !$this->hasColumn($this->seatsTable(), 'piece_id')) {
            $changes = ['ADD COLUMN piece_id bigint(20) unsigned NOT NULL DEFAULT 0 AFTER project_id'];
            foreach (['project_user', 'project_cell'] as $index) {
                if ($this->hasIndex($this->seatsTable(), $index)) {
                    $changes[] = 'DROP INDEX ' . $index;
                }
            }
            $changes[] = 'ADD UNIQUE KEY plan_user (project_id,piece_id,user_id)';
            $changes[] = 'ADD UNIQUE KEY plan_cell (project_id,piece_id,seat_row,seat_column)';
            $this->wpdb->query("ALTER TABLE {$this->seatsTable()} " . \implode(', ', $changes));
        }

        // "rows" is a reserved word in MySQL 8, hence the prefixed column names.
        // dbDelta() is picky: one column per line, two spaces after PRIMARY KEY, KEY instead of INDEX.
        \dbDelta("CREATE TABLE {$this->plansTable()} (
  project_id bigint(20) unsigned NOT NULL,
  piece_id bigint(20) unsigned NOT NULL DEFAULT 0,
  grid_rows int(11) NOT NULL,
  grid_columns int(11) NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (project_id,piece_id)
) {$charsetCollate};");

        \dbDelta("CREATE TABLE {$this->seatsTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  piece_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL,
  seat_row int(11) NOT NULL,
  seat_column int(11) NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY plan_user (project_id,piece_id,user_id),
  UNIQUE KEY plan_cell (project_id,piece_id,seat_row,seat_column),
  KEY user_id (user_id)
) {$charsetCollate};");

        // Version 3: the master seating (project ID 0) was removed.
        $this->wpdb->delete($this->seatsTable(), ['project_id' => 0], ['%d']);
        $this->wpdb->delete($this->plansTable(), ['project_id' => 0], ['%d']);

        // Version 4: the switch "Seat organizers" was removed; orchestra-projects decides who plays.
        if ($this->hasColumn($this->plansTable(), 'seat_organizers')) {
            $this->wpdb->query("ALTER TABLE {$this->plansTable()} DROP COLUMN seat_organizers");
        }

        \update_option(self::OPTION_VERSION, self::VERSION, true);
    }

    private function hasTable(string $table): bool
    {
        $like = $this->wpdb->esc_like($table);

        return $this->wpdb->get_var($this->wpdb->prepare('SHOW TABLES LIKE %s', $like)) !== null;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->hasTable($table)
            && $this->wpdb->get_var($this->wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $column)) !== null;
    }

    private function hasIndex(string $table, string $index): bool
    {
        return $this->wpdb->get_var(
            $this->wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index)
        ) !== null;
    }

    /**
     * Drops all tables. Only for uninstalling.
     */
    public function drop(): void
    {
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->seatsTable()}");
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->plansTable()}");
        \delete_option(self::OPTION_VERSION);
    }
}
