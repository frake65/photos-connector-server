/* Helpers shared by the file and album parts of the administration page. */
(function () {
    'use strict';

    const number = new Intl.NumberFormat(document.documentElement.lang || undefined);
    const date = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'short', timeStyle: 'short' });
    const format = (template, values) => template.replace(/\{(\w+)\}/g, (match, key) => key in values ? values[key] : match);
    const size = (bytes) => {
        if (bytes === null) { return ''; }
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        let unit = 0;
        while (bytes >= 1024 && unit < units.length - 1) { bytes /= 1024; unit++; }
        return number.format(Math.round(bytes * 10) / 10) + ' ' + units[unit];
    };

    async function request(url, options) {
        const response = await fetch(url, Object.assign({ credentials: 'same-origin' }, options, {
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken || window.OC.requestToken },
        }));
        if (!response.ok) { throw new Error('HTTP ' + response.status); }
        return response.json();
    }

    function element(tag, className, content) {
        const node = document.createElement(tag);
        if (className) { node.className = className; }
        if (content !== undefined) { node.textContent = content; }
        return node;
    }

    window.ApplePhotosConnector = { number, date, size, format, request, element };

    document.addEventListener('DOMContentLoaded', () => {
        const tabs = Array.from(document.querySelectorAll('.apc-tab'));
        const panels = tabs.map((tab) => document.getElementById(tab.getAttribute('aria-controls')));
        const show = (active) => tabs.forEach((tab, index) => {
            tab.setAttribute('aria-selected', String(index === active));
            tab.tabIndex = index === active ? 0 : -1;
            panels[index].hidden = index !== active;
            if (index === active) { panels[index].dispatchEvent(new Event('apc-show')); }
        });
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => show(index));
            tab.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') { return; }
                show((index + 1) % tabs.length);
                tabs[(index + 1) % tabs.length].focus();
            });
        });
    });
})();
