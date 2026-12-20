#!/usr/bin/env python3
"""End-to-end test of orchestra-seating with the other Orchestra plugins. Started by run.sh.

Environment: E2E_BASE_URL, E2E_WP_CLI (wrapper script), E2E_WP_PATH, E2E_SEED (IDs from seed.php).
"""
import html
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import zipfile

BASE = os.environ["E2E_BASE_URL"]
WPC = os.environ["E2E_WP_CLI"]
SEED = json.loads(os.environ["E2E_SEED"])
WORK = tempfile.mkdtemp(prefix="orchestra-e2e-")
failures = []


def check(condition, label):
    print(("PASS " if condition else "FAIL ") + label)
    if not condition:
        failures.append(label)


def wp(*args):
    return subprocess.run([WPC, *args], capture_output=True, text=True).stdout.strip()


def wp_eval(code):
    return wp("eval", code)


def wp_json(code):
    output = wp_eval(code)
    try:
        return json.loads(output)
    except json.JSONDecodeError:
        print("Unexpected output:", output[:500])
        return None


def user_id(login):
    return int(wp("user", "get", login, "--field=ID"))


class Session:
    def __init__(self, user=None, password="pass"):
        self.jar = os.path.join(WORK, f"cookies-{user or 'anon'}-{os.urandom(4).hex()}.txt")
        open(self.jar, "w").close()
        if user:
            self.request("/wp-login.php", data={
                "log": user, "pwd": password, "wp-submit": "Log In", "testcookie": "1",
            }, cookie="wordpress_test_cookie=WP%20Cookie%20check")

    def request(self, path, data=None, cookie=None, follow=True, files=None):
        """Returns (status, headers, body). Values in `data` may be lists. `files` is a list of
        (field, path, file name) and sends the form as multipart/form-data."""
        header_file = os.path.join(WORK, "headers.txt")
        cmd = ["curl", "-s", "-c", self.jar, "-b", self.jar, "-D", header_file, "-o", "-"]
        if follow:
            cmd.append("-L")
        if cookie:
            cmd += ["--cookie", cookie]
        if files is not None:
            for key, value in (data or {}).items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--form-string", f"{key}={v}"]
            for key, file_path, file_name in files:
                cmd += ["-F", f"{key}=@{file_path};filename={file_name}"]
        elif data is not None:
            for key, value in data.items():
                for v in (value if isinstance(value, list) else [value]):
                    cmd += ["--data-urlencode", f"{key}={v}"]
        cmd.append(path if path.startswith("http") else BASE + path)
        result = subprocess.run(cmd, capture_output=True)
        raw = open(header_file, encoding="latin-1", newline="").read()
        blocks = [b for b in raw.split("\r\n\r\n") if b.strip()]
        last = blocks[-1] if blocks else ""
        status = int(re.search(r"HTTP/[\d.]+ (\d+)", last).group(1)) if last else 0
        headers = {}
        for line in last.split("\r\n")[1:]:
            if ":" in line:
                k, v = line.split(":", 1)
                headers[k.strip().lower()] = v.strip()
        return status, headers, result.stdout

    def get(self, path):
        status, _, body = self.request(path)
        return status, body.decode()

    def post(self, path, data):
        status, _, body = self.request(path, data=data)
        return status, body.decode()


def field(page, name):
    match = re.search(r'name=["\']' + re.escape(name) + r'["\'][^>]*value=["\']([^"\']*)', page) \
        or re.search(r'value=["\']([^"\']*)["\'][^>]*name=["\']' + re.escape(name) + r'["\']', page)
    return html.unescape(match.group(1)) if match else None


def text(page):
    """The visible text of a page, for checks independent of markup."""
    page = re.sub(r"<(script|style)[^>]*>.*?</\1>", " ", page, flags=re.S)
    page = re.sub(r"<span[^>]*\shidden>[^<]*</span>", " ", page)
    return html.unescape(re.sub(r"\s+", " ", re.sub(r"<[^>]+>", " ", page)))



ids = {login: user_id(login) for login in ["admin", "organizer", "conductor", "mia", "max", "mo", "lena", "sam"]}
PROJECT = SEED["project"]
AUTUMN = SEED["autumn"]
PROJECTS = wp_eval('echo Orchestra\\Core\\Ui\\Pages::url("orchestra_projects");').replace(BASE, "")
TAB = f"{PROJECTS}&orchestra_project={PROJECT}&orchestra_tab=seating"
OVERVIEW = f"{PROJECTS}&orchestra_project={PROJECT}"

admin, organizer, conductor = Session("admin", "admin"), Session("organizer"), Session("conductor")
mia, sam = Session("mia"), Session("sam")


def seats(project=PROJECT, piece=0):
    """{login: "row-column"} of the project seating, or of the seating of a piece"""
    rows = wp_json('global $wpdb; echo json_encode($wpdb->get_results("SELECT user_id, seat_row, seat_column FROM'
                   ' {$wpdb->prefix}orchestra_seating_seats WHERE project_id = ' + str(project) + ' AND piece_id = '
                   + str(piece) + ' ORDER BY seat_row, seat_column", ARRAY_A));') or []
    names = {v: k for k, v in ids.items()}
    return {names.get(int(r["user_id"]), r["user_id"]): f'{r["seat_row"]}-{r["seat_column"]}' for r in rows}


def form_of(page, action="orchestra_seating_save"):
    return next((f for f in re.findall(r"<form.*?</form>", page, flags=re.S) if f'value="{action}"' in f), "")


