<?php

declare(strict_types=1);

namespace Orchestra\Seating\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Seating\Seating\GridSize;
use Orchestra\Seating\Seating\Person;
use Orchestra\Seating\Seating\Seat;
use Orchestra\Seating\Seating\SeatingInput;
use Orchestra\Seating\Seating\SeatingPlan;
use Orchestra\Seating\Seating\VoiceChoice;

/**
 * The seating grid and its editor, of the Seating tab of a project.
 * The editor is a form with one select per person; seating.js replaces the selects with drag and
 * drop and keeps them in sync. Buttons around the grid insert and delete rows and columns.
 */
final class SeatingEditor
{
    public const HANDLE = 'orchestra-seating';

    /** The number of voice colors in seating.css; further voices repeat them. */
    private const COLORS = 8;

    /**
     * Loads seating.css and seating.js.
     */
    public static function enqueue(string $pluginFile): void
    {
        $version = (string) @\filemtime(\dirname($pluginFile) . '/assets/seating.css');
        \wp_enqueue_style(self::HANDLE, \plugins_url('assets/seating.css', $pluginFile), [], $version);
        $version = (string) @\filemtime(\dirname($pluginFile) . '/assets/seating.js');
        \wp_enqueue_script(
            self::HANDLE,
            \plugins_url('assets/seating.js', $pluginFile),
            [],
            $version,
            ['in_footer' => true]
        );
    }

    /**
     * The editor form: the settings card, "Not seated", the grid, the selects and the save buttons.
     *
     * @param array<string, int|string> $fields Hidden fields, including `redirect_to`
     * @param array<int, Person> $people user ID => person
     * @param array<int, string> $pieces piece ID => title
     * @param array<int, list<VoiceChoice>> $voiceChoices piece ID => parts; empty if the voices
     *        cannot be changed here
     * @param array<int, array<int, array<int, bool>>> $played piece ID => user ID => part ID => whether
     *        the person played it last time (true) or before (false), to group the voice choices
     */
    public static function form(
        string $action,
        string $nonceAction,
        array $fields,
        string $settings,
        string $voices,
        SeatingPlan $plan,
        array $people,
        array $pieces,
        ?int $pieceId,
        string $nobody,
        array $voiceChoices = [],
        array $played = [],
    ): string {
        $unseated = \array_values(\array_filter(
            $people,
            static fn (Person $person): bool => $plan->seatOf($person->userId) === null
        ));
        $seated = \count($people) - \count($unseated);

        $html = Form::open($action, $nonceAction, $fields, [
            'class' => 'orchestra-seating orchestra-seating--edit orchestra-stack',
            'data-seating' => '',
            'data-seating-form' => '',
        ]);
        $html .= '<div class="orchestra-card orchestra-stack">' . $settings
            // seating.js updates the number of seated people while people are moved.
            . '<p class="orchestra-muted">' . \sprintf(
                /* translators: 1: number of seated people, 2: number of people to seat */
                \esc_html__('%1$s of %2$d people seated.', 'orchestra-seating'),
                '<span data-seating-seated>' . $seated . '</span>',
                \count($people)
            ) . '</p></div>';

        $seating = '<section class="orchestra-seating__tray orchestra-stack" data-seating-tray><h3>'
            . \esc_html__('Not seated', 'orchestra-seating') . '</h3><div class="orchestra-seating__tray-list">';
        foreach ($unseated as $person) {
            $seating .= self::person($person, true, $pieces, $pieceId, $voiceChoices, $played);
        }
        $seating .= '</div></section>';

        $hint = \esc_html__(
            'Drag people onto the seats, or off the seats to unseat them. Dropping on a taken seat swaps the'
                . ' two; dropping on the left or right edge of a seat puts the person between two people, and the'
                . ' others move aside. With the keyboard: Enter picks a person up, the arrow keys choose a seat,'
                . ' Enter places them, Delete unseats them. Changes are only saved with "Save seating".',
            'orchestra-seating'
        );

        $seating .= '<div class="orchestra-card orchestra-stack">' . $voices
            . self::grid($plan, $people, true, $pieces, $pieceId, $voiceChoices, $played)
            . '<details class="orchestra-disclosure orchestra-seating__hint"><summary>'
            . \esc_html__('How to place people', 'orchestra-seating') . '</summary><p class="orchestra-muted">'
            . $hint . '</p></details></div>';
        $html .= self::framed($plan, $seating)
            . '<input type="hidden" name="' . SeatingInput::FIELD_INSERT_PERSON . '" value=""'
            . ' data-seating-insert-person><input type="hidden" name="' . SeatingInput::FIELD_INSERT_AT . '"'
            . ' value="" data-seating-insert-at data-seating-insert="' . SeatingInput::INSERT_BETWEEN . '">';

        $html .= '<div class="orchestra-seating__fallback">'
            . Html::table(
                [\__('Person', 'orchestra-seating'), \__('Seat', 'orchestra-seating')],
                \array_map(static fn (Person $person): array => [
                    \esc_html($person->name) . ($person->voice($pieceId) === ''
                        ? ''
                        : ' <span class="orchestra-muted">(' . \esc_html($person->voice($pieceId)) . ')</span>'),
                    self::seatSelect($plan, $person),
                ], \array_values($people)),
                $nobody
            ) . '</div>';

        return $html . '<div class="orchestra-actions orchestra-seating__actions">'
            . Form::submit(
                \__('Save seating', 'orchestra-seating'),
                'primary',
                SeatingInput::FIELD_OPERATION,
                SeatingInput::SAVE
            )
            . '<button type="submit" class="orchestra-button orchestra-button--danger orchestra-seating__clear" name="'
            . SeatingInput::FIELD_OPERATION . '" value="'
            . SeatingInput::CLEAR . '" data-orchestra-confirm="'
            . \esc_attr__('Remove everyone from their seats?', 'orchestra-seating') . '">'
            . \esc_html__('Clear seating', 'orchestra-seating') . '</button></div></form>';
    }

