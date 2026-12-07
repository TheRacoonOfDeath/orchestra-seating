<?php

declare(strict_types=1);

namespace Orchestra\Seating\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use Orchestra\Projects\ProjectsService;
use Orchestra\Projects\Ui\ProjectView;
use Orchestra\Seating\Capabilities;
use Orchestra\Seating\Export\SeatingPdfController;
use Orchestra\Seating\Seating\Person;
use Orchestra\Seating\Seating\SeatingInput;
use Orchestra\Seating\Seating\SeatingPlan;
use Orchestra\Seating\Seating\SeatingService;

/**
 * The "Seating" tab of a project, added to orchestra-projects with its tab filters. Members see the
 * seating; conductors and organizers arrange it by drag and drop, or with a select per person
 * without JavaScript. Everyone can step through the pieces of the program to see the voices.
 * Above the editor, like on the assignments tab, the parts changed since the members were last
 * informed, with the buttons to inform them.
 */
final class SeatingTab
{
    public const TAB = 'seating';

    /** The piece whose voices are shown first, as a query parameter of the tab */
    public const PIECE_PARAMETER = 'seating_piece';

    public function __construct(private readonly SeatingService $seating, private readonly string $pluginFile)
    {
    }

    public function register(): void
    {
        \add_filter(ProjectsService::TABS_FILTER, [$this, 'addTab'], 10, 2);
        \add_filter(ProjectsService::TAB_CONTENT_FILTER, [$this, 'render'], 10, 4);
    }

    /**
     * Conductors and organizers always see the tab, members once there is a seating.
     *
     * @internal Hooked to `orchestra_projects_tabs`.
     * @param array<mixed> $tabs
     * @return array<mixed>
     */
    public function addTab(array $tabs, Project $project): array
    {
        return $this->visible($project) ? self::withTab($tabs) : $tabs;
    }

    /**
     * The tabs with "Seating" before "Assignments", or at the end without the assignments tab. An
     * orchestra-projects before 0.50 puts it at the end anyway.
     *
     * @internal Public for the tests.
     * @param array<mixed> $tabs
     * @return array<mixed>
     */
    public static function withTab(array $tabs): array
    {
        $position = \array_search(ProjectView::ASSIGNMENTS, \array_keys($tabs), true);
        $position = $position === false ? \count($tabs) : $position;

        return \array_slice($tabs, 0, $position, true)
            + [self::TAB => \__('Seating', 'orchestra-seating')]
            + \array_slice($tabs, $position, null, true);
    }

    /**
     * Whether the current user may see the seating of the project. Until the parts are assigned,
     * members see the tab with a note only (see {@see notFinished()}).
     */
    public function visible(Project $project): bool
    {
        return \current_user_can(Capabilities::PLAN_MANAGE) || (
            \current_user_can(Capabilities::PLAN_READ)
            && $project->status->visibleToMembers()
            && (self::notFinished($project) || $this->seating->plan($project)->seats !== [])
        );
    }

    /**
     * Whether the seating is still being worked on, so that members do not see it yet: like the
     * assignments, until the status "Parts assigned" of orchestra-projects 0.28. Conductors and
     * organizers always see it.
     */
    private static function notFinished(Project $project): bool
    {
        // Plugins are updated one by one, so an older orchestra-projects may still be running.
        if (!\in_array('assignmentsVisibleToMembers', \get_class_methods($project->status), true)) {
            return false;
        }

        return !$project->status->assignmentsVisibleToMembers() && !\current_user_can(Capabilities::PLAN_MANAGE);
    }

    /**
     * @internal Hooked to `orchestra_projects_tab_content`.
     */
    public function render(string $html, string $tab, Project $project, string $tabUrl): string
    {
        if ($tab !== self::TAB) {
            return $html;
        }

        if (self::notFinished($project)) {
            return Html::empty(\__('The seating has not been finished yet.', 'orchestra-seating'));
        }

        SeatingEditor::enqueue($this->pluginFile);
        $plan = $this->seating->plan($project);
        // Who plays their first project, for conductors and organizers (also in completed projects).
        $new = \current_user_can(Capabilities::PLAN_MANAGE) ? $this->seating->newMemberIds($project->id) : [];
        $people = [];
        foreach ($this->seating->people($plan) as $person) {
            $people[$person->userId] = isset($new[$person->userId]) ? $person->asNew() : $person;
        }
        $pieces = $this->seating->programPieces($project->id);
        $requested = \absint(\is_string($_GET[self::PIECE_PARAMETER] ?? null) ? $_GET[self::PIECE_PARAMETER] : 0);
        $pieceId = isset($pieces[$requested]) ? $requested : \array_key_first($pieces);

        if (!\current_user_can(Capabilities::PLAN_MANAGE) || $project->status === ProjectStatus::Completed) {
            return self::pdfButton($project) . '<div class="orchestra-card orchestra-seating orchestra-stack"'
                . ' data-seating>' . self::voices($pieces, $pieceId, $tabUrl, false)
                . SeatingEditor::grid($plan, $people, false, $pieces, $pieceId) . '</div>';
        }

        $changes = $this->seating->partChanges($project);
        if ($changes !== '' && $this->seating->reviewingPartChanges()) {
            return $changes;
        }

        return self::pdfButton($project) . $changes
            . $this->editor($project, $plan, $people, $pieces, $pieceId, $tabUrl);
    }