def save(session, placement, op="save", page=None, extra=None):
    """Submits the seating form like a browser: every select."""
    if page is None:
        _, page = session.get(TAB)
    form = form_of(page)
    data = {
        "action": "orchestra_seating_save", "project": str(PROJECT), "op": op,
        "_wpnonce": field(form, "_wpnonce") or "missing", "redirect_to": field(form, "redirect_to") or TAB,
        "piece": field(form, "piece") or "0",
    }
    for user in re.findall(r'name="seat\[(\d+)\]"', form):
        login = next((k for k, v in ids.items() if v == int(user)), "")
        data[f"seat[{user}]"] = placement.get(login, "")
    data.update(extra or {})
    return session.post("/wp-admin/admin-post.php", data)



def cells(page):
    return len(re.findall(r"data-seating-cell=", page))


def cell_classes(page, seat):
    match = re.search(r'class="orchestra-seating__cell([^"]*)" data-seating-seat="' + seat + '"', page)
    return match.group(1).split() if match else None


def color_of(page, name):
    match = re.search(r'<div class="orchestra-seating__person"([^>]*)>\s*<span class="orchestra-seating__name">'
                      + re.escape(name) + '<', page)
    color = re.search(r'data-seating-color="(\d+)"', match.group(1)) if match else None
    return color.group(1) if color else None


def tray(page):
    part = page.split("data-seating-tray", 1)[1].split("</section>", 1)[0] if "data-seating-tray" in page else ""
    return text(part)


# --- Plugin dependencies ----------------------------------------------------------------------
circular = wp_json('WP_Plugin_Dependencies::initialize(); echo json_encode(array_values(array_filter(array_keys(get_plugins()),'
                   ' fn ($p) => WP_Plugin_Dependencies::has_circular_dependency($p))));')
check(circular == [], "WordPress finds no circular plugin dependencies")

# --- Schema -------------------------------------------------------------------------------------
# The tables of version 4 (one seating per project), and of version 1, which also had a piece per
# seating (dropped in version 2) and the switch "Seat organizers" (dropped in version 4). Version 5
# brings back a piece: the seatings of pieces with their own, 0 for the project seating.
OLD_TABLES = (
    'global $wpdb; $p = $wpdb->prefix; $wpdb->query("DROP TABLE {$p}orchestra_seating_plans");'
    ' $wpdb->query("DROP TABLE {$p}orchestra_seating_seats");'
    ' $wpdb->query("CREATE TABLE {$p}orchestra_seating_plans (project_id bigint(20) unsigned NOT NULL, %s'
    ' grid_rows int(11) NOT NULL, grid_columns int(11) NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (project_id))");'
    ' $wpdb->query("CREATE TABLE {$p}orchestra_seating_seats (id bigint(20) unsigned NOT NULL AUTO_INCREMENT,'
    ' project_id bigint(20) unsigned NOT NULL, user_id bigint(20) unsigned NOT NULL, seat_row int(11) NOT NULL,'
    ' seat_column int(11) NOT NULL, PRIMARY KEY (id), UNIQUE KEY project_user (project_id,user_id),'
    ' UNIQUE KEY project_cell (project_id,seat_row,seat_column), KEY user_id (user_id))");'
    ' $wpdb->insert("{$p}orchestra_seating_plans", ["project_id" => 424242, "grid_rows" => 2, "grid_columns" => 3,'
    ' "updated_at" => "2026-01-01 00:00:00"]);'
    ' $wpdb->insert("{$p}orchestra_seating_seats", ["project_id" => 424242, "user_id" => 7, "seat_row" => 2, "seat_column" => 3]);'
    ' update_option("orchestra_seating_schema_version", %d); echo "ok";'
)
for version, extra in [(4, ""), (1, "piece_id bigint(20) unsigned DEFAULT NULL, seat_organizers tinyint(1) NOT NULL DEFAULT 1,")]:
    wp_eval(OLD_TABLES % (extra, version))
    migrated = wp_json(
        'global $wpdb; $p = $wpdb->prefix; echo json_encode(['
        ' $wpdb->get_col("SHOW COLUMNS FROM {$p}orchestra_seating_plans"),'
        ' $wpdb->get_col("SHOW INDEX FROM {$p}orchestra_seating_plans WHERE Key_name = \'PRIMARY\'", 4),'
        ' array_values(array_unique($wpdb->get_col("SHOW INDEX FROM {$p}orchestra_seating_seats", 2))),'
        ' $wpdb->get_row("SELECT piece_id, grid_rows, grid_columns FROM {$p}orchestra_seating_plans WHERE project_id = 424242", ARRAY_A),'
        ' $wpdb->get_row("SELECT piece_id, user_id, seat_row, seat_column FROM {$p}orchestra_seating_seats WHERE project_id = 424242", ARRAY_A),'
        ' (int) get_option("orchestra_seating_schema_version")]);')
    check(migrated is not None and "piece_id" in migrated[0] and "seat_organizers" not in migrated[0]
          and migrated[1] == ["project_id", "piece_id"] and sorted(migrated[2]) == ["PRIMARY", "plan_cell", "plan_user", "user_id"]
          and migrated[3] == {"piece_id": "0", "grid_rows": "2", "grid_columns": "3"}
          and migrated[4] == {"piece_id": "0", "user_id": "7", "seat_row": "2", "seat_column": "3"} and migrated[5] == 5,
          f"updating from version {version} keeps the seating as the project seating: {migrated}")
wp_eval('global $wpdb; $wpdb->delete("{$wpdb->prefix}orchestra_seating_plans", ["project_id" => 424242]);'
        ' $wpdb->delete("{$wpdb->prefix}orchestra_seating_seats", ["project_id" => 424242]);')