    /**
     * The seating of a piece with its own (not the project seating) in a frame in the accent color,
     * labelled "Piece-specific seating" on its top edge, so that it is not mistaken for the project
     * seating. The project seating is returned as it is.
     */
    public static function framed(SeatingPlan $plan, string $html): string
    {
        if ($plan->pieceId === null) {
            return $html;
        }

        return '<div class="orchestra-seating__frame orchestra-stack" data-seating-frame>'
            . '<span class="orchestra-seating__frame-label">'
            . \esc_html__('Piece-specific seating', 'orchestra-seating') . '</span>' . $html . '</div>';
    }

    /**
     * The grid with the front row at the bottom, next to the conductor. The rows are labelled with
     * letters on the left, the columns with numbers below. Every seated person has a thick line on
     * each side, except towards a neighbour with the same voice in the shown piece, so that every
     * section is outlined; seating.js redraws the lines when the piece or the seating changes.
     *
     * When editable, the grid has a row of buttons above it and a column of buttons left of it: "×"
     * deletes the column or row, "+" between two columns or rows (and at both ends) inserts one.
     *
     * @param array<int, Person> $people
     * @param array<int, string> $pieces
     * @param array<int, list<VoiceChoice>> $voiceChoices piece ID => parts, when the voices can be changed
     * @param array<int, array<int, array<int, bool>>> $played see {@see form()}
     */
    public static function grid(
        SeatingPlan $plan,
        array $people,
        bool $editable,
        array $pieces,
        ?int $pieceId,
        array $voiceChoices = [],
        array $played = [],
    ): string {
        $rows = $plan->grid->rows;
        $columns = $plan->grid->columns;
        $html = '<div class="orchestra-seating__scroll"><div class="orchestra-seating__stage">'
            . '<div class="orchestra-seating__grid' . ($editable ? ' orchestra-seating__grid--edit' : '')
            . '" style="--orchestra-seating-columns: ' . $columns . '; --orchestra-seating-rows: ' . $rows . '">';
        $tone = static function (int $row, int $column) use ($plan, $people, $pieceId): ?string {
            $seat = $plan->at($row, $column);
            $person = $seat === null ? null : ($people[$seat->userId] ?? null);

            return $person === null ? null : (string) $person->tone($pieceId);
        };

        if ($editable) {
            $html .= '<div aria-hidden="true"></div><div aria-hidden="true"></div>';
            for ($column = 1; $column <= $columns; $column++) {
                $html .= '<div class="orchestra-seating__control orchestra-seating__control--column">'
                    . self::insertButton(SeatingInput::INSERT_COLUMN, $column, 'before', $columns, \sprintf(
                        /* translators: %d: seat number */
                        \__('Add a column left of seat %d', 'orchestra-seating'),
                        $column
                    ), GridSize::MAX_COLUMNS)
                    . self::deleteButton(SeatingInput::DELETE_COLUMN, $column, $columns, \sprintf(
                        /* translators: %d: seat number */
                        \__('Delete column %d', 'orchestra-seating'),
                        $column
                    ), \array_filter($plan->seats, static fn (Seat $seat): bool => $seat->column === $column) !== [])
                    . ($column === $columns ? self::insertButton(
                        SeatingInput::INSERT_COLUMN,
                        $columns + 1,
                        'after',
                        $columns,
                        \sprintf(
                            /* translators: %d: seat number */
                            \__('Add a column right of seat %d', 'orchestra-seating'),
                            $column
                        ),
                        GridSize::MAX_COLUMNS
                    ) : '')
                    . '</div>';
            }
        }

        for ($row = $rows; $row >= 1; $row--) {
            if ($editable) {
                $name = Seat::rowName($row);
                $html .= '<div class="orchestra-seating__control orchestra-seating__control--row">'
                    . ($row === $rows ? self::insertButton(
                        SeatingInput::INSERT_ROW,
                        $rows + 1,
                        'before',
                        $rows,
                        \sprintf(
                            /* translators: %s: row letter */
                            \__('Add a row behind row %s', 'orchestra-seating'),
                            $name
                        ),
                        GridSize::MAX_ROWS
                    ) : '')
                    . self::deleteButton(SeatingInput::DELETE_ROW, $row, $rows, \sprintf(
                        /* translators: %s: row letter */
                        \__('Delete row %s', 'orchestra-seating'),
                        $name
                    ), \array_filter($plan->seats, static fn (Seat $seat): bool => $seat->row === $row) !== [])
                    . self::insertButton(SeatingInput::INSERT_ROW, $row, 'after', $rows, \sprintf(
                        /* translators: %s: row letter */
                        \__('Add a row in front of row %s', 'orchestra-seating'),
                        $name
                    ), GridSize::MAX_ROWS)
                    . '</div>';
            }
            $html .= '<div class="orchestra-seating__label" aria-hidden="true">' . Seat::rowName($row) . '</div>';
            for ($column = 1; $column <= $columns; $column++) {
                $seat = $plan->at($row, $column);
                $person = $seat === null ? null : ($people[$seat->userId] ?? null);
                $own = $tone($row, $column);
                $lines = '';
                // The lines outline the sections of the voices; without voices (an empty program), there are none.
                if ($own !== null && $pieceId !== null) {
                    $neighbours = [
                        'back' => [$row + 1, $column],
                        'front' => [$row - 1, $column],
                        'left' => [$row, $column - 1],
                        'right' => [$row, $column + 1],
                    ];
                    foreach ($neighbours as $side => [$neighbourRow, $neighbourColumn]) {
                        if ($tone($neighbourRow, $neighbourColumn) !== $own) {
                            $lines .= ' is-line-' . $side;
                        }
                    }
                }
                $html .= '<div class="orchestra-seating__cell' . ($person === null ? ' is-empty' : '') . $lines . '"'
                    . ' data-seating-seat="' . Seat::key($row, $column) . '"'
                    . ($editable ? ' data-seating-cell="' . Seat::key($row, $column) . '"' : '')
                    . ' title="' . \esc_attr(self::seatLabel($row, $column)) . '">'
                    . ($person === null
                        ? ''
                        : self::person($person, $editable, $pieces, $pieceId, $voiceChoices, $played))
                    . '</div>';
            }
        }
        $html .= \str_repeat('<div aria-hidden="true"></div>', $editable ? 2 : 1);
        for ($column = 1; $column <= $columns; $column++) {
            $html .= '<div class="orchestra-seating__label" aria-hidden="true">' . $column . '</div>';
        }

        // Shown by seating.js only while the grid is wider than the page.
        return $html . '</div><div class="orchestra-seating__front">'
            . \esc_html__('Conductor', 'orchestra-seating') . '</div></div></div>'
            . '<p class="orchestra-muted orchestra-seating__scroll-hint">'
            . \esc_html__('Swipe or scroll sideways to see all seats.', 'orchestra-seating') . '</p>';
    }

