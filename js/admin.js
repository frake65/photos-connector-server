/* Administration page: list imported files, check and rescan them in short batches. */
(function () {
    'use strict';

    function start() {
        const root = document.getElementById('apc-files');
        if (!root) { return; }
        // Nextcloud moves this markup into its settings layout, so keep references, never look up by ID again.
        const $ = (selector) => root.querySelector(selector);
        const text = JSON.parse(root.dataset.text);
        const body = $('tbody');
        const filter = { status: '', user: '', search: '' };
        const selected = new Map(); // asset ID to status
        let offset = 0;
        let list = null;
        let running = false;
        let stop = false;
        let loads = 0;

        const { number, date, size, format, request, element } = window.ApplePhotosConnector;

        function row(file) {
            const tr = element('tr');
            const name = file.filename || (file.path || '').split('/').pop() || '#' + file.id;
            const box = element('input');
            box.type = 'checkbox';
            box.checked = selected.has(file.id);
            box.disabled = running || file.status === 'not_uploaded';
            box.setAttribute('aria-label', format(text.select, { name }));
            box.addEventListener('change', () => {
                if (box.checked) { selected.set(file.id, file.status); } else { selected.delete(file.id); }
                update();
            });
            const cells = [box, element('span', '', name), element('span', '', file.user), element('span', '', size(file.bytes)),
                element('span', 'apc-badge apc-badge--' + file.status, text.status[file.status] || file.status),
                element('span', '', file.checkedAt ? date.format(new Date(file.checkedAt)) : text.never)].map((content) => {
                const td = element('td');
                td.append(content);
                tr.append(td);
                return td;
            });
            if (file.path) { cells[1].append(element('span', 'apc-sub', file.path)); }
            if (file.source) { cells[2].append(element('span', 'apc-sub', file.source)); }
            if (text.detail[file.detail]) { cells[4].append(element('span', 'apc-sub', text.detail[file.detail])); }
            if (file.foundPath) { cells[4].append(element('span', 'apc-sub', format(text.foundAt, { path: file.foundPath }))); }
            if (file.contentCheckedAt) {
                cells[5].append(element('span', 'apc-sub', format(text.contentChecked, { date: date.format(new Date(file.contentCheckedAt)) })));
            }
            return tr;
        }

        /** Entries a cleanup would apply to: abandoned uploads in their own list, else the selected or listed missing files. */
        function missing() {
            if (filter.status === 'not_uploaded') { return { ids: [], count: list ? list.abandoned : 0 }; }
            const ids = Array.from(selected.keys()).filter((id) => selected.get(id) === 'missing');
            if (selected.size) { return { ids, count: ids.length }; }
            return { ids, count: list && (filter.status === '' || filter.status === 'missing') ? list.summary.missing : 0 };
        }

        /** Entries that can be allowed again: the selection, or the whole list of excluded photos. */
        function excluded() {
            const ids = Array.from(selected.keys()).filter((id) => selected.get(id) === 'excluded');
            return { ids, count: selected.size ? ids.length : (list && filter.status === 'excluded' ? list.total : 0) };
        }

        /** Buttons, selection and scope follow from the current state. */
        function update() {
            const count = selected.size || (list ? list.checkable : 0);
            root.querySelectorAll('.apc-run').forEach((button) => { button.disabled = running || count === 0; });
            root.querySelectorAll('.apc-tile, .apc-user, .apc-search').forEach((control) => { control.disabled = running; });
            body.querySelectorAll('input').forEach((box, index) => { box.disabled = running || list.files[index].status === 'not_uploaded'; });
            $('.apc-cleanup').disabled = running || missing().count === 0;
            $('.apc-exclude').disabled = running || filter.status === 'not_uploaded' || missing().count === 0;
            $('.apc-readmit').hidden = excluded().count === 0;
            $('.apc-readmit').disabled = running;
            $('.apc-stop').hidden = !running;
            $('.apc-progress').hidden = !running;
            $('.apc-scope').textContent = list ? format(selected.size ? text.scopeSelected : text.scopeAll, { count: number.format(count) }) : '';
            const selectable = list ? list.files.filter((file) => file.status !== 'not_uploaded') : [];
            const chosen = selectable.filter((file) => selected.has(file.id)).length;
            $('.apc-all').disabled = running || selectable.length === 0;
            $('.apc-all').checked = chosen > 0 && chosen === selectable.length;
            $('.apc-all').indeterminate = chosen > 0 && chosen < selectable.length;
            $('.apc-prev').disabled = running || !list || list.offset === 0;
            $('.apc-next').disabled = running || !list || list.offset + list.files.length >= list.total;
        }

        function render() {
            const sum = Object.values(list.summary).reduce((total, value) => total + value, 0);
            root.querySelectorAll('.apc-tile').forEach((tile) => {
                tile.querySelector('.apc-tile__count').textContent = number.format(tile.dataset.status ? list.summary[tile.dataset.status] : sum);
                tile.setAttribute('aria-pressed', String(tile.dataset.status === filter.status));
            });
            body.replaceChildren(...list.files.map(row));
            if (list.files.length === 0) {
                const td = element('td', 'apc-sub', text.empty);
                td.colSpan = 6;
                const tr = element('tr');
                tr.append(td);
                body.append(tr);
            }
            $('.apc-range').textContent = list.total === 0 ? '' : format(text.page, {
                from: number.format(list.offset + 1), to: number.format(list.offset + list.files.length), total: number.format(list.total),
            });
            update();
        }

        async function load() {
            const current = ++loads;
            try {
                const result = await request(root.dataset.listUrl + '?' + new URLSearchParams(Object.assign({ offset }, filter)));
                if (current !== loads) { return; }
                if (result.files.length === 0 && result.total > 0) {
                    // The last page emptied, for example after a rescan.
                    offset = Math.floor((result.total - 1) / result.limit) * result.limit;
                    return load();
                }
                list = result;
                render();
            } catch (error) {
                if (current === loads) { $('.apc-message').textContent = text.loadFailed; }
            }
        }

        function change(values) {
            Object.assign(filter, values);
            offset = 0;
            selected.clear();
            $('.apc-message').textContent = '';
            return load();
        }

        async function run(mode) {
            const ids = Array.from(selected.keys());
            const total = ids.length || list.checkable;
            const progress = $('.apc-progress');
            const message = $('.apc-message');
            const show = (template, values) => { message.textContent = format(template, values); };
            let done = 0, repaired = 0, problems = 0, after = 0;
            running = true;
            stop = false;
            progress.max = total;
            progress.value = 0;
            show(text.progress, { done: 0, total: number.format(total) });
            update();
            try {
                do {
                    const result = await request(root.dataset.checkUrl, { method: 'POST', body: JSON.stringify(Object.assign({ mode, after, ids }, filter)) });
                    done += result.processed;
                    repaired += result.repaired;
                    problems += result.processed - result.counts.ok - result.counts.excluded;
                    after = result.next;
                    progress.value = done;
                    show(text.progress, { done: number.format(done), total: number.format(total) });
                } while (after !== null && !stop);
                show(after === null ? text.finished : text.stopped, {
                    done: number.format(done), total: number.format(total), repaired: number.format(repaired), problems: number.format(problems),
                });
            } catch (error) {
                show(text.failed, { done: number.format(done) });
            }
            running = false;
            selected.clear();
            update();
            await load();
        }

        /** What an action applies to, and where and how it is carried out. */
        const actions = {
            cleanup: { url: root.dataset.cleanupUrl, done: 'removed', target: missing },
            exclude: { url: root.dataset.excludeUrl, done: 'excluded', target: missing },
            readmit: { url: root.dataset.readmitUrl, done: 'readmitted', target: excluded },
        };

        /** Apply an action to its target in short requests, with the reasons for skipped entries. */
        async function apply(name, includeTrash) {
            const action = actions[name];
            const { ids, count } = action.target();
            const message = $('.apc-message');
            const progress = $('.apc-progress');
            const total = { processed: 0, done: 0 };
            const show = (template) => {
                const reasons = Object.keys(text.kept).filter((key) => total[key]).map((key) => format(text.kept[key], { count: number.format(total[key]) }));
                message.textContent = format(template, { removed: number.format(total.done), kept: number.format(total.processed - total.done) })
                    + (reasons.length ? ' (' + reasons.join(', ') + ')' : '');
            };
            const step = () => {
                progress.value = total.processed;
                message.textContent = format(text.cleanupProgress, { done: number.format(total.processed), total: number.format(count) });
            };
            let after = 0;
            running = true;
            stop = false;
            progress.max = count;
            step();
            update();
            try {
                do {
                    const body = { user: filter.user, search: filter.search, status: filter.status, ids, includeTrash, after };
                    const result = await request(action.url, { method: 'POST', body: JSON.stringify(body) });
                    total.processed += result.processed;
                    total.done += result[action.done];
                    Object.keys(text.kept).forEach((key) => { total[key] = (total[key] || 0) + (result[key] || 0); });
                    after = result.next;
                    step();
                } while (after !== null && !stop);
                show(after === null ? text[name + 'Done'] : text[name + 'Stopped']);
            } catch (error) {
                show(text[name + 'Failed']);
            }
            running = false;
            selected.clear();
            update();
            await load();
        }

        const dialog = $('.apc-dialog');
        let asked = '';
        Object.keys(actions).forEach((name) => $('.apc-' + name).addEventListener('click', () => {
            const abandoned = name === 'cleanup' && filter.status === 'not_uploaded';
            asked = name;
            dialog.querySelector('h3').textContent = text.title[name];
            $('.apc-confirm').textContent = text.confirm[name];
            dialog.querySelectorAll('[data-action]').forEach((part) => { part.hidden = part.dataset.action !== name; });
            $('.apc-dialog__question').textContent = format(text[name + (abandoned ? 'Abandoned' : selected.size ? 'Selected' : 'All')],
                { count: number.format(actions[name].target().count) });
            $('.apc-trash-option').hidden = abandoned;
            $('.apc-trash').checked = false;
            dialog.showModal();
        }));
        $('.apc-cancel').addEventListener('click', () => dialog.close());
        $('.apc-confirm').addEventListener('click', () => { dialog.close(); apply(asked, $('.apc-trash').checked); });
        root.querySelectorAll('.apc-tile').forEach((tile) => tile.addEventListener('click', () => change({ status: tile.dataset.status })));
        root.querySelectorAll('.apc-run').forEach((button) => button.addEventListener('click', () => run(button.dataset.mode)));
        $('.apc-stop').addEventListener('click', () => { stop = true; });
        $('.apc-user').addEventListener('change', (event) => change({ user: event.target.value }));
        let typing;
        $('.apc-search').addEventListener('input', (event) => {
            clearTimeout(typing);
            typing = setTimeout(() => { if (!running) { change({ search: event.target.value.trim() }); } }, 300);
        });
        $('.apc-all').addEventListener('change', (event) => {
            list.files.forEach((file) => {
                if (file.status === 'not_uploaded') { return; }
                if (event.target.checked) { selected.set(file.id, file.status); } else { selected.delete(file.id); }
            });
            render();
        });
        $('.apc-prev').addEventListener('click', () => { offset = Math.max(0, offset - list.limit); load(); });
        $('.apc-next').addEventListener('click', () => { offset += list.limit; load(); });
        update();
        load();
    }

    document.addEventListener('DOMContentLoaded', start);
})();
