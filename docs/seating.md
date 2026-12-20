# Seating

orchestra-seating plans who sits where in a project. It owns the seating data and adds a
**Seating** tab to the project page of orchestra-projects, with the tab filters of
orchestra-projects 0.14 (`ProjectsService::TABS_FILTER`, `TAB_CONTENT_FILTER`). The tab comes
before **Assignments** (since 0.18.1, with orchestra-projects 0.50; older versions put it last). It reads
projects, participation, program and assignments through `ProjectsService`, members through
`MembersService` and parts through `LibraryService`, never their tables.

## Rules

- **Who is seated:** the accepted participants of the project who are active and have an orchestra
  role (`Seating\Eligibility`). Whether someone plays is decided by their participation in
  orchestra-projects: members, librarians, conductors and organizers respond, and since
  orchestra-projects 0.57 the project form says whether its conductors and organizers (the staff)
  play. Until 0.19 conductors were never seated and a switch "Seat organizers" per project left the
  organizers out; it was removed in 0.20, because whether someone plays belongs to the
  participation, not to the seating. With an older orchestra-projects conductors never accept, so
  they are not seated.
- **Voices:** every seat shows the person's part in one piece of the program; the arrows above the
  grid step through the pieces (in program order, starting with the first), and only the voices
  change, unless a piece has its own seating (below). People without a part in that piece show
  "—". Members and editors can both step through the pieces. The title has a fixed width,
  so the arrows stay in place while stepping through the pieces.
- **Piece-specific seating** (since 0.22): every piece uses the project seating, until a conductor
  or organizer decides otherwise for a single piece. "Make a piece-specific seating", flush left of
  the arrows, gives the shown piece a seating of its own, which starts as a copy of the project
  seating; from then on the two are arranged separately (moves, rows and columns, "Not seated",
  "Clear seating"). On such a piece the button is "Switch back to project seating": it asks first
  and deletes the seating of the piece, which then uses the project seating again. The seating of a
  piece is shown in a frame in the accent color with "Piece-specific seating" on its top edge, for
  members too, so that it is not mistaken for the project seating. On phones the button stands
  above the arrows.
- **Centered on the seats:** the title of the piece with its arrows, "Conductor" and the hint
  "Swipe or scroll sideways …" are centered on the seats, not on the card: they leave out what
  stands left of the seats (the row letters, in the editor also the buttons;
  `--orchestra-seating-lead` in `seating.css`). Next to the button (10rem), the empty column right
  of the arrows is that much narrower. Members have no button, so their title has the whole width.
  In 0.22.0 their title was squeezed into the button's column. Eligibility is the same for every seating: people who accept
  later wait in "Not seated" of each. A piece removed from the program keeps its seating, unused,
  until it is added again or the project is deleted. Until 0.21 a project had only one seating.
- **Changing voices:** in the editor, the voice of every person is a select of the parts of the
  shown piece, with "—" for none. Changing it shows the color and lines of the new voice right
  away; "Save seating" saves it with the seats and changes the assignment in
  orchestra-projects (`ProjectsService::setPart()`, orchestra-projects 0.27), with the rules of
  the assignments tab: only while the project is neither a draft nor completed, and
  only for users who may manage assignments (`orchestra_projects_assignment_manage`). Otherwise,
  and with an older orchestra-projects, the voices are shown as text. In the select, the parts are
  grouped (`<optgroup>`, since 0.21): "Played last time" (the part of the person's latest
  assignment of the piece in another project, green), "Played before" (parts they played before
  that, yellow) and "Never played", each by name (`ProjectsService::playedParts()`,
  orchestra-projects 0.30; only for users with `orchestra_projects_assignment_history_read`).
  Empty groups are left out, but a single group keeps its heading as a reminder of the history.
  The headings carry the meaning, since browsers that show their own picker may ignore the colors.
  Without the history, the parts are listed by name without groups.
