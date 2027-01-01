/* Administration page: compare transferred albums with Nextcloud Photos and repair selected ones. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.getElementById('apc-albums');
        if (!root) { return; }
        const { number, format, request, element } = window.ApplePhotosConnector;
        const $ = (selector) => root.querySelector(selector);
        const text = JSON.parse(root.dataset.text);
        const filter = { status: '', user: '', search: '' };
        const selected = new Set();
        const repairable = (album) => album.status === 'incomplete' || album.status === 'missing';
        let offset = 0;
        let list = null;
        let running = false;
        let loads = 0;

        async function details(album, tr, button) {
            button.disabled = true;
            try {
                const result = await request(root.dataset.listUrl + '/' + album.id);
                const photos = element('ul', 'apc-photos');
                result.photos.forEach((photo) => {
                    const item = element('li', '', photo.path || photo.filename || '#' + photo.asset);
                    item.append(element('span', 'apc-sub', text.photo[photo.state]));
                    photos.append(item);
                });
                if (result.photos.length < album.missing + album.outdated + album.notUploaded && result.photos.length >= 100) {
                    photos.append(element('li', 'apc-sub', format(text.more, { count: number.format(result.photos.length) })));
                }
                const row = element('tr');
                const td = element('td');
                td.colSpan = 5;
                td.append(photos);
                row.append(element('td'), td);
                tr.after(row);
                button.hidden = true;
            } catch (error) {
                $('.apc-message').textContent = text.loadFailed;
                button.disabled = false;
            }
        }

        function row(album) {
            const tr = element('tr');
            const add = (...content) => { const td = element('td'); td.append(...content); tr.append(td); };
            const box = element('input');
            box.type = 'checkbox';
            box.checked = selected.has(album.id);
            box.dataset.repairable = repairable(album) ? '1' : '';
            box.setAttribute('aria-label', format(text.select, { name: album.name }));
            box.addEventListener('change', () => {
                if (box.checked) { selected.add(album.id); } else { selected.delete(album.id); }
                update();
            });
            add(box);
            add(element('span', '', album.name), ...(album.photosName && album.photosName !== album.name
                ? [element('span', 'apc-sub', format(text.photosName, { name: album.photosName }))] : []));
            add(element('span', '', album.user), element('span', 'apc-sub', album.sourceName || ''));
            const counts = [];
            // Without an assigned album, every photo would count as missing.
            if (repairable(album) && album.missing) { counts.push(format(text.missingPhotos, { count: number.format(album.missing) })); }
            if (album.outdated) { counts.push(format(text.outdatedPhotos, { count: number.format(album.outdated) })); }
            if (album.notUploaded) { counts.push(format(text.notUploaded, { count: number.format(album.notUploaded) })); }
            add(element('span', '', number.format(album.photos)), element('span', 'apc-sub', counts.join(', ')));
            add(element('span', 'apc-badge apc-badge--' + album.status, text.status[album.status]));
            if (counts.length && album.status !== 'not_synced' && album.status !== 'pending') {
                const button = element('button', '', text.details);
                button.type = 'button';
                button.addEventListener('click', () => details(album, tr, button));
                add(button);
            } else { add(); }
            return tr;
        }

        function update() {
            const boxes = Array.from(root.querySelectorAll('tbody input'));
            boxes.forEach((box) => { box.disabled = running || !box.dataset.repairable; });
            const usable = boxes.filter((box) => box.dataset.repairable);
            const chosen = usable.filter((box) => box.checked).length;
            $('.apc-all').disabled = running || usable.length === 0;
            $('.apc-all').checked = chosen > 0 && chosen === usable.length;
            $('.apc-all').indeterminate = chosen > 0 && chosen < usable.length;
            $('.apc-repair').disabled = running || selected.size === 0;
            root.querySelectorAll('.apc-reload, .apc-tile, .apc-user, .apc-search').forEach((control) => { control.disabled = running; });
            $('.apc-scope').textContent = selected.size ? format(text.selection, { count: number.format(selected.size) }) : text.noSelection;
            $('.apc-prev').disabled = running || !list || list.offset === 0;
            $('.apc-next').disabled = running || !list || list.offset + list.albums.length >= list.total;
        }

        function render() {
            const sum = Object.values(list.summary).reduce((total, value) => total + value, 0);
            root.querySelectorAll('.apc-tile').forEach((tile) => {
                tile.querySelector('.apc-tile__count').textContent = number.format(tile.dataset.status ? list.summary[tile.dataset.status] : sum);
                tile.setAttribute('aria-pressed', String(tile.dataset.status === filter.status));
            });
            const body = $('tbody');
            body.replaceChildren(...list.albums.map(row));
            if (list.albums.length === 0) {
                const tr = element('tr');
                const td = element('td', 'apc-sub', text.empty);
                td.colSpan = 6;
                tr.append(td);
                body.append(tr);
            }
            $('.apc-range').textContent = list.total === 0 ? '' : format(text.page, {
                from: number.format(list.offset + 1), to: number.format(list.offset + list.albums.length), total: number.format(list.total),
            });
            update();
        }

        async function load() {
            const current = ++loads;
            try {
                const result = await request(root.dataset.listUrl + '?' + new URLSearchParams(Object.assign({ offset }, filter)));
                if (current !== loads) { return; }
                if (result.albums.length === 0 && result.total > 0) {
                    offset = Math.floor((result.total - 1) / result.limit) * result.limit;
                    return load();
                }
                list = result;
                render();
            } catch (error) {
                if (current === loads) { $('.apc-message').textContent = error.message === 'HTTP 409' ? text.unavailable : text.loadFailed; }
            }
        }

        function change(values) {
            Object.assign(filter, values);
            offset = 0;
            selected.clear();
            $('.apc-message').textContent = '';
            return load();
        }

        async function repair() {
            const ids = Array.from(selected);
            const message = $('.apc-message');
            const total = { created: 0, added: 0, failed: 0 };
            const show = (template) => {
                message.textContent = format(template, Object.fromEntries(Object.entries(total).map(([key, value]) => [key, number.format(value)])));
            };
            running = true;
            update();
            show(text.running);
            try {
                let after = [0, 0];
                do {
                    const result = await request(root.dataset.repairUrl, { method: 'POST', body: JSON.stringify({ ids, after }) });
                    Object.keys(total).forEach((key) => { total[key] += result[key]; });
                    after = result.next;
                    show(text.running);
                } while (after !== null);
                show(text.finished);
            } catch (error) {
                show(text.failed);
            }
            running = false;
            selected.clear();
            update();
            await load();
        }

        // Always current when opened, for example after a file rescan.
        root.addEventListener('apc-show', () => { if (!running) { load(); } });
        root.querySelectorAll('.apc-tile').forEach((tile) => tile.addEventListener('click', () => change({ status: tile.dataset.status })));
        $('.apc-reload').addEventListener('click', () => change({}));
        $('.apc-repair').addEventListener('click', repair);
        $('.apc-user').addEventListener('change', (event) => change({ user: event.target.value }));
        let typing;
        $('.apc-search').addEventListener('input', (event) => {
            clearTimeout(typing);
            typing = setTimeout(() => { if (!running) { change({ search: event.target.value.trim() }); } }, 300);
        });
        $('.apc-all').addEventListener('change', (event) => {
            list.albums.filter(repairable).forEach((album) => {
                if (event.target.checked) { selected.add(album.id); } else { selected.delete(album.id); }
            });
            render();
        });
        $('.apc-prev').addEventListener('click', () => { offset = Math.max(0, offset - list.limit); load(); });
        $('.apc-next').addEventListener('click', () => { offset += list.limit; load(); });
        update();
    });
})();