# --- Capabilities and tab ---------------------------------------------------------------------
caps = wp_json('echo json_encode(array_map(fn ($r) => array_keys(array_filter(get_role($r)->capabilities)),'
               ' ["orchestra_member", "orchestra_conductor", "orchestra_organizer"]));')
check("orchestra_seating_plan_read" in caps[0] and "orchestra_seating_plan_manage" not in caps[0],
      "members may only see the seating")
check(all("orchestra_seating_plan_manage" in c for c in caps[1:]), "conductors and organizers arrange the seating")



def phase(status):
    wp("post", "meta", "update", str(PROJECT), "orchestra_projects_status", status)


_, page = mia.get(TAB)
check("The seating has not been finished yet." in text(page) and "data-seating" not in page,
      "until the parts are assigned, members only learn that the seating is not finished")
phase("parts_assigned")
_, page = mia.get(OVERVIEW)
check("orchestra_tab=seating" not in page, "members see no seating before it is arranged")
phase("open")
PDF = f"/wp-admin/admin-post.php?action=orchestra_seating_pdf&project={PROJECT}"
_, page = conductor.get(TAB)
check("data-seating-form" in page and "Not seated" in page, "conductors open the seating editor")
check(page.index(">Seating<") < page.index(">Assignments<"), "the seating tab comes before the assignments tab")
check(all(name in tray(page) for name in ["Mia", "Max", "Olga", "Lena-Marie"]) and "Carl" not in tray(page)
      and "Mo" not in tray(page).split(), "accepted participants are to be seated, conductors who don't play and those who declined are not")
check("Seat organizers" not in page and 'name="seat_organizers"' not in page,
      "there is no switch for organizers: orchestra-projects decides who plays")
check(cells(page) == 4, "the grid starts with a seat for everyone")
check("0 of 4 people seated." in text(page) and "Conductors are not seated" not in text(page) and "<span data-seating-seated>0</span>" in page,
      "the editor counts the seated people, and the script keeps the number up to date")
labels = re.findall(r'class="orchestra-seating__label"[^>]*>([^<]*)<', page)
check(labels == ["A", "1", "2", "3", "4"] and "Row A, seat 4" in page,
      "rows are labelled with letters from the front, columns with numbers from the left")

# --- Arranging ----------------------------------------------------------------------------------
_, page = save(conductor, {"mia": "1-1", "max": "1-2", "organizer": "1-3", "lena": "1-4"})
check("The seating has been saved." in text(page) and seats() == {"mia": "1-1", "max": "1-2", "organizer": "1-3", "lena": "1-4"},
      "conductors seat people")
_, page = save(organizer, {"mia": "1-2", "max": "1-1", "organizer": "1-3", "lena": "1-4"})
check(seats()["mia"] == "1-2" and seats()["max"] == "1-1", "organizers rearrange the seating")
_, page = save(conductor, {"mia": "1-1", "max": "1-1"})
check("Two people cannot sit on the same seat." in text(page) and seats()["mia"] == "1-2", "a seat holds one person")
_, page = save(conductor, {"mia": "5-1"})
check("outside the grid" in text(page), "seats outside the grid are rejected")

# --- Viewing ------------------------------------------------------------------------------------
phase("parts_assigned")
_, page = mia.get(OVERVIEW)
check("orchestra_tab=seating" in page, "members see the seating once it is arranged")
_, page = mia.get(TAB)
plain = text(page)
check("data-seating-form" not in page and "Mia Horn 1" in plain and "Max Horn 2" in plain and "Olga —" in plain
      and "Voices in Pirates of the Caribbean (1 of 2)" in plain, "members see names and voices, without editing")
check(re.search(f'data-seating-voice="{SEED["dance"]}"[^>]* hidden>', page) is not None and 'data-seating-step="1"' in page,
      "the voices of every piece are there to step through")
check("Lena-Marie Sophie von Hohenzollern-Sigmaringen" in plain, "long names are shown")
# Row A: Max (Horn 2), Mia (Horn 1), Olga and Lena without a part in Pirates of the Caribbean.
check(color_of(page, "Mia") == "0" and color_of(page, "Max") == "1" and color_of(page, "Olga") is None,
      "every voice has its own color, people without a voice have none")
check({"is-line-left", "is-line-right", "is-line-front"} <= set(cell_classes(page, "1-1"))
      and {"is-line-left", "is-line-right"} <= set(cell_classes(page, "1-2")),
      "every person is outlined, also towards neighbours with different voices and the edge of the grid")
check("is-line-right" not in cell_classes(page, "1-3") and "is-line-left" not in cell_classes(page, "1-4"),
      "there is no line between neighbours with the same voice")
check("Download PDF" not in page, "members see no PDF download")
status, _, body = mia.request(PDF)
check(status == 403 and not body.startswith(b"%PDF"), "members cannot download the seating")
_, page = conductor.get(TAB)
check("Download PDF" in page, "conductors can download the seating as a PDF")
status, headers, body = conductor.request(PDF)
check(status == 200 and headers.get("content-type") == "application/pdf" and body.startswith(b"%PDF-")
      and "Spring%20Concert%20-%20Seating.pdf" in headers.get("content-disposition", ""),
      "the seating is downloaded as a PDF")
status, _, body = organizer.request(PDF)
check(status == 200 and body.startswith(b"%PDF-"), "organizers can download the seating as a PDF")
with open(os.path.join(WORK, "seating.pdf"), "wb") as handle:
    handle.write(body)