- **New members:** conductors and organizers (`orchestra_seating_plan_manage` together with
  `orchestra_projects_participation_read_others`) see a small "new" tag ("neu", title "new member")
  in the top right corner of everyone who plays their first project, i.e. accepted no project that
  started earlier (`ProjectsService::newMemberIds()`, orchestra-projects 0.49; with an older
  orchestra-projects there is none). It is there in the editor and in completed projects, not for
  members and not in the PDF. It is the `orchestra-seating__new` element of the person, so it follows
  them while they are dragged.
- **Short names:** seats are small, so the voices on them use the short names of the instruments
  of orchestra-library 0.11 (`LibraryService::shortName()`): "Solo Git 1" instead of
  "Solo Gitarre 1"; the full voice appears when pointed at. In the editor, the closed select shows
  the short names and the open one the full names; it is only as tall as its text, whatever height
  the theme gives selects. Instruments without a short name, and an older orchestra-library, show
  the full voice.
- **Changed parts:** in "Parts assigned", the editor shows the notice of the assignments tab
  above the seating: "The parts of N members changed since the members were last informed.",
  with "Inform members about changes" (the review, which replaces the seating until it is sent
  or closed with "Back") and "Don't inform members" (`ProjectsService::partChanges()`,
  orchestra-projects 0.35, with orchestra-email 0.10; only for users with
  `orchestra_projects_assignment_manage`). Only part changes count, wherever they were made;
  moving people to other seats is no change.
- **Voice colors:** in the shown piece, every voice has a light color, chosen by the position of the
  part in the piece (eight colors, repeated after the eighth part); people with the same voice have
  the same color, people without a voice are grey. Every seated person has a thick line on all four
  sides, except towards a neighbour (side by side or one behind the other) with the same voice, so
  every section is outlined as a whole; people without a voice form sections of their own. Colors and lines
  change with the piece and follow the people while they are moved.
- **Grid:** every seat has the same size and holds one person. A new seating starts with a seat for
  everyone, wider than deep (e.g. 3 rows of 5 for 12 people); after that the grid never grows by
  itself, and people without a seat wait in "Not seated". "+" buttons between the rows (left of the
  grid) and between the columns (above it), and at both ends, insert a row or column there; the
  "×" button left of every row and above every column deletes it. The people on a deleted row or
  column are no longer seated; the rows behind or the columns to the right move up. Deleting a row
  or column with people asks first. The last row and column cannot be deleted. At most 30 rows and
  30 columns. The "×" buttons are faint until pointed at, so that they are not mistaken for the
  "+" next to them. "Clear seating" stands at the right end, away from "Save seating", and asks
  first. While everyone has a seat, "Not seated" is hidden; it shows up again as soon as someone is
  unseated. The help "How to place people" stands below the grid.
- **Size on screen:** the seats shrink with the width of the page (from 7rem to 4.5rem, names and
  voices in a smaller font), so that the whole grid usually fits; only a grid that still does not
  fit, e.g. on phones, scrolls sideways. Then its cut edges fade out and a hint below it says so
  (`seating.js` marks the scroll box with `is-scrollable`, `is-more-left` and `is-more-right`).
  The people in "Not seated" always have the size of the smallest seat (4.5rem).
- **Rows** count from the front and are labelled with letters: row A is next to the conductor,
  shown at the bottom (after Z come AA, AB, …). **Columns** are numbered from 1 on the left. The
  labels appear beside and below the grid, in the PDF, in the seat selects ("Row A, seat 3") and
  in the personal data export. They are display only: the form and the database keep numbers.
- **Between two people:** dropping a person on the left or right edge of a taken seat puts them
  between the two people there. The people between that spot and the nearest empty seat of the
  row move one seat towards it (to the right if both sides are equally near); nobody changes
  rows. If the row is full, a column is added at the right and the people right of the spot move
  one seat to the right.