    /**
     * Steps through the pieces of the program; only the voices on the seats change. Without
     * JavaScript the arrows are links that reload the tab with the piece.
     *
     * @param array<int, string> $pieces
     */
    private static function voices(array $pieces, ?int $pieceId, string $tabUrl, bool $editable): string
    {
        if ($pieceId === null) {
            return $editable ? '<p class="orchestra-muted">'
                . \esc_html__('Add pieces to the program to show the voices.', 'orchestra-seating') . '</p>' : '';
        }

        $ids = \array_keys($pieces);
        $index = (int) \array_search($pieceId, $ids, true);
        $labels = [];
        foreach ($ids as $position => $id) {
            $labels[] = ['id' => $id, 'label' => \sprintf(
                /* translators: 1: piece title, 2: its position in the program, 3: number of pieces */
                \__('Voices in %1$s (%2$d of %3$d)', 'orchestra-seating'),
                $pieces[$id],
                $position + 1,
                \count($ids)
            )];
        }
        $step = static function (int $offset, string $symbol, string $label) use ($ids, $index, $tabUrl): string {
            $target = $ids[($index + $offset + \count($ids)) % \count($ids)];

            return '<a class="orchestra-button small" href="'
                . \esc_url(\add_query_arg(self::PIECE_PARAMETER, $target, $tabUrl)) . '" data-seating-step="'
                . $offset . '" aria-label="' . \esc_attr($label) . '">' . $symbol . '</a>';
        };

        return '<div class="orchestra-seating__voices" data-seating-voices="'
            . \esc_attr((string) \wp_json_encode($labels)) . '" data-seating-current="' . $pieceId . '">'
            . (\count($ids) > 1 ? $step(-1, '‹', \__('Previous piece', 'orchestra-seating')) : '')
            . '<span class="orchestra-seating__piece" aria-live="polite" data-seating-piece>'
            . \esc_html($labels[$index]['label']) . '</span>'
            . (\count($ids) > 1 ? $step(1, '›', \__('Next piece', 'orchestra-seating')) : '') . '</div>';
    }

    /**
     * The download of the seating as a PDF, for conductors and organizers, with orchestra-core 0.8
     * or later. It shows the saved seating, so the editor's changes must be saved first. Like the
     * PDF of the assignments, it sits on the right.
     */
    private static function pdfButton(Project $project): string
    {
        return SeatingPdfController::available() && SeatingPdfController::allowed()
            ? '<div class="orchestra-actions orchestra-seating__pdf">' . Form::link(
                SeatingPdfController::url($project->id),
                \__('Download PDF', 'orchestra-seating'),
                'small'
            ) . '</div>'
            : '';
    }

    /**
     * @param array<int, Person> $people
     * @param array<int, string> $pieces
     */
    private function editor(
        Project $project,
        SeatingPlan $plan,
        array $people,
        array $pieces,
        ?int $pieceId,
        string $tabUrl,
    ): string {
        $settings = '<div class="orchestra-row"><label class="orchestra-checkbox"><input type="checkbox" name="'
            . SeatingInput::FIELD_SEAT_ORGANIZERS . '" value="1"' . \checked($plan->seatOrganizers, true, false)
            . ' data-seating-autosave> <span>' . \esc_html__('Seat organizers', 'orchestra-seating')
            . '</span></label></div>' . $this->copy($project);

        return SeatingEditor::form(
            SeatingController::ACTION,
            SeatingController::nonceAction($project->id),
            ['project' => $project->id, 'redirect_to' => $tabUrl],
            $settings,
            self::voices($pieces, $pieceId, $tabUrl, true),
            $plan,
            $people,
            $pieces,
            $pieceId,
            \__('Nobody has accepted yet. Everyone who registers can be seated here.', 'orchestra-seating'),
            $this->seating->voicesEditable($project) ? $this->seating->voiceChoices($project->id) : [],
            $this->seating->voicesEditable($project) ? $this->seating->playedParts($project->id) : []
        );
    }

    /**
     * Takes over the seating of another project: a select of the projects with a saved seating and
     * a button that asks first. Choosing a project alone changes nothing.
     */
    private function copy(Project $project): string
    {
        $sources = $this->seating->copySources($project);
        if ($sources === []) {
            return '';
        }

        $options = '';
        foreach ($sources as $source) {
            $options .= '<option value="' . $source->id . '">' . \esc_html(\sprintf(
                /* translators: 1: project title, 2: its status */
                \__('%1$s (%2$s)', 'orchestra-seating'),
                $source->title,
                $source->status->label()
            )) . '</option>';
        }
        $id = 'orchestra-seating-copy-' . $project->id;

        return '<div class="orchestra-seating__copy">' . Html::field(
            $id,
            \__('Take over the seating of another project', 'orchestra-seating'),
            '<select id="' . \esc_attr($id) . '" name="' . SeatingInput::FIELD_COPY_PROJECT . '"'
                . ' data-orchestra-no-unsaved>' . $options . '</select>'
        ) . '<button type="submit" class="orchestra-button small" name="' . SeatingInput::FIELD_OPERATION
            . '" value="' . SeatingInput::COPY . '" data-orchestra-confirm="' . \esc_attr__(
                'Replace the current seating with the seating of the chosen project? Only people who take part'
                    . ' in both projects are seated, and they get their voices from it in the pieces both programs'
                    . ' share. Everyone else is not seated.',
                'orchestra-seating'
            ) . '">' . \esc_html__('Take over seating', 'orchestra-seating') . '</button></div>';
    }
}