    /**
     * A "+" button on the edge of a row or column; hidden when the grid has reached its maximum.
     *
     * @param string $edge "before" (left or above) or "after" (right or below)
     */
    private static function insertButton(
        string $operation,
        int $index,
        string $edge,
        int $size,
        string $label,
        int $maximum,
    ): string {
        if ($size >= $maximum) {
            return '';
        }

        return '<button type="submit" class="orchestra-seating__add orchestra-seating__add--' . $edge . '" name="'
            . SeatingInput::FIELD_OPERATION . '" value="' . SeatingInput::gridOperation($operation, $index) . '"'
            . ' aria-label="' . \esc_attr($label) . '" title="' . \esc_attr($label) . '">+</button>';
    }

    /**
     * A "×" button that deletes a row or column; there is none for the last one. It asks before
     * deleting a row or column with people, who are then not seated; seating.js keeps the question
     * up to date while people are moved.
     */
    private static function deleteButton(string $operation, int $index, int $size, string $label, bool $taken): string
    {
        if ($size <= 1) {
            return '';
        }
        $line = $operation === SeatingInput::DELETE_ROW ? 'row' : 'column';
        $question = \esc_attr(\sprintf(
            /* translators: %s: e.g. "Delete row C" */
            \__('%s? The people on it will not be seated.', 'orchestra-seating'),
            $label
        ));

        return '<button type="submit" class="orchestra-seating__delete" name="' . SeatingInput::FIELD_OPERATION
            . '" value="' . SeatingInput::gridOperation($operation, $index) . '" data-seating-delete-' . $line . '="'
            . $index . '" data-seating-question="' . $question . '"'
            . ($taken ? ' data-orchestra-confirm="' . $question . '"' : '')
            . ' aria-label="' . \esc_attr($label) . '" title="' . \esc_attr($label) . '">×</button>';
    }