- **Taking over another seating** (since 0.17): new projects start empty. "Take over the seating
  of another project" in the editor lists every other project with a saved project seating, newest
  first, except completed projects whose last day (`Project::lastDay()`) is more than a year ago.
  Taking one over asks first and replaces the shown seating (since 0.22): the project seating, or
  on a piece with its own the seating of that piece, which takes over the other project's seating
  of the same piece if it has one, its project seating otherwise, and only the voices of that piece.
  In both cases: the people who are seated there and take part
  here keep their places, rows and columns in which none of them sits are removed, and everyone
  else waits in "Not seated". In every piece of both programs they also get the part they had
  there, with the rules of the voices above (`ProjectsService::setPart()`); people without a part
  there keep theirs, and pieces only in this project are left alone. When the voices cannot be
  changed (e.g. a draft), only the seats are taken over and the notice says so.
- **No master seating** (since 0.16): until 0.15 a Seating area `[orchestra_seating]` held a
  standing seating of all members (project ID 0) that a project could take over with "Apply master
  seating". The conductors did not find it useful, so it was removed; updating deletes the saved
  master seating (schema version 3).
- **People who no longer take part** (declined, no longer playing, inactive, deleted) are
  not shown, and their seats are dropped the next time the seating is saved. The seating of a
  completed project is not saved again, so such seats stay there, hidden, until the account is
  erased or deleted.

## Who can do what

| Capability | Member | Conductor | Organizer | Librarian |
|---|:-:|:-:|:-:|:-:|
| `orchestra_seating_plan_read`: see the seating of projects visible to members, once it is arranged | ✓ | ✓ | ✓ | ✓ |

Members see the seating only once the parts are assigned (status "Parts assigned" or "Completed"
of orchestra-projects 0.28, `ProjectStatus::assignmentsVisibleToMembers()`). Before, the Seating
tab only says "The seating has not been finished yet." ("Sitzplan noch nicht abgeschlossen").
With an older orchestra-projects, they see it once it is arranged, as before.
| `orchestra_seating_plan_manage`: arrange the seating of every project, download it as PDF | | ✓ | ✓ | |

The seating of completed projects cannot be changed.

## Editing

The editor of a project posts to `admin-post.php?action=orchestra_seating_save` with a nonce per
project. The form edits one seating: `piece` is 0 for the project seating, or the piece whose own
seating is shown; if that piece no longer has one (switched back elsewhere), nothing is saved and
an error says so. Every button submits all seats, so changes are never lost; `op` says which one:
`save`, `piece_own-ID` (saves the project seating, then gives piece ID a copy of it),
`piece_project` (deletes the seating of the shown piece without saving its seats),
`clear`, `insert_row-N` / `insert_column-N` (in front of row N, left of column N; N = size + 1 adds one at
the back or right), `delete_row-N` / `delete_column-N`, `insert_between` with `insert_person`
(user ID) and `insert_at` (`row-column`: in front of that seat), and `copy` with `copy_project`
(the project whose seating is taken over; the server accepts only the projects of the list). Each of them reloads the page. The form contains one select per person (`seat[userId]` = `row-column`); without JavaScript
these are the editor. With JavaScript (`assets/seating.js`) they are hidden and kept in sync with
the grid:

- drag people between the seats and "Not seated" with mouse, touch or pen; dropping on a taken
  seat swaps the two, dropping on its left or right quarter puts the person between two people
  (in the browser if the row has an empty seat, otherwise with `op=insert_between`); dropping a
  seated person anywhere but on a seat (also outside the form) unseats them, so that this works
  while "Not seated" is hidden; a cancelled touch changes nothing
- keyboard: Enter or Space picks a person up, the arrow keys move between the seats, Enter or
  Space places them, Delete or Backspace unseats them, Escape cancels
- moves and voices are only saved with "Save seating" or another button of the form (until 0.19
  the switch "Seat organizers" saved right away). Leaving the page with unsaved changes asks first
  (orchestra-core 0.19; `seating.js` dispatches `orchestra:change` when it moves people, since that
  changes the hidden selects without input events)
- the number of seated people above the grid ("3 of 12 people seated", `data-seating-seated`)
  follows every move, before saving