status, _, _ = sam.request(PDF)
check(status == 403, "others cannot download the seating")
_, page = mia.get(f'{TAB}&seating_piece={SEED["dance"]}')
check("Mia Violin 1" in text(page) and "Max —" in text(page) and "Voices in Lord of the Dance (2 of 2)" in text(page),
      "the arrows show the voices of the next piece without JavaScript")
status, _ = save(mia, {"mia": "1-1"}, page=page)
check(status == 403 or "orchestra_seating_save" not in form_of(page), "members cannot change the seating")
status, _ = sam.post("/wp-admin/admin-post.php", {"action": "orchestra_seating_save", "project": str(PROJECT)})
check(status in (403, 400) or seats()["mia"] == "1-2", "others cannot change the seating")

phase("open")

# --- Voices -------------------------------------------------------------------------------------
PIRATES, HORN1, HORN2 = SEED["pirates"], SEED["pirates:Horn 1"], SEED["pirates:Horn 2"]


def parts_in(piece):
    """{login: part ID} of the project's assignments in the piece"""
    rows = wp_json('echo json_encode(array_map(fn($a) => [$a->userId, $a->pieceId, $a->partId],'
                   f' Orchestra\\Projects\\Plugin::instance()->projects()->assignments({PROJECT})));') or []
    names = {v: k for k, v in ids.items()}
    return {names.get(user, user): part for user, piece_id, part in rows if piece_id == piece}


arranged = {"mia": "1-2", "max": "1-1", "organizer": "1-3", "lena": "1-4"}
_, page = conductor.get(TAB)
form = form_of(page)
mia_select = re.search(rf'<select[^>]*name="voice\[{PIRATES}\]\[{ids["mia"]}\]"[^>]*>.*?</select>', form, flags=re.S)
check(mia_select is not None and re.search(rf'value="{HORN1}"[^>]*selected', mia_select.group(0)) is not None
      and field(form, f"voice_was[{PIRATES}][{ids['mia']}]") == str(HORN1),
      "conductors choose the voices in the seating with a select per piece")


def option_groups(page, user):
    """[(group label, [part names])] of a person's voice select"""
    select = re.search(rf'<select[^>]*name="voice\[{PIRATES}\]\[{ids[user]}\]"[^>]*>.*?</select>', page, flags=re.S)
    return [(label, re.findall(r'<option value="\d+"[^>]*>([^<]+)', options)) for label, options
            in re.findall(r'<optgroup label="([^"]+)">(.*?)</optgroup>', select.group(0), flags=re.S)] if select else []


check(option_groups(form, "mia") == [("Never played", ["Horn 1", "Horn 2"])],
      "without any history, the voices are still headed \"Never played\" as a reminder")
check(re.search(rf'<option value="{HORN1}"[^>]*data-seating-tone="\d+" data-seating-color="\d+"'
                rf' data-seating-short="[^"]+" data-seating-long="[^"]+"', mia_select.group(0)) is not None
      and '<option value="" data-seating-tone="">' in mia_select.group(0),
      "every voice option carries its color and its short name, so that changes show right away")
check(re.search(r"<button[^>]*\shidden", form) is None, "the form has no hidden buttons, which themes may show")
# Mia played Horn 1 and later Horn 2 of the piece in two other projects.
wp_eval('$r = new Orchestra\\Projects\\Assignment\\AssignmentRepository($GLOBALS["wpdb"],'
        ' new Orchestra\\Projects\\Database\\Schema($GLOBALS["wpdb"]));'
        f' $r->insert(999998, {PIRATES}, {HORN1}, {ids["mia"]}, 1); $r->insert(999999, {PIRATES}, {HORN2}, {ids["mia"]}, 1);')
_, played_page = conductor.get(TAB)


def option_class(page, user, part):
    select = re.search(rf'<select[^>]*name="voice\[{PIRATES}\]\[{ids[user]}\]"[^>]*>.*?</select>', page, flags=re.S)
    option = re.search(rf'<option value="{part}"([^>]*)>', select.group(0)) if select else None
    match = re.search(r'orchestra-seating__played--(\w+)', option.group(1)) if option else None
    return match.group(1) if match else ""


check(option_class(played_page, "mia", HORN2) == "last" and option_class(played_page, "mia", HORN1) == "earlier"
      and option_class(played_page, "lena", HORN1) == "",
      "the voice select is green for the part played last time, yellow for one played before")
check(option_groups(played_page, "mia") == [("Played last time", ["Horn 2"]), ("Played before", ["Horn 1"])]
      and option_groups(played_page, "lena") == [("Never played", ["Horn 1", "Horn 2"])],
      "the voices are grouped by what the person played before; empty groups are left out")


def option_order(page, user):
    select = re.search(rf'<select[^>]*name="voice\[{PIRATES}\]\[{ids[user]}\]"[^>]*>.*?</select>', page, flags=re.S)
    return re.findall(r'<option value="\d+"[^>]*>([^<]+)', select.group(0)) if select else []


# Mia accepted an earlier project; the others play their first one (orchestra-projects 0.49).
NEW_MARK = '<span class="orchestra-seating__new" title="new member">new</span>'
wp("post", "meta", "update", str(PROJECT), "orchestra_projects_start_date", "2027-03-01")
earlier = int(wp_eval('$id = wp_insert_post(["post_type" => "orchestra_project", "post_status" => "publish",'
                      ' "post_title" => "Earlier"]); update_post_meta($id, "orchestra_projects_status", "completed");'
                      ' update_post_meta($id, "orchestra_projects_start_date", "2026-03-01"); echo $id;'))
wp_eval(f'global $wpdb; $wpdb->insert("{{$wpdb->prefix}}orchestra_projects_participation",'
        f' ["project_id" => {earlier}, "user_id" => {ids["mia"]}, "status" => "accepted"]);')