    /**
     * A person with a voice per piece; only the voice of the shown piece is visible. In the editor,
     * with voice choices, the voice is a select of the parts of the piece.
     *
     * @param array<int, string> $pieces
     * @param array<int, list<VoiceChoice>> $voiceChoices
     * @param array<int, array<int, array<int, bool>>> $played
     */
    private static function person(
        Person $person,
        bool $editable,
        array $pieces,
        ?int $pieceId,
        array $voiceChoices = [],
        array $played = [],
    ): string {
        $voices = '';
        foreach ($pieces as $id => $title) {
            $voice = $person->voice($id);
            $attributes = ' data-seating-voice="' . $id . '"' . self::tone($person->tone($id))
                . ($id === $pieceId ? '' : ' hidden');
            $voices .= $editable && isset($voiceChoices[$id])
                ? self::voiceSelect(
                    $person,
                    $id,
                    $title,
                    $voiceChoices[$id],
                    $attributes,
                    isset($played[$id]) ? $played[$id][$person->userId] ?? [] : null
                )
                : self::voiceText($voice, $person->shortVoice($id), $attributes);
        }

        return '<div class="orchestra-seating__person"' . self::tone($person->tone($pieceId))
            . ($editable ? ' data-seating-person="' . $person->userId . '" tabindex="0" role="button"' : '')
            . ' title="' . \esc_attr($person->name) . '">'
            . '<span class="orchestra-seating__name">' . \esc_html($person->name) . '</span>'
            . ($person->new ? self::newMark() : '') . $voices . '</div>';
    }

    /**
     * A small tag in the corner of a person who plays their first project; seats have no room for
     * "new member", which is its title.
     */
    private static function newMark(): string
    {
        return '<span class="orchestra-seating__new" title="' . \esc_attr__('new member', 'orchestra-seating') . '">'
            . \esc_html_x('new', 'short for new member', 'orchestra-seating') . '</span>';
    }

    /**
     * The voice as text, with the short name of the instrument ("Solo Git 1"); the full voice is
     * shown when pointed at.
     */
    private static function voiceText(string $voice, string $shortVoice, string $attributes): string
    {
        if ($voice === '') {
            return '<span class="orchestra-seating__voice"' . $attributes . '>—</span>';
        }

        return '<span class="orchestra-seating__voice"' . $attributes
            . ($shortVoice === $voice ? '' : ' title="' . \esc_attr($voice) . '"') . '>'
            . \esc_html($shortVoice === '' ? $voice : $shortVoice) . '</span>';
    }

