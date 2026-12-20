/*
 * Stepping through the voices of the pieces, and arranging the seating by drag and drop (mouse,
 * touch and pen) or with the keyboard.
 *
 * Every person carries one voice per piece of the program; the arrows show the voices of the
 * previous or next piece without reloading, as long as both pieces use the project seating. A piece
 * with a seating of its own has other seats, so stepping to or from it loads the page of that piece
 * (orchestra-core asks first if there are unsaved changes). Without JavaScript the arrows are links.
 * Each voice has
 * a color, and every person has a thick line on each side except towards neighbours with the same
 * voice, so that the sections are outlined.
 *
 * The form keeps one select per person (`seat[userId]` = "row-column" or "" for no seat). Without
 * JavaScript, people are seated with these selects; with JavaScript they are hidden and kept in
 * sync, so the server always receives the selects.
 *
 * - Drag a person onto a seat or back to "Not seated". Dropping on a taken seat swaps the two.
 *   Dropping on the left or right edge of a taken seat puts the person between two people: the
 *   people between there and the nearest empty seat of the row move one seat towards it (to the
 *   right if both are equally near). A full row needs a new column, so the form is submitted with
 *   `op=insert_between` and the server does the same.
 * - The "×" buttons ask before deleting a row or column with people (`data-orchestra-confirm` of
 *   orchestra-core); the question follows the seating while people are moved.
 * - Keyboard: Enter or Space on a person picks them up, the arrow keys move between the seats
 *   (up is further back), Enter or Space places them, Delete or Backspace unseats them, Escape
 *   cancels.
 * - Everything is only saved with "Save seating" (or another button of the form); orchestra-core
 *   0.19 asks before leaving the page with unsaved changes ("orchestra:change" events).
 * - A grid wider than the page scrolls; its cut edges fade out and a hint below it says so.
 * - In projects whose assignments can be changed, the voice of every person is a select of the
 *   parts of the piece (`voice[pieceId][userId]`). Changing it shows the color and lines of the
 *   new voice right away (each option carries its tone) and is saved with the seating. While the
 *   select is closed, its options show the short names of the voices ("Git 1"), while it is open
 *   the full ones ("Gitarre 1"). Pressing a select never starts dragging the person.
 */