def person_html(page, name):
    return next((p for p in re.findall(r'<div class="orchestra-seating__person".*?</div>', page, flags=re.S)
                 if f'title="{name}"' in p.split(">", 1)[0]), "")


for session in (conductor, organizer):
    _, mark_page = session.get(TAB)
    check(NEW_MARK in person_html(mark_page, "Max") and NEW_MARK not in person_html(mark_page, "Mia"),
          "the seating marks who plays their first project")
phase("parts_assigned")
_, mark_page = mia.get(TAB)
check("orchestra-seating__new" not in mark_page and "Max" in text(mark_page), "members do not see who is new")
phase("completed")
_, mark_page = conductor.get(TAB)
check(NEW_MARK in person_html(mark_page, "Max"), "completed projects keep the mark for conductors and organizers")
phase("open")
wp_eval(f"wp_delete_post({earlier}, true);")
check(option_order(played_page, "mia") == ["Horn 2", "Horn 1"] and option_order(played_page, "lena") == ["Horn 1", "Horn 2"],
      "the voice played last time comes first, then those played before, then the others, each by name")
wp_eval('global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}orchestra_projects_assignments'
        ' WHERE project_id IN (999998, 999999)");')
_, page = save(conductor, arranged, op="voices", page=page, extra={
    f"voice[{PIRATES}][{ids['lena']}]": str(HORN2), f"voice_was[{PIRATES}][{ids['lena']}]": "",
    f"voice[{PIRATES}][{ids['mia']}]": str(HORN2), f"voice_was[{PIRATES}][{ids['mia']}]": str(HORN1),
})
check("The voice has been changed." in text(page) and parts_in(PIRATES) == {"mia": HORN2, "max": HORN2, "lena": HORN2},
      f"changing a voice changes the assignment in orchestra-projects: {parts_in(PIRATES)}")
check(seats() == arranged, "changing a voice keeps the seating")
_, page = save(organizer, arranged, op="voices", extra={
    f"voice[{PIRATES}][{ids['lena']}]": "", f"voice_was[{PIRATES}][{ids['lena']}]": str(HORN2),
    f"voice[{PIRATES}][{ids['mia']}]": str(HORN1), f"voice_was[{PIRATES}][{ids['mia']}]": str(HORN2),
})
check(parts_in(PIRATES) == {"mia": HORN1, "max": HORN2}, "organizers change voices too, and remove them with —")
save(conductor, arranged, extra={f"voice[{PIRATES}][{ids['mia']}]": str(HORN2),
                                 f"voice_was[{PIRATES}][{ids['mia']}]": str(HORN2)})
check(parts_in(PIRATES)["mia"] == HORN1, "voices that were not changed in the form are left alone")
_, page = save(conductor, arranged, op="voices", extra={
    f"voice[{PIRATES}][{ids['sam']}]": str(HORN1), f"voice_was[{PIRATES}][{ids['sam']}]": ""})
check("sam" not in parts_in(PIRATES), "only the people of the seating get a voice")
phase("parts_assigned")
_, page = mia.get(TAB)
check('name="voice[' not in page and "Mia" in text(page), "members see the voices without selects")
_, page = save(conductor, arranged, op="voices", extra={
    f"voice[{PIRATES}][{ids['lena']}]": str(HORN2), f"voice_was[{PIRATES}][{ids['lena']}]": ""})
check(parts_in(PIRATES).get("lena") == HORN2, "voices can still be changed once the parts are assigned")
save(conductor, arranged, op="voices", extra={
    f"voice[{PIRATES}][{ids['lena']}]": "", f"voice_was[{PIRATES}][{ids['lena']}]": str(HORN2)})
phase("open")

# --- Grid ---------------------------------------------------------------------------------------
placement = {"mia": "1-2", "max": "1-1", "organizer": "1-3", "lena": "1-4"}
_, page = conductor.get(TAB)
check('value="insert_row-2"' in page and 'value="insert_row-1"' in page and 'value="insert_column-5"' in page
      and 'value="delete_column-4"' in page and 'value="delete_row-1"' not in page,
      "there are buttons to insert rows and columns everywhere and to delete them, but not the last row")
_, page = save(conductor, placement, op="insert_row-1")
check(cells(page) == 8 and seats() == {"max": "2-1", "mia": "2-2", "organizer": "2-3", "lena": "2-4"},
      "a row is inserted in front of the others, which move back")
_, page = save(conductor, seats(), op="insert_column-2")
check(cells(page) == 10 and seats() == {"max": "2-1", "mia": "2-3", "organizer": "2-4", "lena": "2-5"},
      "a column is inserted between two others")
check(re.search(r'value="delete_column-3"[^>]*data-orchestra-confirm=', page) is not None
      and re.search(r'value="delete_column-2"[^>]*data-orchestra-confirm=', page) is None,
      "deleting a column with people asks first")
_, page = save(conductor, seats(), op="delete_column-3")
check(cells(page) == 8 and seats() == {"max": "2-1", "organizer": "2-3", "lena": "2-4"} and "Mia" in tray(page),
      "deleting a column unseats the people on it")
_, page = save(conductor, seats(), op="delete_row-1")
check(cells(page) == 4 and seats() == {"max": "1-1", "organizer": "1-3", "lena": "1-4"}, "the rows behind move forward")
_, page = save(conductor, seats(), op="delete_row-1")
check("The last row or column cannot be deleted." in text(page) and cells(page) == 4, "the last row stays")
_, page = save(conductor, seats(), op="delete_column-2")
check(cells(page) == 3 and seats() == {"max": "1-1", "organizer": "1-2", "lena": "1-3"}, "columns are deleted anywhere")
between = {"insert_person": str(ids["mia"]), "insert_at": "1-2"}
_, page = save(conductor, seats(), op="insert_between", extra=between)
check(cells(page) == 4 and seats() == {"max": "1-1", "mia": "1-2", "organizer": "1-3", "lena": "1-4"},
      "putting someone between two people of a full row adds a column and moves the others aside")