    /**
     * The voice of a person in a piece as a select of its parts. The hidden field keeps the part
     * shown when the page was loaded, so that only changed voices are saved. With the assignment
     * history, the parts are grouped under "Played last time" (green), "Played before" (yellow) and
     * "Never played", each by name; empty groups are left out, a single one keeps its heading as a
     * reminder. Without it, the parts are listed by name. Every option carries the tone of its part,
     * so that seating.js shows the new color and lines right away, and its short name, which
     * seating.js shows while the select is closed.
     *
     * @param list<VoiceChoice> $choices
     * @param array<int, bool>|null $played part ID => whether the person played it last time; null
     *        without the assignment history
     */
    private static function voiceSelect(
        Person $person,
        int $pieceId,
        string $title,
        array $choices,
        string $attributes,
        ?array $played = null,
    ): string {
        $current = $person->part($pieceId);
        \usort($choices, static fn (VoiceChoice $a, VoiceChoice $b): int => \strnatcasecmp($a->name, $b->name));
        $groups = ['last' => [], 'earlier' => [], 'never' => []];
        foreach ($choices as $choice) {
            $state = match ($played[$choice->partId] ?? null) {
                true => 'last',
                false => 'earlier',
                null => 'never',
            };
            $class = $state === 'never' ? '' : ' class="orchestra-seating__played--' . $state . '"';
            $groups[$state][] = '<option value="' . $choice->partId . '"' . $class . self::tone($choice->tone)
                . ' data-seating-short="' . \esc_attr($choice->shortOrName()) . '" data-seating-long="'
                . \esc_attr($choice->name) . '"' . \selected($current, $choice->partId, false) . '>'
                . \esc_html($choice->name) . '</option>';
        }

        $options = '<option value="" data-seating-tone="">—</option>';
        if ($played === null) {
            $options .= \implode('', $groups['never']);
        } else {
            $labels = [
                'last' => \__('Played last time', 'orchestra-seating'),
                'earlier' => \__('Played before', 'orchestra-seating'),
                'never' => \__('Never played', 'orchestra-seating'),
            ];
            foreach ($groups as $state => $group) {
                if ($group !== []) {
                    $options .= '<optgroup label="' . \esc_attr($labels[$state]) . '">' . \implode('', $group)
                        . '</optgroup>';
                }
            }
        }
        $key = '[' . $pieceId . '][' . $person->userId . ']';

        return '<input type="hidden" name="' . SeatingInput::FIELD_VOICES_WAS . $key . '" value="'
            . ($current ?? '') . '"><select class="orchestra-seating__voice orchestra-seating__voice-select" name="'
            . SeatingInput::FIELD_VOICES . $key . '"' . $attributes . ' aria-label="' . \esc_attr(\sprintf(
                /* translators: 1: name, 2: piece title */
                \__('Voice of %1$s in %2$s', 'orchestra-seating'),
                $person->name,
                $title
            )) . '">' . $options . '</select>';
    }

    /**
     * The voice of a person as attributes: the tone tells voices apart, the color is one of the
     * eight colors of seating.css. Without a voice, there is no tone and no color.
     */
    private static function tone(?int $tone): string
    {
        return $tone === null ? ' data-seating-tone=""'
            : ' data-seating-tone="' . $tone . '" data-seating-color="' . ($tone % self::COLORS) . '"';
    }

    private static function seatSelect(SeatingPlan $plan, Person $person): string
    {
        $current = $plan->seatOf($person->userId);
        $options = '<option value="">' . \esc_html__('Not seated', 'orchestra-seating') . '</option>';
        for ($row = 1; $row <= $plan->grid->rows; $row++) {
            for ($column = 1; $column <= $plan->grid->columns; $column++) {
                $key = Seat::key($row, $column);
                $selected = $current !== null && $current->row === $row && $current->column === $column;
                $options .= '<option value="' . $key . '"' . \selected($selected, true, false) . '>'
                    . \esc_html(self::seatLabel($row, $column)) . '</option>';
            }
        }

        return '<select name="' . SeatingInput::FIELD_SEATS . '[' . $person->userId . ']" data-seating-select="'
            . $person->userId . '" aria-label="' . \esc_attr(\sprintf(
                /* translators: %s: name */
                \__('Seat of %s', 'orchestra-seating'),
                $person->name
            )) . '">' . $options . '</select>';
    }

    private static function seatLabel(int $row, int $column): string
    {
        /* translators: 1: row letter, A at the front, 2: seat number, counted from the left */
        return \sprintf(\__('Row %1$s, seat %2$d', 'orchestra-seating'), Seat::rowName($row), $column);
    }
}