(function () {
    'use strict';

    var EDGE = 60;
    var THRESHOLD = 4;
    // The share of a seat's width at its left and right edge that puts a person between two people.
    var INSERT_EDGE = 0.25;

    // Draws a thick line on every side of a seated person, except towards a neighbour with the same
    // voice, like the server does for the first page. Without voices (an empty program), there are
    // no sections and no lines.
    function paint(container) {
        var outline = container.querySelector('[data-seating-voices]') !== null;
        var tones = {};
        Array.prototype.forEach.call(container.querySelectorAll('[data-seating-seat]'), function (cell) {
            var person = cell.querySelector('.orchestra-seating__person');
            tones[cell.getAttribute('data-seating-seat')] = person ? person.getAttribute('data-seating-tone') || '' : null;
        });
        Array.prototype.forEach.call(container.querySelectorAll('[data-seating-seat]'), function (cell) {
            var parts = cell.getAttribute('data-seating-seat').split('-');
            var row = parseInt(parts[0], 10);
            var column = parseInt(parts[1], 10);
            var own = tones[row + '-' + column];
            var neighbours = {
                back: (row + 1) + '-' + column,
                front: (row - 1) + '-' + column,
                left: row + '-' + (column - 1),
                right: row + '-' + (column + 1)
            };
            Object.keys(neighbours).forEach(function (side) {
                var tone = tones[neighbours[side]];
                cell.classList.toggle('is-line-' + side, outline && own != null && (tone == null || tone !== own));
            });
        });
    }

    function showVoice(container, pieceId) {
        Array.prototype.forEach.call(container.querySelectorAll('.orchestra-seating__person'), function (person) {
            Array.prototype.forEach.call(person.querySelectorAll('[data-seating-voice]'), function (voice) {
                var shown = voice.getAttribute('data-seating-voice') === pieceId;
                voice.hidden = !shown;
                if (shown) {
                    ['data-seating-tone', 'data-seating-color'].forEach(function (name) {
                        if (voice.hasAttribute(name)) {
                            person.setAttribute(name, voice.getAttribute(name));
                        } else {
                            person.removeAttribute(name);
                        }
                    });
                }
            });
        });
        paint(container);
    }

    function initVoices(container) {
        var cycler = container.querySelector('[data-seating-voices]');
        if (!cycler) {
            return;
        }
        var pieces = JSON.parse(cycler.getAttribute('data-seating-voices'));
        var title = cycler.querySelector('[data-seating-piece]');
        var index = 0;
        pieces.forEach(function (piece, position) {
            if (String(piece.id) === cycler.getAttribute('data-seating-current')) {
                index = position;
            }
        });

        // The button that gives the shown piece a seating of its own carries the piece in its value.
        var ownPiece = cycler.querySelector('[data-seating-own-piece]');

        function show(position) {
            var next = (position + pieces.length) % pieces.length;
            var id = String(pieces[next].id);
            if (pieces[index].own || pieces[next].own) {
                var page = new URL(window.location.href);
                page.searchParams.set('seating_piece', id);
                page.hash = cycler.id;
                window.location.assign(page.toString());
                return;
            }
            index = next;
            title.textContent = pieces[index].label;
            showVoice(container, id);
            if (ownPiece) {
                ownPiece.value = ownPiece.value.replace(/-\d+$/, '-' + id);
            }
            // Keeps the piece when the page is reloaded, e.g. after saving.
            if (window.history.replaceState) {
                var url = new URL(window.location.href);
                url.searchParams.set('seating_piece', id);
                window.history.replaceState(null, '', url);
            }
            var redirect = container.querySelector('input[name="redirect_to"]');
            if (redirect) {
                var target = new URL(redirect.value, window.location.href);
                target.searchParams.set('seating_piece', id);
                redirect.value = target.toString();
            }
        }

        Array.prototype.forEach.call(cycler.querySelectorAll('[data-seating-step]'), function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                show(index + parseInt(link.getAttribute('data-seating-step'), 10));
            });
        });
    }

    function init(form) {
        form.classList.add('orchestra-seating--js');
        var tray = form.querySelector('[data-seating-tray] .orchestra-seating__tray-list');
        var cells = Array.prototype.slice.call(form.querySelectorAll('[data-seating-cell]'));
        var scroller = form.querySelector('.orchestra-seating__scroll');
        cells.forEach(function (cell) {
            cell.tabIndex = -1;
        });

        function position(cell) {
            var parts = cell.getAttribute('data-seating-cell').split('-');
            return {row: parseInt(parts[0], 10), column: parseInt(parts[1], 10)};
        }

        function cellAt(row, column) {
            return form.querySelector('[data-seating-cell="' + row + '-' + column + '"]');
        }

        // The first empty seat from the front left, or the first seat if all are taken.
        function firstFreeCell() {
            var sorted = cells.slice().sort(function (a, b) {
                var first = position(a);
                var second = position(b);
                return first.row - second.row || first.column - second.column;
            });
            var free = sorted.filter(function (cell) {
                return !cell.querySelector('[data-seating-person]');
            });
            return free[0] || sorted[0] || null;
        }

        function setSeat(person, cell) {
            var select = form.querySelector('[data-seating-select="' + person.getAttribute('data-seating-person') + '"]');
            if (select) {
                select.value = cell ? cell.getAttribute('data-seating-cell') : '';
                select.dispatchEvent(new Event('orchestra:change', {bubbles: true}));
            }
        }

        function refresh() {
            var rows = {};
            var columns = {};
            cells.forEach(function (cell) {
                var taken = !!cell.querySelector('[data-seating-person]');
                cell.classList.toggle('is-empty', !taken);
                if (taken) {
                    var at = position(cell);
                    rows[at.row] = true;
                    columns[at.column] = true;
                }
            });
            Array.prototype.forEach.call(form.querySelectorAll('[data-seating-question]'), function (button) {
                var row = button.getAttribute('data-seating-delete-row');
                var taken = row !== null ? rows[row] : columns[button.getAttribute('data-seating-delete-column')];
                if (taken) {
                    button.setAttribute('data-orchestra-confirm', button.getAttribute('data-seating-question'));
                } else {
                    button.removeAttribute('data-orchestra-confirm');
                }
            });
            var seated = form.querySelector('[data-seating-seated]');
            if (seated) {
                seated.textContent = form.querySelectorAll('[data-seating-cell] [data-seating-person]').length;
            }
            paint(form);
        }

        // Puts the person on the cell, or back to the tray for null. A person already on the cell
        // takes the place the moved person came from.
        function place(person, cell) {
            var from = person.closest('[data-seating-cell]');
            if (cell === from) {
                return;
            }
            if (cell) {
                var other = cell.querySelector('[data-seating-person]');
                if (other && other !== person) {
                    (from || tray).appendChild(other);
                    setSeat(other, from);
                }
                cell.appendChild(person);
            } else {
                tray.appendChild(person);
            }
            setSeat(person, cell);
            refresh();
        }

        // Puts the person in a row in front of the given column, between two people. Returns
        // false if the row is full, so that the server adds a column.
        function insert(person, row, column) {
            tray.appendChild(person);
            var columns = 0;
            while (cellAt(row, columns + 1)) {
                columns++;
            }
            function taken(at) {
                return !!cellAt(row, at).querySelector('[data-seating-person]');
            }
            var left = null;
            var right = null;
            for (var before = column - 1; before >= 1 && left === null; before--) {
                left = taken(before) ? null : before;
            }
            for (var after = column; after <= columns && right === null; after++) {
                right = taken(after) ? null : after;
            }
            if (left === null && right === null) {
                return false;
            }
            var at;
            if (right !== null && (left === null || right - column <= column - 1 - left)) {
                for (at = right - 1; at >= column; at--) {
                    moveTo(cellAt(row, at).querySelector('[data-seating-person]'), cellAt(row, at + 1));
                }
                moveTo(person, cellAt(row, column));
            } else {
                for (at = left + 1; at < column; at++) {
                    moveTo(cellAt(row, at).querySelector('[data-seating-person]'), cellAt(row, at - 1));
                }
                moveTo(person, cellAt(row, column - 1));
            }
            refresh();
            return true;
        }

        function moveTo(person, cell) {
            cell.appendChild(person);
            setSeat(person, cell);
        }

        // Lets the server add a column to the full row and put the person in.
        function insertOnServer(person, row, column) {
            var at = form.querySelector('[data-seating-insert-at]');
            var operation = document.createElement('input');
            operation.type = 'hidden';
            operation.name = 'op';
            operation.value = at.getAttribute('data-seating-insert');
            form.appendChild(operation);
            form.querySelector('[data-seating-insert-person]').value = person.getAttribute('data-seating-person');
            at.value = row + '-' + column;
            // requestSubmit() fires the submit event, so the page keeps its scroll position.
            if (form.requestSubmit) {
                form.requestSubmit();
            } else {
                form.submit();
            }
        }

        // Short names while closed, full names while open.
        function labelOptions(select, attribute) {
            Array.prototype.forEach.call(select.options, function (option) {
                var label = option.getAttribute(attribute);
                if (label !== null && option.textContent !== label) {
                    option.textContent = label;
                }
            });
        }

        Array.prototype.forEach.call(form.querySelectorAll('.orchestra-seating__voice-select'), function (select) {
            labelOptions(select, 'data-seating-short');
            ['pointerdown', 'focus'].forEach(function (type) {
                select.addEventListener(type, function () {
                    labelOptions(select, 'data-seating-long');
                });
            });
            ['blur', 'change'].forEach(function (type) {
                select.addEventListener(type, function () {
                    labelOptions(select, 'data-seating-short');
                });
            });
            // The new voice gets its color and the sections their lines right away.
            select.addEventListener('change', function () {
                var option = select.options[select.selectedIndex];
                ['data-seating-tone', 'data-seating-color'].forEach(function (name) {
                    if (option && option.hasAttribute(name)) {
                        select.setAttribute(name, option.getAttribute(name));
                    } else {
                        select.removeAttribute(name);
                    }
                });
                if (!select.hidden) {
                    showVoice(form, select.getAttribute('data-seating-voice'));
                }
            });
        });

        // Form fields inside a person (the voice select) keep their own mouse and keyboard handling.
        function inField(event) {
            return event.target instanceof Element && event.target.closest('select, input, button') !== null;
        }

        // Dragging ----------------------------------------------------------------------------

        var drag = null;

        function target(x, y) {
            var element = document.elementFromPoint(x, y);
            var found = element ? element.closest('[data-seating-cell], [data-seating-tray]') : null;
            return found && form.contains(found) ? found : null;
        }

        // "before" or "after" when the pointer is on the left or right edge of a seat with someone
        // else on it, i.e. the person is put between two people; null otherwise.
        function edge(cell, x) {
            if (!cell || !cell.hasAttribute('data-seating-cell')) {
                return null;
            }
            var other = cell.querySelector('[data-seating-person]');
            if (!other || other === drag.person) {
                return null;
            }
            var box = cell.getBoundingClientRect();
            var share = (x - box.left) / box.width;
            return share < INSERT_EDGE ? 'before' : share > 1 - INSERT_EDGE ? 'after' : null;
        }

        function mark(found, side) {
            if (drag.target) {
                drag.target.classList.remove('is-drop-target', 'is-insert-before', 'is-insert-after');
            }
            drag.target = found;
            drag.edge = side;
            if (found) {
                found.classList.add(side ? 'is-insert-' + side : 'is-drop-target');
            }
        }

        function move(event) {
            drag.x = event.clientX;
            drag.y = event.clientY;
            if (!drag.moved && Math.abs(drag.x - drag.startX) + Math.abs(drag.y - drag.startY) < THRESHOLD) {
                return;
            }
            if (!drag.moved) {
                drag.moved = true;
                var box = drag.person.getBoundingClientRect();
                drag.ghost = drag.person.cloneNode(true);
                drag.ghost.removeAttribute('data-seating-person');
                drag.ghost.removeAttribute('tabindex');
                drag.ghost.classList.add('orchestra-seating__ghost');
                drag.ghost.style.width = box.width + 'px';
                drag.ghost.style.height = box.height + 'px';
                // Inside the form, so that it keeps the Orchestra styles.
                form.appendChild(drag.ghost);
                drag.person.classList.add('is-dragging');
                window.requestAnimationFrame(autoScroll);
            }
            drag.ghost.style.left = (drag.x - drag.offsetX) + 'px';
            drag.ghost.style.top = (drag.y - drag.offsetY) + 'px';

            var found = target(drag.x, drag.y);
            var side = edge(found, drag.x);
            if (found !== drag.target || side !== drag.edge) {
                mark(found, side);
            }
        }

        // Scrolls the page and the grid while the pointer is near their edges.
        function autoScroll() {
            if (!drag || !drag.moved) {
                return;
            }
            var vertical = 0;
            if (drag.y < EDGE) {
                vertical = -Math.ceil((EDGE - drag.y) / 3);
            } else if (drag.y > window.innerHeight - EDGE) {
                vertical = Math.ceil((drag.y - window.innerHeight + EDGE) / 3);
            }
            if (vertical !== 0) {
                window.scrollBy(0, vertical);
            }
            if (scroller) {
                var box = scroller.getBoundingClientRect();
                if (drag.y >= box.top && drag.y <= box.bottom) {
                    if (drag.x < box.left + EDGE) {
                        scroller.scrollLeft -= Math.ceil((box.left + EDGE - drag.x) / 3);
                    } else if (drag.x > box.right - EDGE) {
                        scroller.scrollLeft += Math.ceil((drag.x - box.right + EDGE) / 3);
                    }
                }
            }
            window.requestAnimationFrame(autoScroll);
        }

        function finish(drop) {
            if (drag.moved) {
                var found = drag.target;
                var side = drag.edge;
                var person = drag.person;
                drag.ghost.remove();
                person.classList.remove('is-dragging');
                mark(null, null);
                if (drop && found && side) {
                    var at = position(found);
                    var column = side === 'before' ? at.column : at.column + 1;
                    if (!insert(person, at.row, column)) {
                        insertOnServer(person, at.row, column);
                    }
                } else if (drop && found && found.hasAttribute('data-seating-cell')) {
                    place(person, found);
                } else if (drop && person.closest('[data-seating-cell]')) {
                    // Dropped anywhere but on a seat: back to "Not seated", which may be hidden.
                    place(person, null);
                }
            }
            drag = null;
        }

        form.addEventListener('pointerdown', function (event) {
            var person = event.target instanceof Element ? event.target.closest('[data-seating-person]') : null;
            if (!person || event.button !== 0 || inField(event)) {
                return;
            }
            event.preventDefault();
            person.setPointerCapture(event.pointerId);
            var box = person.getBoundingClientRect();
            drag = {
                person: person,
                startX: event.clientX,
                startY: event.clientY,
                x: event.clientX,
                y: event.clientY,
                offsetX: event.clientX - box.left,
                offsetY: event.clientY - box.top,
                moved: false,
                ghost: null,
                target: null,
                edge: null
            };
        });
        form.addEventListener('pointermove', function (event) {
            if (drag) {
                move(event);
            }
        });
        form.addEventListener('pointerup', function () {
            if (drag) {
                finish(true);
            }
        });
        form.addEventListener('pointercancel', function () {
            if (drag) {
                finish(false);
            }
        });

        // Keyboard ----------------------------------------------------------------------------

        var picked = null;
        var cursor = null;

        function setCursor(cell) {
            if (cursor) {
                cursor.classList.remove('is-cursor');
            }
            cursor = cell;
            if (cell) {
                cell.classList.add('is-cursor');
                cell.focus();
            }
        }

        function drop(cell) {
            var person = picked;
            picked.classList.remove('is-picked');
            picked = null;
            setCursor(null);
            if (cell !== undefined) {
                place(person, cell);
            }
            person.focus();
        }

        form.addEventListener('keydown', function (event) {
            var key = event.key;
            if (!picked) {
                var person = event.target instanceof Element ? event.target.closest('[data-seating-person]') : null;
                if (!person || inField(event)) {
                    return;
                }
                if (key === 'Enter' || key === ' ') {
                    event.preventDefault();
                    picked = person;
                    person.classList.add('is-picked');
                    setCursor(person.closest('[data-seating-cell]') || firstFreeCell());
                } else if ((key === 'Delete' || key === 'Backspace') && person.closest('[data-seating-cell]')) {
                    event.preventDefault();
                    place(person, null);
                    person.focus();
                }
                return;
            }

            if (key === 'Escape') {
                event.preventDefault();
                drop(undefined);
            } else if (key === 'Enter' || key === ' ') {
                event.preventDefault();
                drop(cursor);
            } else if (key === 'Delete' || key === 'Backspace') {
                event.preventDefault();
                drop(null);
            } else if (cursor && /^Arrow/.test(key)) {
                event.preventDefault();
                var at = position(cursor);
                var next = cellAt(
                    at.row + (key === 'ArrowUp' ? 1 : key === 'ArrowDown' ? -1 : 0),
                    at.column + (key === 'ArrowRight' ? 1 : key === 'ArrowLeft' ? -1 : 0)
                );
                if (next) {
                    setCursor(next);
                }
            }
        });
    }

    // Marks a grid that is wider than the page, and which of its edges are cut, for the faded edges
    // and the hint below it.
    function initScroll(scroll) {
        function update() {
            var scrollable = scroll.scrollWidth > scroll.clientWidth + 1;
            scroll.classList.toggle('is-scrollable', scrollable);
            scroll.classList.toggle('is-more-left', scrollable && scroll.scrollLeft > 1);
            scroll.classList.toggle(
                'is-more-right',
                scrollable && scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 1
            );
        }
        scroll.addEventListener('scroll', update, {passive: true});
        if (window.ResizeObserver) {
            new ResizeObserver(update).observe(scroll);
        } else {
            window.addEventListener('resize', update);
        }
        update();
    }

    Array.prototype.forEach.call(document.querySelectorAll('.orchestra-seating__scroll'), initScroll);
    Array.prototype.forEach.call(document.querySelectorAll('[data-seating]'), initVoices);
    Array.prototype.forEach.call(document.querySelectorAll('[data-seating-form]'), init);
}());