_, page = save(conductor, {"mia": "1-2", "organizer": "1-3", "lena": "1-4"}, op="insert_between",
               extra={"insert_person": str(ids["max"]), "insert_at": "1-4"})
check(seats() == {"mia": "1-1", "organizer": "1-2", "max": "1-3", "lena": "1-4"},
      "the others move towards the nearest empty seat of the row")
_, page = save(conductor, seats(), op="insert_between", extra={"insert_person": str(ids["sam"]), "insert_at": "1-2"})
check("The person cannot be seated there." in text(page), "only people of the seating can be put between others")
save(conductor, placement)

# --- Conductors who play -----------------------------------------------------------------------
# Since orchestra-projects 0.57 conductors can play; the seating follows their participation.
wp_eval('global $wpdb; $wpdb->insert("{$wpdb->prefix}orchestra_projects_participation", ["project_id" => '
        f'{PROJECT}, "user_id" => {ids["conductor"]}, "status" => "accepted"]);')
_, page = conductor.get(TAB)
check("Carl" in tray(page), "conductors who play are seated like members")
_, page = save(conductor, placement, op="insert_between",
               extra={"insert_person": str(ids["conductor"]), "insert_at": "1-5"})
check(seats().get("conductor") == "1-5", "conductors who play get a seat")
wp_eval('global $wpdb; $wpdb->delete("{$wpdb->prefix}orchestra_projects_participation", ["project_id" => '
        f'{PROJECT}, "user_id" => {ids["conductor"]}]);')
save(conductor, placement, op="delete_column-5")
_, page = conductor.get(TAB)
check("conductor" not in seats() and "Carl" not in tray(page) and cells(page) == 4,
      "people who no longer play lose their seat")

# --- Taking over another seating ----------------------------------------------------------------
_, page = conductor.get(TAB)
check('name="copy_project"' not in page, "without other seatings there is nothing to take over")
# Autumn Concert (completed, without dates): Mia front left, Max back right, Sam does not take part
# here; in Pirates of the Caribbean Mia played Horn 2 and Max Horn 1. Winter Concert was completed
# two years ago.
OLD = int(wp_eval('$id = wp_insert_post(["post_type" => "orchestra_project", "post_status" => "publish",'
                  ' "post_title" => "Winter Concert"]); update_post_meta($id, "orchestra_projects_status", "completed");'
                  ' update_post_meta($id, "orchestra_projects_start_date", "2024-12-01");'
                  ' update_post_meta($id, "orchestra_projects_end_date", "2024-12-01"); echo $id;'))
wp_eval('global $wpdb; $s = new Orchestra\\Projects\\Database\\Schema($wpdb);'
        f' (new Orchestra\\Projects\\Program\\ProgramRepository($wpdb, $s))->add({AUTUMN}, {PIRATES});'
        ' $r = new Orchestra\\Projects\\Assignment\\AssignmentRepository($wpdb, $s);'
        f' $r->insert({AUTUMN}, {PIRATES}, {HORN2}, {ids["mia"]}, 1); $r->insert({AUTUMN}, {PIRATES}, {HORN1}, {ids["max"]}, 1);'
        f' foreach ([{AUTUMN}, {OLD}] as $p) {{ $wpdb->insert("{{$wpdb->prefix}}orchestra_seating_plans", ["project_id" => $p,'
        ' "grid_rows" => 3, "grid_columns" => 3, "updated_at" => "2026-01-01 00:00:00"]); }'
        f' foreach ([[{ids["mia"]}, 1, 1], [{ids["sam"]}, 2, 2], [{ids["max"]}, 3, 3]] as [$u, $row, $column]) {{'
        f' $wpdb->insert("{{$wpdb->prefix}}orchestra_seating_seats", ["project_id" => {AUTUMN}, "user_id" => $u,'
        ' "seat_row" => $row, "seat_column" => $column]); }')
_, page = conductor.get(TAB)
select = re.search(r'<select[^>]*name="copy_project"[^>]*>.*?</select>', page, flags=re.S)
options = re.findall(r'<option value="(\d+)"', select.group(0)) if select else []
check(options == [str(AUTUMN)], f"other projects with a seating are offered, not those completed over a year ago: {options}")
check(re.search(r'value="copy"[^>]*data-orchestra-confirm=', page) is not None, "taking over a seating asks first")
_, page = save(conductor, placement, op="copy", extra={"copy_project": str(AUTUMN)})
check("The seating of Autumn Concert has been taken over." in text(page) and cells(page) == 4
      and seats() == {"mia": "1-1", "max": "2-2"} and all(n in tray(page) for n in ["Olga", "Lena-Marie"]),
      f"the people of both projects keep their places without empty rows and columns, the others are not seated: {seats()}")
check(parts_in(PIRATES) == {"mia": HORN2, "max": HORN1}, "they get their voices from the other project")
_, page = save(conductor, seats(), op="copy", extra={"copy_project": str(OLD)})
check("Choose a project whose seating can be taken over." in text(page) and seats() == {"mia": "1-1", "max": "2-2"},
      "seatings that are not offered cannot be taken over")
