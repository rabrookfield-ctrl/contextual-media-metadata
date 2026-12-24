/* global CMM */
(() => {
    'use strict';
    const $ = id => document.getElementById(id);
    const scan = $('cmm-scan');
    const stop = $('cmm-stop');
    const generate = $('cmm-generate');
    const selectAll = $('cmm-select-all');
    const clearSelection = $('cmm-clear-selection');
    const applyAll = $('cmm-apply-all');
    const historyMore = $('cmm-history-more');
    const progress = $('cmm-progress');
    const results = $('cmm-results');
    let state = null;
    let scanFilenames = null;
    const scanOptionsChanged = () => scanFilenames !== null && scanFilenames !== $('cmm-filenames').checked;
    let busy = false;
    let stopping = false;
    const cards = new Map();
    const shownHistory = new Set();

    function updateSelection() {
        const available = [...cards.values()].filter(card => !card.select.disabled);
        const selected = available.filter(card => card.select.checked).length;
        const ready = !busy && state && state.phase === 'done';
        selectAll.disabled = !ready || available.length === selected;
        clearSelection.disabled = !ready || selected === 0;
        generate.disabled = !ready || scanOptionsChanged() || selected === 0;
        const pending = [...cards.values()].filter(card => card.applyReady).length;
        applyAll.disabled = !ready || pending === 0;
        applyAll.textContent = `Apply all suggestions (${pending})`;
        $('cmm-count').textContent = `${cards.size} images found · ${selected} selected`;
    }

    selectAll.addEventListener('click', () => {
        if (busy || !state || state.phase !== 'done') return;
        for (const card of cards.values()) {
            if (!card.select.disabled) card.select.checked = true;
        }
        updateSelection();
    });

    clearSelection.addEventListener('click', () => {
        if (busy || !state || state.phase !== 'done') return;
        for (const card of cards.values()) card.select.checked = false;
        updateSelection();
    });

    async function api(route, body) {
        const response = await fetch(CMM.root + route, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CMM.nonce },
            body: JSON.stringify(body)
        });
        let data;
        try { data = await response.json(); }
        catch (_) { throw new Error('The server returned an unreadable response. Check the hosting timeout and WordPress logs.'); }
        if (!response.ok) throw new Error(data.message || 'The request failed.');
        return data;
    }

    function node(tag, text, className) {
        const element = document.createElement(tag);
        if (text !== undefined) element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function link(text, href) {
        const element = node('a', text);
        // Only use HTTP(S) URLs returned by WordPress.
        try {
            const url = new URL(href, window.location.origin);
            if (!['https:', 'http:'].includes(url.protocol)) return element;
            element.href = url.href;
            element.target = '_blank';
            element.rel = 'noopener noreferrer';
        } catch (_) { /* Render text when the URL is invalid. */ }
        return element;
    }

    function setBusy(value) {
        busy = value;
        scan.disabled = value;
        stop.disabled = !value;
        updateSelection();
        $('cmm-filenames').disabled = value;
        for (const card of cards.values()) {
            for (const button of card.el.querySelectorAll('button')) {
                button.disabled = value || button.dataset.unavailable === 'true' || (button === card.one && scanOptionsChanged());
            }
            card.title.disabled = value || !card.applyReady || !card.suggestion.targets.includes('title');
            card.description.disabled = value || !card.applyReady || !card.suggestion.targets.includes('description');
        }
        for (const button of $('cmm-history').querySelectorAll('button')) button.disabled = value || button.dataset.unavailable === 'true';
        historyMore.disabled = value;
    }

    async function applyCard(card) {
        const response = await api('apply', {
            id: card.item.id, title: card.title.value, description: card.description.value
        });
        card.status.textContent = response.message;
        card.applyReady = false;
        card.apply.dataset.unavailable = 'true';
        card.one.dataset.unavailable = 'true';
        card.select.checked = false;
        card.select.disabled = true;
        card.title.disabled = true;
        card.description.disabled = true;
        card.heading.textContent = card.title.value || `Untitled image #${card.item.id}`;
        card.undo.dataset.unavailable = 'false';
        card.undo.hidden = false;
    }

    function markUndone(card, message) {
        card.status.textContent = message;
        card.applyReady = false;
        card.select.checked = false;
        card.select.disabled = true;
        card.title.value = card.item.title;
        card.description.value = card.item.description;
        card.heading.textContent = card.item.title || `Untitled image #${card.item.id}`;
        for (const button of card.el.querySelectorAll('button')) button.dataset.unavailable = 'true';
    }

    function preview(card, suggestion) {
        card.preview.replaceChildren();
        card.suggestion = suggestion;
        card.applyReady = true;
        card.select.checked = false;
        card.title.value = suggestion.targets.includes('title') ? suggestion.title : card.item.title;
        card.description.value = suggestion.targets.includes('description') ? suggestion.description : card.item.description;
        card.title.disabled = !suggestion.targets.includes('title');
        card.description.disabled = !suggestion.targets.includes('description');
        const note = node('p', suggestion.review_note || 'Review the suggested metadata before applying.');
        const scope = node('p', `Context: ${suggestion.context_count} of ${suggestion.usage_count} matching posts used. Model: ${suggestion.model}.`);
        const apply = node('button', 'Apply reviewed metadata', 'button button-primary');
        apply.type = 'button';
        apply.disabled = busy;
        apply.addEventListener('click', () => operation(card, async () => {
            await applyCard(card);
            await loadHistory();
        }));
        card.apply = apply;
        card.preview.append(note, scope, apply);
    }

    function render(item) {
        const el = node('article', undefined, 'cmm-card');
        const media = node('div', undefined, 'cmm-media');
        if (item.image) {
            const img = node('img');
            img.src = item.image;
            img.alt = '';
            img.loading = 'lazy';
            media.append(img);
        }
        media.append(link(`Edit image #${item.id}`, item.edit));
        const content = node('div', undefined, 'cmm-content');
        const heading = node('h2', item.title || `Untitled image #${item.id}`);
        const selection = node('label');
        const select = node('input');
        select.type = 'checkbox';
        // Explicit selection bounds paid API usage. Unsupported images cannot be selected.
        select.checked = false;
        select.disabled = !item.supported;
        select.addEventListener('change', updateSelection);
        selection.append(select, document.createTextNode(' Select for generation'));
        content.append(heading, selection, node('p', 'Missing: ' + item.missing.join(', ')));
        const existing = node('details');
        existing.append(node('summary', 'Original title and description'), node('p', 'Title: ' + (item.title || '(blank)')), node('p', 'Description: ' + (item.description || '(blank)')));
        const usage = node('details');
        usage.append(node('summary', `Used in ${item.usages.length} published posts/pages`));
        const list = node('ul');
        for (const post of item.usages) {
            const li = node('li');
            li.append(link(post.title || '(untitled post)', post.url));
            list.append(li);
        }
        usage.append(list);
        if (!item.usages.length) usage.append(node('p', 'No supported references found. Generation will use the image alone.'));
        const titleLabel = node('label', 'Suggested title');
        const title = node('input');
        title.type = 'text';
        title.maxLength = 160;
        title.disabled = true;
        title.value = item.title;
        titleLabel.append(title);
        const descriptionLabel = node('label', 'Suggested description');
        const description = node('textarea');
        description.rows = 4;
        description.maxLength = 1500;
        description.disabled = true;
        description.value = item.description;
        descriptionLabel.append(description);
        const one = node('button', 'Generate suggestion', 'button');
        one.type = 'button';
        one.dataset.unavailable = String(!item.supported);
        one.disabled = busy || !item.supported;
        const undo = node('button', 'Undo last applied change', 'button');
        undo.type = 'button';
        undo.hidden = !item.can_undo;
        undo.dataset.unavailable = String(!item.can_undo);
        const previewArea = node('div', undefined, 'cmm-preview');
        const status = node('p', '', 'cmm-card-status');
        status.setAttribute('role', 'status');
        const card = { item, el, heading, select, title, description, preview: previewArea, one, undo, status, applyReady: false };
        one.addEventListener('click', () => {
            if (scanOptionsChanged()) return;
            return operation(card, async () => {
            preview(card, await api('generate', { id: item.id, token: state.token }));
            status.textContent = 'Suggestion ready. Only the fields marked missing will be applied.';
            });
        });
        undo.addEventListener('click', () => operation(card, async () => {
            const response = await api('undo', { id: item.id });
            markUndone(card, response.message);
            await loadHistory();
        }));
        content.append(existing, usage, one, titleLabel, descriptionLabel, previewArea, undo, status);
        if (!item.supported) content.append(node('p', 'This image format is listed for auditing but is not supported for generation. Use a JPEG, PNG, or WebP copy.'));
        el.append(media, content);
        cards.set(item.id, card);
        results.append(el);
        if (item.suggestion) preview(card, item.suggestion);
    }

    async function operation(card, action) {
        if (busy) return;
        setBusy(true);
        card.status.textContent = 'Working…';
        try { await action(); }
        catch (error) { card.status.textContent = error.message; }
        finally { setBusy(false); }
    }

    scan.addEventListener('click', async () => {
        if (busy) return;
        stopping = false;
        cards.clear();
        results.replaceChildren();
        $('cmm-count').textContent = '';
        setBusy(true);
        try {
            scanFilenames = $('cmm-filenames').checked;
            state = await api('scan/start', { filenames: scanFilenames });
            while (state.phase !== 'done' && !stopping) {
                const response = await api('scan/step', { token: state.token });
                state = response.state;
                for (const item of response.items) render(item);
                progress.textContent = `${state.posts} posts indexed · ${state.images} images checked · ${state.found} images need metadata`;
            }
            progress.textContent += stopping ? '. Scan stopped. Start a new scan to continue.' : '. Scan complete.';
            updateSelection();
        } catch (error) {
            progress.textContent = error.message;
            state = null;
        } finally { setBusy(false); }
    });

    $('cmm-filenames').addEventListener('change', () => {
        setBusy(busy);
        if (scanOptionsChanged()) {
            progress.textContent = 'Scan option changed. Scan the media library again before generating with this option. Saved suggestions remain available.';
        } else if (state && state.phase === 'done') {
            progress.textContent = `${state.posts} posts indexed · ${state.images} images checked · ${state.found} images need metadata. Scan complete.`;
        }
    });

    stop.addEventListener('click', () => {
        stopping = true;
        stop.disabled = true;
        progress.textContent = 'Stopping after the current request finishes…';
    });

    generate.addEventListener('click', async () => {
        if (busy || !state || state.phase !== 'done' || scanOptionsChanged()) return;
        const selected = [...cards.values()].filter(card => card.select.checked && !card.select.disabled);
        if (!selected.length) {
            progress.textContent = 'Select at least one image to generate suggestions.';
            return;
        }
        stopping = false;
        setBusy(true);
        let complete = 0;
        let failed = 0;
        try {
            for (const card of selected) {
                if (stopping) break;
                card.status.textContent = 'Generating…';
                try {
                    preview(card, await api('generate', { id: card.item.id, token: state.token }));
                    card.status.textContent = 'Suggestion ready for review.';
                    complete++;
                } catch (error) {
                    card.status.textContent = error.message;
                    failed++;
                    // Stop on errors to avoid repeating quota/auth failures across the queue.
                    break;
                }
                progress.textContent = `${complete} suggestions ready of ${selected.length} selected. Nothing is applied automatically.`;
            }
            progress.textContent = `${complete} suggestions ready; ${failed} errors. ${stopping || failed ? 'Queue stopped.' : 'Generation complete.'} Review and apply each suggestion.`;
        } finally { setBusy(false); }
    });

    applyAll.addEventListener('click', async () => {
        if (busy || !state || state.phase !== 'done') return;
        const pending = [...cards.values()].filter(card => card.applyReady);
        if (!pending.length) return;
        stopping = false;
        setBusy(true);
        let complete = 0;
        let failed = 0;
        try {
            for (const card of pending) {
                if (stopping) break;
                card.status.textContent = 'Applying…';
                try {
                    await applyCard(card);
                    complete++;
                } catch (error) {
                    card.status.textContent = error.message;
                    failed++;
                    break;
                }
                progress.textContent = `${complete} of ${pending.length} suggestions applied. Undo is saved for each image.`;
            }
            progress.textContent = `${complete} suggestions applied; ${failed} errors. ${stopping || failed ? 'Queue stopped; unapplied suggestions remain ready.' : 'Application complete.'} Captions and alt text were unchanged.`;
            await loadHistory();
        } finally { setBusy(false); }
    });

    async function loadHistory(append = false) {
        const area = $('cmm-history');
        try {
            if (!append) shownHistory.clear();
            const items = await api('history', { exclude: [...shownHistory] });
            if (!append) area.replaceChildren();
            if (!items.length && !shownHistory.size) area.append(node('p', 'No applied changes yet.'));
            historyMore.hidden = items.length < 50;
            for (const item of items) {
                shownHistory.add(item.id);
                const row = node('p');
                const button = node('button', 'Undo', 'button');
                button.type = 'button';
                button.disabled = busy;
                const status = node('span');
                status.setAttribute('role', 'status');
                button.addEventListener('click', () => operation({ status }, async () => {
                    const response = await api('undo', { id: item.id });
                    status.textContent = ' ' + response.message;
                    button.dataset.unavailable = 'true';
                    const card = cards.get(item.id);
                    if (card) markUndone(card, response.message);
                }));
                row.append(link(item.title || `Image #${item.id}`, item.edit), document.createTextNode(' '), button, status);
                area.append(row);
            }
        } catch (error) { area.textContent = error.message; }
    }
    historyMore.addEventListener('click', async () => {
        if (busy) return;
        setBusy(true);
        try { await loadHistory(true); }
        finally { setBusy(false); }
    });
    loadHistory();
})();