Every person carries their voice in every piece of the program (`data-seating-voice`, hidden
except for the shown piece, with `data-seating-tone` and `data-seating-color`). When the voices
can be changed, these are selects (`voice[pieceId][userId]` = part ID or ""), each with a hidden
`voice_was[pieceId][userId]` holding the part shown when the page was loaded. Every submit of the
form changes the assignments whose select differs from `voice_was`, so a page loaded earlier does
not undo assignments made elsewhere. Until 0.14 a changed select submitted the form with
`op=voices` right away, which reloaded the page after every change; since 0.15 it waits for "Save
seating", and every option carries the tone and color of its part (`data-seating-tone`,
`data-seating-color`) and its short and full name (`data-seating-short`, `data-seating-long`), so
that `seating.js` redraws the colors and lines and switches the names in place. The server still
accepts `op=voices`. Pressing a select never starts dragging its person, and the keys of the editor do not act
on it. The server renders
the colors and lines (`is-line-back`, `is-line-front`, `is-line-left`, `is-line-right`) of the first piece; `seating.js` redraws
them when the piece changes or someone is moved. With JavaScript the arrows switch the voices in place, as long as
both pieces use the project seating (`own` of every piece in `data-seating-voices`); stepping to or from a piece with
its own seating loads its page, scrolled to the arrows (`#orchestra-seating-pieces`), and orchestra-core asks first if
there are unsaved changes. Without JavaScript the arrows are links to the tab with `seating_piece=ID`. The shown piece is kept in the URL and in the form's
`redirect_to`, so saving returns to the same piece. Moving people between two others is only
possible by dragging; the keyboard and the selects place and swap.

## PDF

"Download PDF" on the right above the seating, like on the assignments tab (`admin-post.php?action=orchestra_seating_pdf&project=ID`) creates a
landscape A4 page of the saved seating, for conductors and organizers
(`orchestra_seating_plan_manage`). With piece-specific seatings (0.22) the project seating comes
first, with a line naming the pieces that use it ("Used for: …"; the page is left out when every
piece has its own), then a page per piece with its own seating, headed with its title; the heading
or line leaves the grid 10 mm less height. It shows names only, because the voices depend on the piece.
Members see the seating but cannot download it. The seats shrink with the grid (at most 28 mm, at least 10 mm), so that up to 30 × 30 seats fit on one page. It is created by
orchestra-core 0.8 (`Orchestra\Core\Pdf\Pdf`); with an older core the button is hidden. Changes in
the editor must be saved before they appear in the PDF.

## Storage

| Table | Content |
|---|---|
| `{prefix}orchestra_seating_plans` | per project and `piece_id` (0: the project seating): `grid_rows`, `grid_columns`, `updated_at` |
| `{prefix}orchestra_seating_seats` | `project_id`, `piece_id`, `user_id`, `seat_row`, `seat_column`; one seat per person and cell of each seating |

The schema version is stored in the option `orchestra_seating_schema_version`. Version 2 dropped
the column `piece_id` of version 1, when the seating stopped storing a piece. Version 3 deletes the
master seating (`project_id` 0), which was removed in 0.16. Version 4 (0.20) drops the column
`seat_organizers` of the removed switch "Seat organizers"; projects where it was off then show their
accepted organizers in "Not seated". Version 5 (0.22) adds `piece_id` to both tables for the
piece-specific seatings; existing seatings become project seatings (0). `dbDelta()` can change
neither a primary key nor an existing index, so the update changes the keys by hand
(`PRIMARY KEY (project_id, piece_id)`; `plan_user` and `plan_cell` replace `project_user` and
`project_cell`), and the step of version 2, which dropped the old `piece_id`, only runs on
installations older than version 2.

- Deleting a project or a user deletes their seating or seats.
- **Tools → Export / Erase Personal Data** export and delete a user's seats, in every project and
  every piece-specific seating (the export names the piece).
- **Settings → Privacy** suggests a text for the privacy policy (since 0.14): the seating is
  visible to all members once the parts are assigned. See also the
  [GDPR documentation of orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core/blob/main/docs/gdpr.md).
- Deactivating keeps the data; deleting the plugin drops both tables and the option.