_, page = save(mia, seats(), op="copy", extra={"copy_project": str(AUTUMN)})
check(seats() == {"mia": "1-1", "max": "2-2"}, "members cannot take over a seating")
wp("post", "delete", str(OLD), "--force")
wp_eval(f'global $wpdb; foreach ([{PROJECT}, {AUTUMN}] as $p) {{'
        ' $wpdb->delete("{$wpdb->prefix}orchestra_seating_plans", ["project_id" => $p]);'
        ' $wpdb->delete("{$wpdb->prefix}orchestra_seating_seats", ["project_id" => $p]); }')
save(conductor, placement, op="voices", extra={
    f"voice[{PIRATES}][{ids['mia']}]": str(HORN1), f"voice_was[{PIRATES}][{ids['mia']}]": str(HORN2),
    f"voice[{PIRATES}][{ids['max']}]": str(HORN2), f"voice_was[{PIRATES}][{ids['max']}]": str(HORN1),
})
check(seats() == placement and parts_in(PIRATES) == {"mia": HORN1, "max": HORN2}, "the seating is arranged again")

# --- Seatings of single pieces -------------------------------------------------------------------
DANCE = SEED["dance"]
TAB_DANCE = f"{TAB}&seating_piece={DANCE}"
FRAME = "data-seating-frame"


def plan_rows(piece):
    return int(wp_eval(f'global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {{$wpdb->prefix}}orchestra_seating_plans'
                       f' WHERE project_id = {PROJECT} AND piece_id = {piece}");'))


_, page = conductor.get(TAB)
check(f'value="piece_own-{PIRATES}"' in page and "Make a piece-specific seating" in text(page) and FRAME not in page
      and field(form_of(page), "piece") == "0", "every piece starts with the project seating, and can get its own")
_, page = conductor.get(TAB_DANCE)
_, page = save(conductor, placement, op=f"piece_own-{DANCE}", page=page)
check("This piece now has its own seating." in text(page) and seats(piece=DANCE) == placement and seats() == placement,
      "the seating of a piece starts as a copy of the project seating")
check(FRAME in page and "Piece-specific seating" in text(page) and 'value="piece_project"' in page
      and re.search(r'value="piece_project"[^>]*data-orchestra-confirm=', page) is not None
      and field(form_of(page), "piece") == str(DANCE) and "&quot;own&quot;:true" in page,
      "the piece shows its own seating in a frame, with a button back to the project seating that asks first")
dance = {"mia": "1-4", "lena": "1-2", "max": "1-1", "organizer": "1-3"}
_, page = save(conductor, dance, page=page)
check(seats(piece=DANCE) == dance and seats() == placement, "moving people in the seating of a piece leaves the project seating alone")
_, page = conductor.get(TAB)
check(FRAME not in page and 'value="piece_project"' not in page, "the other pieces keep the project seating")
_, page = save(conductor, placement, page=page, extra={"piece": str(PIRATES)})
check("This piece no longer has its own seating" in text(page) and seats() == placement,
      "a form of a seating that is gone saves nothing")
_, page = save(conductor, placement, op=f"piece_own-{DANCE}")
check("This piece cannot get a seating of its own." in text(page) and seats(piece=DANCE) == dance,
      "a piece has at most one seating of its own")
phase("parts_assigned")
_, page = mia.get(TAB_DANCE)
_, other = mia.get(TAB)
check(FRAME in page and "Piece-specific seating" in text(page) and 'value="piece_' not in page and FRAME not in other,
      "members see the frame of the seating of a piece, without the buttons")
phase("open")
status, _, body = conductor.request(PDF)
pages = len(re.findall(rb"/Type\s*/Page[^s]", body))
check(status == 200 and body.startswith(b"%PDF-") and pages == 2, f"the PDF has a page for every seating: {pages}")
export = wp_json(f'echo json_encode(apply_filters("wp_privacy_personal_data_exporters", [])["orchestra-seating"]["callback"]("mia@example.com"));')
check(export and len(export["data"]) == 2 and {"name": "Piece", "value": "Lord of the Dance"} in export["data"][1]["data"],
      "the personal data export names the piece of a seat")
# Taking over into the seating of a piece: Autumn Concert has no seating of its own for the piece,
# so its project seating is taken over; Lord of the Dance is not on its program, so no voices change.
wp_eval(f'global $wpdb; $wpdb->insert("{{$wpdb->prefix}}orchestra_seating_plans", ["project_id" => {AUTUMN},'
        ' "grid_rows" => 3, "grid_columns" => 3, "updated_at" => "2026-01-01 00:00:00"]);'
        f' foreach ([[{ids["mia"]}, 1, 1], [{ids["max"]}, 3, 3]] as [$u, $row, $column]) {{'
        f' $wpdb->insert("{{$wpdb->prefix}}orchestra_seating_seats", ["project_id" => {AUTUMN}, "user_id" => $u,'
        ' "seat_row" => $row, "seat_column" => $column]); }')
_, page = conductor.get(TAB_DANCE)
check("Replace the seating of this piece" in page, "taking over into the seating of a piece says so")
_, page = save(conductor, dance, op="copy", page=page, extra={"copy_project": str(AUTUMN)})
check(seats(piece=DANCE) == {"mia": "1-1", "max": "2-2"} and seats() == placement
      and parts_in(PIRATES) == {"mia": HORN1, "max": HORN2},
      "taking over replaces only the shown seating of the piece, and only the voices of that piece")
wp_eval(f'global $wpdb; $wpdb->delete("{{$wpdb->prefix}}orchestra_seating_plans", ["project_id" => {AUTUMN}]);'
        f' $wpdb->delete("{{$wpdb->prefix}}orchestra_seating_seats", ["project_id" => {AUTUMN}]);')
_, page = conductor.get(TAB_DANCE)
_, page = save(conductor, {"mia": "1-1", "max": "2-2"}, op="piece_project", page=page)
check("This piece uses the project seating again." in text(page) and plan_rows(DANCE) == 0 and seats(piece=DANCE) == {}
      and seats() == placement and FRAME not in page, "switching back deletes the seating of the piece")

# --- No master seating (removed in 0.16) -----------------------------------------------------
_, page = conductor.get(TAB)
check('value="apply_master"' not in page and "master seating" not in text(page).lower(),
      "projects no longer offer a master seating")


def menu(session):
    nav = re.search(r'<nav class="orchestra-nav".*?</nav>', session.get(PROJECTS)[1], flags=re.S)
    return text(nav.group(0)) if nav else ""


check("Seating" not in menu(conductor) and "Seating" not in menu(mia), "there is no Seating area in the menu")
check(wp_eval('echo shortcode_exists("orchestra_seating") ? "yes" : "no";') == "no",
      "the shortcode of the master seating is gone")
wp_eval('global $wpdb; $wpdb->insert("{$wpdb->prefix}orchestra_seating_plans", ["project_id" => 0, "grid_rows" => 1,'
        ' "grid_columns" => 1, "updated_at" => "2026-01-01 00:00:00"]);'
        f' $wpdb->insert("{{$wpdb->prefix}}orchestra_seating_seats", ["project_id" => 0, "user_id" => {ids["mia"]},'
        ' "seat_row" => 1, "seat_column" => 1]); update_option("orchestra_seating_schema_version", 2);')
wp_eval('(new Orchestra\\Seating\\Database\\Schema($GLOBALS["wpdb"]))->migrateIfOutdated();')
left = wp_json('global $wpdb; echo json_encode([(int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_seating_seats WHERE project_id = 0"),'
               ' (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_seating_plans WHERE project_id = 0")]);')
check(left == [0, 0] and wp("option", "get", "orchestra_seating_schema_version") == "5",
      "updating deletes a saved master seating")

# --- Participation changes ----------------------------------------------------------------------
wp_eval(f'global $wpdb; $wpdb->update("{{$wpdb->prefix}}orchestra_projects_participation", ["status" => "declined"],'
        f' ["project_id" => {PROJECT}, "user_id" => {ids["max"]}]);')
phase("parts_assigned")
_, page = mia.get(TAB)
phase("open")
check("Mia" in text(page) and "Max" not in text(page), "people who no longer take part leave the seating")
for login in ["nia", "ole", "pia"]:
    wp("user", "create", login, f"{login}@example.com", "--role=orchestra_member", "--user_pass=pass",
       f"--display_name={login.title()}")
    # New members are asked to respond to open projects by orchestra-projects; they accept.
    wp_eval(f'global $wpdb; $wpdb->update("{{$wpdb->prefix}}orchestra_projects_participation", ["status" => "accepted"],'
            f' ["project_id" => {PROJECT}, "user_id" => {user_id(login)}]);')
_, page = conductor.get(TAB)
check(cells(page) == 4 and all(n in tray(page) for n in ["Nia", "Ole", "Pia"]),
      "the grid does not grow when more people accept; they are not seated yet")

# --- wp-admin and completed projects ------------------------------------------------------------
status, page = admin.get(f"/wp-admin/admin.php?page=orchestra-projects&project={PROJECT}&tab=seating")
check(status == 200 and "data-seating-form" in page, "administrators arrange the seating in wp-admin")
wp("post", "meta", "update", str(PROJECT), "orchestra_projects_status", "completed")
_, page = conductor.get(TAB)
check("data-seating-form" not in page and "Mia" in text(page), "completed projects show the seating without editing")
wp("post", "meta", "update", str(PROJECT), "orchestra_projects_status", "draft")
_, page = conductor.get(TAB)
check("data-seating-form" in page and 'name="voice[' not in page,
      "while the assignments cannot be changed, the seating shows the voices without selects")
wp("post", "meta", "update", str(PROJECT), "orchestra_projects_status", "open")

# --- Deleting -----------------------------------------------------------------------------------
save(conductor, seats(), op=f"piece_own-{DANCE}", page=conductor.get(TAB_DANCE)[1])
check(plan_rows(DANCE) == 1, "the piece has its own seating again")
wp("user", "delete", str(ids["lena"]), "--yes")
check("lena" not in seats() and "lena" not in seats(piece=DANCE), "deleting a user removes their seats")
export = wp_json(f'echo json_encode(apply_filters("wp_privacy_personal_data_exporters", [])["orchestra-seating"]["callback"]("mia@example.com"));')
check(export and len(export["data"]) == 2 and export["data"][0]["data"][1]["value"] == "A",
      "the seats are in the personal data export")
wp("post", "delete", str(PROJECT), str(AUTUMN), "--force")
left = wp_json('global $wpdb; echo json_encode([(int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_seating_seats "),'
               ' (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}orchestra_seating_plans")]);')
check(left == [0, 0], "deleting the projects removes their seating")
wp("plugin", "deactivate", "orchestra-seating")
wp("plugin", "uninstall", "orchestra-seating")
tables = wp_json('global $wpdb; echo json_encode($wpdb->get_col("SHOW TABLES LIKE \'%orchestra_seating%\'"));')
check(tables == [] and wp("option", "get", "orchestra_seating_schema_version") == "", "uninstalling removes the tables")

print()
if failures:
    print(f"{len(failures)} check(s) failed")
    sys.exit(1)
print("All checks passed")
