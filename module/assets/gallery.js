(() => {
    'use strict';

    const root = document.getElementById('ig-gallery');
    if (!root) return;

    const base = root.dataset.base.replace(/\/$/, '');
    const actor = JSON.parse(root.dataset.actor);
    const pageSize = 60;
    const fileTypes = new Set(['image/jpeg', 'image/png', 'image/webp']);
    const videoTypes = new Set(['video/mp4', 'video/webm']);
    const providers = { youtube: 'YouTube', vimeo: 'Vimeo', twitch: 'Twitch', medal: 'Medal', streamable: 'Streamable' };
    const providerDomains = { youtube: ['youtube.com', 'youtu.be', 'youtube-nocookie.com'], vimeo: ['vimeo.com'],
        twitch: ['twitch.tv'], medal: ['medal.tv'], streamable: ['streamable.com'] };
    const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });
    const deadlineFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    const statusLabels = { published: 'Public', pending: 'Pending review', member: 'Members', rejected: 'Rejected' };
    const sections = {
        explore: ['Explore', 'grid'],
        albums: ['Albums', 'album'],
        mine: ['My Contributions', 'user'],
        review: ['Review Queue', 'review'],
        upload: ['Upload', 'upload'],
        recovery: ['Recycle Bin', 'trash'],
    };
    const icons = {
        grid: 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
        user: 'M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0z M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2',
        review: 'M8 5H4v16h16V5h-4 M8 3h8v4H8z M8 14l3 3 5-6',
        upload: 'M12 16V3m-5 5 5-5 5 5 M4 16v5h16v-5',
        settings: 'M4 6h16 M4 12h16 M4 18h16 M8 3v6 M15 9v6 M10 15v6',
        search: 'M16 10a6 6 0 1 1-12 0 6 6 0 0 1 12 0z M14.5 14.5 21 21',
        image: 'M3 4h18v16H3z M3 16l5-5 4 4 3-3 6 6 M17 8h.01',
        video: 'M3 5h12v14H3z M15 10l6-4v12l-6-4',
        play: 'M8 5v14l12-7z',
        album: 'M3 7h7l2 2h9v11H3z M3 7V5h7l2 2h8v2',
        tag: 'M3 4h8l10 10-7 7L3 10z M7 8h.01',
        category: 'M2 7l10-5 10 5-10 5z M2 12l10 5 10-5 M2 17l10 5 10-5',
        check: 'M5 12l4 4L19 6',
        trash: 'M4 6h16 M9 6V3h6v3 M6 6l1 15h10l1-15 M10 10v7 M14 10v7',
        restore: 'M3 10a9 9 0 1 1 1 7 M3 4v6h6 M12 8v5l3 2',
        unlink: 'M9 15l6-6 M4 14l-1 1a4 4 0 0 0 6 6l3-3 M20 10l1-1a4 4 0 0 0-6-6l-3 3 M4 4l3 3 M17 17l3 3',
        move: 'M3 7h7l2 2h9v10H3z M10 14h8m-3-3 3 3-3 3',
        left: 'm15 5-7 7 7 7', right: 'm9 5 7 7-7 7',
        close: 'm6 6 12 12 M18 6 6 18',
        download: 'M12 3v12m-5-5 5 5 5-5 M4 16v5h16v-5',
        info: 'M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z M12 11v6 M12 7h.01',
        fullscreen: 'M3 9V3h6 M15 3h6v6 M21 15v6h-6 M9 21H3v-6',
        plus: 'M5 12h14 M12 5v14', minus: 'M5 12h14',
    };

    function el(tag, attrs = {}, ...children) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (value !== false && value != null) node.setAttribute(key, value === true ? '' : String(value));
        }
        node.append(...children.filter(child => child != null));
        return node;
    }

    function icon(name) {
        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        const path = document.createElementNS(ns, 'path');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        path.setAttribute('d', icons[name]);
        svg.append(path);
        return svg;
    }

    function button(label, iconName, action, className = '', iconOnly = false) {
        const node = el('button', {
            type: 'button', class: `ig-button ${className}`,
            'aria-label': iconOnly ? label : null, title: iconOnly ? label : null,
        }, iconName ? icon(iconName) : null, iconOnly ? null : label);
        node.addEventListener('click', action);
        return node;
    }

    async function api(path, body, signal) {
        const headers = { Accept: 'application/json' };
        const request = { credentials: 'same-origin', headers, signal };
        if (body !== undefined) {
            headers['X-CSRF-TOKEN'] = root.dataset.csrf;
            request.method = 'POST';
            if (!(body instanceof FormData)) headers['Content-Type'] = 'application/json';
            request.body = body instanceof FormData ? body : JSON.stringify(body);
        }
        const response = await fetch(base + path, request);
        const data = await response.json().catch(() => null);
        if (!response.ok || !data) {
            const error = new Error(data?.error || `Request failed (${response.status}). Please try again.`);
            error.status = response.status;
            throw error;
        }
        return data;
    }

    const itemPath = item => `/items/${encodeURIComponent(item.id)}`;
    const isVideo = item => item.kind === 'video' || item.kind === 'link';
    const mediaName = item => isVideo(item) ? 'video' : 'photo';
    const providerName = item => providers[item.provider] || 'video provider';
    const allowedProviders = actor.video_providers ?? [];
    const approvalHelp = !actor.publish ? 'Public submissions require approval.'
        : actor.independent_approval ? 'Public submissions need another publisher’s approval.' : null;
    const fileUrl = (item, kind, download = false) => {
        const params = new URLSearchParams();
        if (item.album) params.set('album', item.album);
        if (download) params.set('download', '1');
        return base + itemPath(item) + `/${kind}` + (params.size ? `?${params}` : '');
    };
    const titleFor = item => item.title || `Untitled ${mediaName(item)}`;
    const dateFor = item => item.created_at ? dateFormat.format(new Date(item.created_at)) : '';
    const notice = el('div', { class: 'ig-notice', role: 'status', 'aria-live': 'polite', hidden: true });
    const recoveryWarning = el('div', { class: 'ig-recovery-warning', 'aria-live': 'polite', hidden: true });
    const nav = el('nav', { class: 'ig-nav', 'aria-label': 'Media gallery' });
    const content = el('section', { class: 'ig-content', 'aria-label': 'Gallery content' });
    const tabs = new Map();
    const state = { section: 'explore', album: null, offset: 0, query: '', requestId: 0 };
    let uploadView;
    let stopHoverPreview = null;
    let pendingList;

    function notify(message = '', error = false, destination = notice) {
        destination.classList.toggle('ig-error', error);
        destination.textContent = message;
        destination.hidden = !message;
    }

    function permitted(section) {
        return { explore: true, albums: true, mine: actor.member, upload: actor.member, review: actor.member && actor.publish,
            recovery: actor.member }[section];
    }

    function selectSection(section, preserveNotice = false, destination = null) {
        if (!permitted(section)) return;
        pendingList?.abort();
        stopHoverPreview?.();
        state.section = section;
        state.offset = 0;
        state.query = '';
        state.requestId++;
        for (const [key, tab] of tabs) {
            if (key === section) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        }
        if (!preserveNotice) notify();
        if (section === 'albums') showAlbums(destination);
        else if (section === 'upload') showUpload(destination);
        else if (section === 'recovery') showRecovery();
        else showList(destination);
    }

    function sectionHeading(title, description) {
        return el('div', { class: 'ig-section-title' }, el('h2', {}, title), description ? el('p', {}, description) : null);
    }

    function emptyState(glyph, title, description, action) {
        return el('div', { class: 'ig-empty' }, icon(glyph), el('h3', {}, title), el('p', {}, description), action);
    }

    function deadline(value) {
        const date = new Date(value);
        return value && !Number.isNaN(date.valueOf()) ? deadlineFormat.format(date) : '';
    }

    function actionDialog({ title, description, body, submitLabel, danger, submit }) {
        const opener = document.activeElement;
        const dialog = el('dialog', { class: 'ig-action-dialog', 'aria-label': title });
        const status = el('div', { role: 'status', class: 'ig-notice', hidden: true });
        const confirm = el('button', { class: `ig-button ${danger ? 'ig-danger' : 'ig-primary'}`, type: 'submit' }, submitLabel);
        const cancel = button('Cancel', null, () => dialog.close());
        const form = el('form', { class: 'ig-inline-form' }, sectionHeading(title, description), body, status,
            el('div', { class: 'ig-actions' }, cancel, confirm));
        let busy = false;
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy) return;
            busy = true;
            const controls = [...form.querySelectorAll('button, input, select, textarea')].filter(control => !control.disabled);
            controls.forEach(control => { control.disabled = true; });
            notify('', false, status);
            let refresh;
            try {
                refresh = await submit();
            } catch (error) {
                notify(error.message, true, status);
                return;
            } finally {
                busy = false;
                controls.forEach(control => { control.disabled = false; });
            }
            dialog.close();
            try {
                await refresh?.();
            } catch {
                notify('The change was saved. Refresh the gallery to see the latest results.', true);
            }
        });
        dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (opener?.isConnected) opener.focus();
        });
        dialog.append(form);
        const fullscreen = document.fullscreenElement;
        (fullscreen || root).append(dialog);
        dialog.showModal();
        const input = body?.querySelector('input, textarea, select');
        (input || cancel).focus();
    }

    function showList(filter = null) {
        const results = el('div', { class: 'ig-results' });
        const globalSearch = state.section === 'explore' && !filter;
        const searchLabel = globalSearch ? 'Search the gallery' : 'Search media';
        const search = el('input', { type: 'search', placeholder: searchLabel, 'aria-label': searchLabel, maxlength: '200' });
        const form = el('form', { class: 'ig-search', role: 'search' }, icon('search'), search, el('button', { class: 'ig-sr-only', type: 'submit' }, 'Search'));
        const listHeading = filter?.title || { explore: 'Recent media', mine: 'My Contributions', review: 'Review Queue' }[state.section];
        const heading = sectionHeading(listHeading);
        const count = el('span', { class: 'ig-count', role: 'status', 'aria-live': 'polite' });
        content.replaceChildren();
        if (filter) content.append(button('Back to Explore', 'left', () => selectSection('explore'), 'ig-text-button'));
        content.append(el('div', { class: 'ig-toolbar' }, heading, form), count, results);
        let debounce;
        let group = '';
        const groupNames = { albums: 'Albums', tags: 'Tags and categories', images: 'Images', videos: 'Videos', contributors: 'Contributors' };
        const mediaKinds = { images: 'image', videos: 'video' };
        const updateQuery = () => {
            if (!results.isConnected || state.query === search.value.trim()) return;
            state.query = search.value.trim();
            state.offset = 0;
            group = '';
            load();
        };
        search.addEventListener('input', () => {
            clearTimeout(debounce);
            debounce = setTimeout(updateQuery, 240);
        });
        form.addEventListener('submit', event => {
            event.preventDefault();
            clearTimeout(debounce);
            updateQuery();
        });

        function switchGroup(key) {
            group = key;
            state.offset = 0;
            load();
            search.focus();
        }

        function searchGroup(key, entries, total) {
            const label = groupNames[key];
            const header = el('div', { class: 'ig-toolbar' }, el('h3', {}, label));
            if (!group && total > entries.length) header.append(button(`View all ${label.toLowerCase()} (${total})`, 'right', () => switchGroup(key), 'ig-text-button'));
            let grid;
            if (mediaKinds[key]) grid = mediaGrid(entries, label);
            else if (key === 'albums') grid = collectionGrid(entries, 'album', album => selectSection('albums', false, album.id));
            else if (key === 'tags') grid = collectionGrid(entries, 'tag', tag => selectSection('explore', false, { tag: tag.name, title: tag.name }));
            else grid = collectionGrid(entries, 'user', contributor => selectSection('explore', false, { contributor: contributor.id, title: contributor.name }));
            return el('section', { class: 'ig-collection-section', 'aria-label': label }, header, grid);
        }

        async function load() {
            stopHoverPreview?.();
            pendingList?.abort();
            pendingList = new AbortController();
            const { signal } = pendingList;
            const read = path => api(path, undefined, signal);
            const requestId = ++state.requestId;
            const { section, offset, query } = state;
            const grouped = globalSearch && Boolean(query);
            heading.firstElementChild.textContent = grouped ? 'Gallery search' : listHeading;
            const previewSize = 6;
            const params = new URLSearchParams({ scope: section, offset, limit: grouped && !group ? previewSize : pageSize, q: query });
            if (filter?.tag) params.set('tag', filter.tag);
            if (filter?.contributor) params.set('contributor', filter.contributor);
            count.textContent = '';
            results.setAttribute('aria-busy', 'true');
            results.replaceChildren(el('p', { class: 'ig-loading', role: 'status' }, 'Loading media…'));
            try {
                let groups = {};
                let medium;
                if (!grouped) medium = await read(`/items?${params}`);
                else {
                    const keys = group ? [group] : Object.keys(groupNames);
                    const groupedRequests = keys.filter(key => mediaKinds[key]).map(async key => {
                        const typedParams = new URLSearchParams(params);
                        typedParams.set('kind', mediaKinds[key]);
                        return [key, await read(`/items?${typedParams}`)];
                    });
                    const entities = keys.some(key => !mediaKinds[key]) ? read(`/search?${new URLSearchParams({ q: query })}`) : {};
                    const [buckets, entitiesResult] = await Promise.all([Promise.all(groupedRequests), entities]);
                    groups = { ...entitiesResult, ...Object.fromEntries(buckets) };
                }
                if (requestId !== state.requestId) return;
                const items = medium?.items ?? [];
                const total = medium?.total ?? (group ? (groups[group].total ?? groups[group].length) : 0);
                if (offset > 0 && offset >= total) {
                    state.offset = Math.max(0, Math.floor((total - 1) / pageSize) * pageSize);
                    return load();
                }
                results.replaceChildren();
                if (group) results.append(button('All search results', 'left', () => switchGroup(''), 'ig-text-button'));
                if (grouped) {
                    const keys = group ? [group] : Object.keys(groupNames);
                    for (const key of keys) {
                        const entries = mediaKinds[key] ? groups[key].items : groups[key];
                        if (!entries.length) continue;
                        const visible = mediaKinds[key] ? entries : entries.slice(offset, offset + (group ? pageSize : previewSize));
                        results.append(searchGroup(key, visible, mediaKinds[key] ? groups[key].total : entries.length));
                    }
                    if (!results.querySelector('.ig-collection-section')) results.append(emptyState('search', 'No matching results', 'Try a different search.'));
                } else if (items.length) {
                    count.textContent = `${total.toLocaleString()} ${total === 1 ? 'item' : 'items'}`;
                    results.append(mediaGrid(items, listHeading));
                } else {
                    const empty = {
                        explore: ['No media yet', 'Photos and videos will appear here when they are shared with your audience.'],
                        mine: ['No contributions yet', 'Submit a photo or video to see its sharing and review status here.'],
                        review: ['You’re all caught up', 'New public submissions will appear here when they’re ready for review.'],
                    }[section];
                    results.append(query ? emptyState('search', 'No matching media', 'Try a different search.',
                        button('Clear search', null, () => { search.value = ''; updateQuery(); search.focus(); })) :
                        emptyState(section === 'review' ? 'review' : 'image', ...empty,
                            section === 'mine' ? button('Add media', 'upload', () => selectSection('upload'), 'ig-primary') : null));
                }
                if (total > pageSize && (!grouped || group)) {
                    const go = direction => {
                        state.offset += direction * pageSize;
                        load();
                        search.focus({ preventScroll: true });
                        content.scrollIntoView({ block: 'start' });
                    };
                    const prev = button('Previous page', 'left', () => go(-1));
                    const next = button('Next page', 'right', () => go(1));
                    prev.disabled = offset === 0;
                    next.disabled = offset + pageSize >= total;
                    results.append(el('nav', { class: 'ig-pagination', 'aria-label': 'Gallery pages' }, prev,
                        el('span', {}, `${offset + 1}–${Math.min(offset + pageSize, total)} of ${total}`), next));
                }
            } catch (error) {
                if (requestId !== state.requestId) return;
                results.replaceChildren(emptyState('image', 'Couldn’t load media', error.message, button('Try again', null, load)));
            } finally {
                if (requestId === state.requestId) results.removeAttribute('aria-busy');
            }
        }

        results.refresh = load;
        load();
    }

    function refreshList() {
        return content.querySelector('.ig-results')?.refresh();
    }

    function refreshMediaLists() {
        return state.section === 'albums' ? showAlbums(state.album) : refreshList();
    }

    function collectionGrid(entries, glyph, open) {
        return el('ul', { class: 'ig-result-grid' }, ...entries.map(entry => {
            const action = button(entry.name, glyph, () => open(entry), 'ig-result-link');
            const details = el('span', {}, entry.kind ? tagBadge(entry) : el('strong', {}, entry.name),
                el('small', {}, `${entry.count ?? 0} ${entry.count === 1 ? 'item' : 'items'}`));
            action.replaceChildren(details);
            if (!entry.kind) action.prepend(icon(glyph));
            return el('li', {}, action);
        }));
    }

    function selectOption(value, label) {
        return el('option', { value }, label);
    }

    function albumSelect(albums, initial = 'unsorted', useBatch = false) {
        const byId = new Map(albums.map(album => [album.id, album]));
        const label = album => {
            const names = [album.name];
            const seen = new Set([album.id]);
            for (let parent = byId.get(album.parent_id); parent && !seen.has(parent.id); parent = byId.get(parent.parent_id)) {
                seen.add(parent.id);
                names.unshift(parent.name);
            }
            return names.join(' / ');
        };
        const options = albums.filter(album => album.can_contribute && album.id !== 'unsorted')
            .map(album => selectOption(album.id, label(album)));
        const select = el('select', { name: 'album' }, useBatch ? selectOption('', 'Use batch album') : null,
            selectOption('unsorted', 'Unsorted'), ...options);
        if ([...select.options].some(option => option.value === initial)) select.value = initial;
        return select;
    }

    function grantPicker(title, options, initial = []) {
        const controls = options.map(option => {
            const input = el('input', { type: 'checkbox', value: option.id, checked: initial.includes(option.id) });
            return { input, label: el('label', { class: 'ig-role' }, input, option.name) };
        });
        const node = el('fieldset', { class: 'ig-role-group ig-grants' }, el('legend', {}, title),
            el('div', { class: 'ig-roles' }, ...controls.map(control => control.label)));
        return { node, values: () => controls.filter(control => control.input.checked).map(control => Number(control.input.value)) };
    }

    async function showAlbums(albumId = null) {
        stopHoverPreview?.();
        state.album = albumId;
        const requestId = ++state.requestId;
        const view = el('div', {}, el('p', { class: 'ig-loading', role: 'status' }, 'Loading albums…'));
        content.replaceChildren(sectionHeading('Albums'), view);
        try {
            const { albums } = await api('/albums');
            if (requestId !== state.requestId) return;
            const byId = new Map(albums.map(album => [album.id, album]));
            const current = byId.get(albumId);
            if (albumId && !current) {
                view.replaceChildren(emptyState('album', 'Album unavailable', 'This album is no longer available to you.',
                    button('All albums', 'left', () => showAlbums())));
                return;
            }
            const children = current ? albums.filter(album => album.parent_id === current.id) :
                albums.filter(album => !byId.has(album.parent_id));
            const editor = el('div', {});
            const actions = el('div', { class: 'ig-actions' });
            const startEditor = (album, parent) => showAlbumEditor(editor, album, parent,
                saved => showAlbums(saved.id));
            if (current) {
                const breadcrumbs = el('nav', { class: 'ig-breadcrumbs', 'aria-label': 'Album location' },
                    button('Albums', null, () => showAlbums(), 'ig-text-button'));
                const ancestors = [];
                const seen = new Set([current.id]);
                for (let parent = byId.get(current.parent_id); parent && !seen.has(parent.id); parent = byId.get(parent.parent_id)) {
                    seen.add(parent.id);
                    ancestors.unshift(parent);
                }
                for (const ancestor of ancestors) breadcrumbs.append(icon('right'), button(ancestor.name, null, () => showAlbums(ancestor.id), 'ig-text-button'));
                breadcrumbs.append(icon('right'), el('span', { 'aria-current': 'page' }, current.name));
                if (current.can_contribute) actions.append(button('Add media', 'upload', () => selectSection('upload', false, current.id), 'ig-primary'));
                if (actor.create_subalbum && current.id !== 'unsorted') actions.append(button('New sub-album', 'plus', () => startEditor(null, current)));
                if (current.can_manage && current.id !== 'unsorted') actions.append(button('Edit album', 'settings', () => startEditor(current, null)));
                if (current.can_move && (current.parent_id || albumDestinations(current, albums).some(album => album.id !== current.parent_id))) {
                    actions.append(button('Move album', 'move', () => showAlbumLifecycle(editor, current, albums, 'move')));
                }
                const deletionModes = albumDeletionModes(current, albums);
                if (deletionModes.recycle || deletionModes.relocate) {
                    actions.append(button('Delete album', 'trash', () => showAlbumLifecycle(editor, current, albums, 'recycle', deletionModes), 'ig-danger'));
                }
                const share = new URL(base, window.location.href);
                share.searchParams.set('album', current.id);
                if (navigator.clipboard?.writeText) {
                    actions.append(button('Copy album link', null, async () => {
                        try {
                            await navigator.clipboard.writeText(share.href);
                            notify('Album link copied.');
                        } catch {
                            const link = el('a', { class: 'ig-button', href: share.href }, 'Share album link');
                            actions.lastElementChild.replaceWith(link);
                            link.focus();
                        }
                    }));
                } else actions.append(el('a', { class: 'ig-button', href: share.href }, 'Share album link'));
                const details = el('div', { class: 'ig-album-detail' }, sectionHeading(current.name, current.description),
                    el('p', { class: 'ig-help' }, current.visibility === 'public' ? 'Public album' : 'Member album'));
                content.replaceChildren(breadcrumbs, el('div', { class: 'ig-toolbar' }, details, actions), editor, view);
            } else {
                if (actor.create_album) actions.append(button('New album', 'plus', () => startEditor(null, null), 'ig-primary'));
                content.replaceChildren(el('div', { class: 'ig-toolbar' }, sectionHeading('Albums'), actions), editor, view);
            }
            view.replaceChildren();
            if (children.length) view.append(el('section', { class: 'ig-collection-section' },
                current ? el('h3', {}, 'Sub-albums') : null, collectionGrid(children, 'album', album => showAlbums(album.id))));
            if (current) {
                const media = el('div', { class: 'ig-results' });
                view.append(el('section', { class: 'ig-collection-section' }, el('h3', {}, 'Media'), media));
                async function loadMedia(offset = 0) {
                    stopHoverPreview?.();
                    media.replaceChildren(el('p', { class: 'ig-loading', role: 'status' }, 'Loading media…'));
                    try {
                        const { items, total } = await api(`/items?${new URLSearchParams({ scope: 'explore', album: current.id, offset, limit: pageSize })}`);
                        if (!media.isConnected) return;
                        if (offset > 0 && offset >= total) return loadMedia(Math.max(0, offset - pageSize));
                        media.replaceChildren(items.length ? mediaGrid(items, `Media in ${current.name}`) :
                            emptyState('image', 'No media in this album', 'Photos and videos shared with your audience will appear here.'));
                        if (total > pageSize) {
                            const prev = button('Previous page', 'left', () => loadMedia(offset - pageSize));
                            const next = button('Next page', 'right', () => loadMedia(offset + pageSize));
                            prev.disabled = offset === 0;
                            next.disabled = offset + pageSize >= total;
                            media.append(el('nav', { class: 'ig-pagination', 'aria-label': 'Album pages' }, prev,
                                el('span', {}, `${offset + 1}–${Math.min(offset + pageSize, total)} of ${total}`), next));
                        }
                        media.refresh = () => loadMedia(offset);
                    } catch (error) {
                        if (media.isConnected) media.replaceChildren(emptyState('image', 'Couldn’t load album media', error.message,
                            button('Try again', null, () => loadMedia(offset))));
                    }
                }
                await loadMedia();
            } else if (!children.length) view.append(emptyState('album', 'No albums yet', 'Albums will appear here when they are visible to you.'));
        } catch (error) {
            if (requestId === state.requestId) view.replaceChildren(emptyState('album', 'Couldn’t load albums', error.message,
                button('Try again', null, () => showAlbums(albumId))));
        }
    }

    function albumPath(album) {
        return `/albums/${encodeURIComponent(album.id)}/lifecycle`;
    }

    function albumDestinations(current, albums) {
        const byId = new Map(albums.map(album => [album.id, album]));
        return albums.filter(album => {
            if (!album.can_manage || album.id === 'unsorted') return false;
            const seen = new Set();
            for (let ancestor = album; ancestor && !seen.has(ancestor.id); ancestor = byId.get(ancestor.parent_id)) {
                if (ancestor.id === current.id) return false;
                seen.add(ancestor.id);
            }
            return true;
        });
    }

    function albumDeletionModes(current, albums) {
        if (!current.can_delete) return { recycle: false, relocate: false };
        const children = albums.filter(album => album.parent_id === current.id);
        const descendants = [...children];
        for (const album of descendants) descendants.push(...albums.filter(child => child.parent_id === album.id));
        return { recycle: descendants.every(album => album.can_delete), relocate: Boolean(children.length) && children.every(album => album.can_move) };
    }

    function showAlbumLifecycle(editor, album, albums, intent, deletionModes = {}) {
        const moving = intent === 'move';
        const candidates = new Set(albumDestinations(album, albums)
            .filter(candidate => !moving || candidate.id !== album.parent_id).map(candidate => candidate.id));
        const destination = albumSelect(albums.map(candidate => ({ ...candidate, can_contribute: candidates.has(candidate.id) })));
        destination.querySelector('option[value="unsorted"]').remove();
        if (!moving || album.parent_id) destination.prepend(selectOption('root', 'Top level'));
        destination.prepend(selectOption('', 'Choose a destination'));
        destination.required = true;
        destination.value = '';
        const inherit = el('input', { type: 'checkbox' });
        const inheritLabel = el('label', { class: 'ig-role' }, inherit, 'Use destination permissions where settings currently inherit');
        const hierarchy = el('input', { type: 'radio', name: 'album-removal', value: 'recycle', checked: deletionModes.recycle });
        const relocate = el('input', { type: 'radio', name: 'album-removal', value: 'relocate', checked: !deletionModes.recycle && deletionModes.relocate });
        const scope = deletionModes.recycle && deletionModes.relocate ? el('fieldset', { class: 'ig-role-group ig-lifecycle-scope' },
            el('legend', {}, 'What should happen to the sub-albums?'),
            el('label', { class: 'ig-role' }, hierarchy, 'Recycle this album and all its sub-albums'),
            el('label', { class: 'ig-role' }, relocate, 'Relocate the sub-albums and recycle this album only')) : null;
        const destinationField = field('Destination', destination, 'Current permissions are preserved by default.');
        const status = el('div', { role: 'status', class: 'ig-notice', hidden: true });
        const impact = el('div', { class: 'ig-lifecycle-preview', 'aria-live': 'polite', hidden: true });
        const preview = el('button', { type: 'submit', class: 'ig-button' }, 'Preview changes');
        const confirm = button('', moving ? 'move' : 'trash', apply, moving ? 'ig-primary' : 'ig-danger');
        confirm.hidden = true;
        const cancel = button('Cancel', null, () => editor.replaceChildren());
        const form = el('form', { class: 'ig-form-panel ig-inline-form ig-album-form' },
            sectionHeading(moving ? `Move ${album.name}` : `Delete ${album.name}`,
                moving ? 'Preview how the move will affect this album and its sub-albums.' :
                    'Deleted albums enter the Recycle Bin. At expiry, media without another album moves to Unsorted with its previous visibility. Previously public media can become publicly accessible again.'),
            scope, destinationField, inheritLabel, impact, status, el('div', { class: 'ig-actions' }, cancel, preview, confirm));
        let currentPreview = null;
        let busy = false;

        function syncForm() {
            const needsDestination = moving || relocate.checked;
            destinationField.hidden = !needsDestination;
            destination.disabled = busy || !needsDestination;
            inheritLabel.hidden = !needsDestination || !destination.value || destination.value === 'root';
            inherit.disabled = busy || inheritLabel.hidden;
            hierarchy.disabled = relocate.disabled = cancel.disabled = preview.disabled = confirm.disabled = busy;
        }

        function clearPreview() {
            currentPreview = null;
            impact.hidden = true;
            confirm.hidden = true;
        }

        function changes() {
            clearPreview();
            notify('', false, status);
            syncForm();
        }

        form.addEventListener('change', changes);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (busy) return;
            const operation = moving ? 'move' : relocate.checked ? 'relocate' : 'recycle';
            const payload = { operation, destination: destination.disabled || destination.value === 'root' ? null : destination.value,
                inherit: !inherit.disabled && inherit.checked };
            clearPreview();
            busy = true;
            syncForm();
            notify('Checking the affected albums and permissions…', false, status);
            try {
                const result = await api(albumPath(album), { action: 'preview', ...payload });
                if (!form.isConnected) return;
                const count = (value, singular, plural) => `${value} ${value === 1 ? singular : plural}`;
                impact.replaceChildren(el('h4', {}, 'Affected by this change'),
                    el('div', { class: 'ig-lifecycle-counts' },
                        el('span', {}, count(result.albums, 'album', 'albums')), el('span', {}, count(result.photos, 'distinct item', 'distinct items')),
                        el('span', {}, `${count(result.managers, 'manager grant', 'manager grants')} (people and roles)`)),
                    result.changes.length ? el('ul', {}, ...result.changes.map(change => el('li', {}, change))) : el('p', {}, 'No access changes reported.'));
                currentPreview = { ...payload, token: result.token };
                impact.hidden = false;
                confirm.replaceChildren(icon(moving ? 'move' : 'trash'), moving ? 'Confirm move' : 'Confirm deletion');
                confirm.hidden = false;
                notify('', false, status);
            } catch (error) {
                notify(error.message, true, status);
            } finally {
                busy = false;
                syncForm();
                if (!confirm.hidden && form.isConnected) confirm.focus();
            }
        });

        async function apply() {
            if (busy || !currentPreview) return;
            busy = true;
            syncForm();
            try {
                await api(albumPath(album), { action: 'apply', ...currentPreview });
                if (!form.isConnected) return;
                notify(moving ? 'Album moved.' : 'Album moved to the Recycle Bin.');
                await showAlbums(moving ? album.id : album.parent_id);
                refreshRecoveryWarnings();
            } catch (error) {
                clearPreview();
                notify(error.message, true, status);
            } finally {
                busy = false;
                syncForm();
            }
        }

        editor.replaceChildren(form);
        syncForm();
        (moving || relocate.checked ? destination : scope ? hierarchy : preview).focus();
    }

    async function showAlbumEditor(editor, album, parent, onSaved) {
        const loading = el('p', { class: 'ig-loading', role: 'status' }, 'Loading access options…');
        editor.replaceChildren(loading);
        try {
            const { roles, users } = await api('/directory');
            if (!loading.isConnected) return;
            const name = el('input', { required: true, maxlength: '120' });
            const description = el('textarea', { rows: '3', maxlength: '2000' });
            const visibility = visibilitySelect(album?.visibility || 'member');
            if (!actor.publish && !album) visibility.querySelector('option[value="public"]').disabled = true;
            const preserved = album?.preserved_manager_contribution;
            const contribution = el('select', {},
                (parent || album?.parent_id) ? selectOption('inherit', 'Inherit from parent album') : null,
                selectOption('members', 'All members'), selectOption('selected', 'Selected roles and people'),
                selectOption('managers', preserved ? 'Preserved manager grants' : 'Album managers only'),
                preserved ? selectOption('current-managers', 'Use current album managers') : null);
            name.value = album?.name || '';
            description.value = album?.description || '';
            contribution.value = album?.contribution || (parent ? 'inherit' : 'members');
            const contributorRoles = grantPicker('Contributor roles', roles, album?.contributor_roles);
            const contributorUsers = grantPicker('Individual contributors', users, album?.contributor_users);
            const managerRoles = actor.admin ? grantPicker('Manager roles', roles, album?.manager_roles) : null;
            const managerUsers = actor.admin ? grantPicker('Individual managers', users, album?.manager_users) : null;
            const contributors = el('div', { class: 'ig-settings-grid', hidden: contribution.value !== 'selected' },
                contributorRoles.node, contributorUsers.node);
            function grantNames(ids, directory, kind) {
                return ids.map(id => directory.find(entry => entry.id === id)?.name || `Unavailable ${kind} #${id}`).join(', ') || 'None';
            }
            const preservedGrants = preserved ? el('div', { class: 'ig-inline-form ig-help', hidden: contribution.value !== 'managers' },
                el('p', {}, 'Moving this album preserved the former parent’s manager grants for contributions. Choose “Use current album managers” to replace them with this album’s manager grants.'),
                el('p', {}, el('strong', {}, 'Roles'), ` · ${grantNames(preserved.roles, roles, 'role')}`),
                el('p', {}, el('strong', {}, 'People'), ` · ${grantNames(preserved.users, users, 'user')}`)) : null;
            contribution.addEventListener('change', () => {
                contributors.hidden = contribution.value !== 'selected';
                if (preservedGrants) preservedGrants.hidden = contribution.value !== 'managers';
            });
            const managers = actor.admin ? el('div', { class: 'ig-settings-grid' }, managerRoles.node, managerUsers.node) : null;
            const error = el('p', { class: 'ig-notice', role: 'status', hidden: true });
            const submit = el('button', { class: 'ig-button ig-primary', type: 'submit' }, album ? 'Save album' : 'Create album');
            const cancel = button('Cancel', null, () => editor.replaceChildren());
            const form = el('form', { class: 'ig-album-form ig-form-panel ig-inline-form' },
                el('h3', {}, album ? 'Edit album' : parent ? `New sub-album in ${parent.name}` : 'New album'),
                field('Name', name), field('Description (optional)', description), album ? null : field('Album visibility', visibility),
                field('Who can contribute', contribution), preservedGrants, contributors, managers,
                el('div', { class: 'ig-actions' }, submit, cancel), error);
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const resetManagerContribution = contribution.value === 'current-managers';
                const payload = { name: name.value.trim(), description: description.value.trim(),
                    contribution: resetManagerContribution ? 'managers' : contribution.value,
                    contributor_roles: contributorRoles.values(), contributor_users: contributorUsers.values() };
                if (resetManagerContribution) payload.reset_manager_contribution = true;
                if (actor.admin) Object.assign(payload, { manager_roles: managerRoles.values(), manager_users: managerUsers.values() });
                if (!album) Object.assign(payload, { parent_id: parent?.id ?? null, visibility: visibility.value });
                const controls = [...form.querySelectorAll('input, select, textarea, button')];
                controls.forEach(control => { control.disabled = true; });
                notify('', false, error);
                try {
                    const { album: saved } = await api(album ? `/albums/${encodeURIComponent(album.id)}` : '/albums', payload);
                    if (form.isConnected) onSaved(saved);
                } catch (exception) {
                    notify(exception.message, true, error);
                } finally {
                    controls.forEach(control => { control.disabled = false; });
                }
            });
            editor.replaceChildren(form);
            name.focus();
        } catch (error) {
            if (loading.isConnected) editor.replaceChildren(el('p', { class: 'ig-notice ig-error', role: 'status' }, error.message));
        }
    }

    function mediaGrid(items, label) {
        return el('ul', { class: 'ig-grid', 'aria-label': label },
            ...items.map((item, index) => mediaCard(item, index, items)));
    }

    function httpsUrl(value) {
        try {
            const url = new URL(value);
            return url.protocol === 'https:' && !url.username && !url.password ? url : null;
        } catch {
            return null;
        }
    }

    function thumbnail(item, loading = 'lazy') {
        const frame = el('span', { class: 'ig-thumbnail' });
        const youtubeThumb = actor.external_thumbnails && (!item.provider || item.provider === 'youtube') && allowedProviders.includes('youtube')
            ? httpsUrl(item.thumbnail_url) : null;
        const src = item.kind !== 'link' ? fileUrl(item, 'thumb') :
            ['i.ytimg.com', 'img.youtube.com'].includes(youtubeThumb?.host) ? youtubeThumb.href : null;
        const placeholder = () => el('span', { class: 'ig-media-placeholder' }, icon(isVideo(item) ? 'video' : 'image'));
        if (src) {
            const image = el('img', { alt: '', src, loading, decoding: 'async', referrerpolicy: item.kind === 'link' ? 'no-referrer' : null });
            frame.append(image);
            image.addEventListener('error', () => image.replaceWith(placeholder()));
        } else frame.append(placeholder());
        return frame;
    }

    function releaseVideo(video) {
        video.pause();
        video.removeAttribute('src');
        video.load();
    }

    function mediaCard(item, index, items) {
        const frame = thumbnail(item, index < 6 ? 'eager' : 'lazy');
        if (isVideo(item)) frame.append(el('span', { class: 'ig-media-badge' }, icon('play'), item.kind === 'link' ? providerName(item) : 'Video'));
        const card = el('button', { class: 'ig-card', type: 'button' }, frame,
            el('span', { class: 'ig-card-body' },
                el('span', { class: 'ig-card-title' }, titleFor(item)),
                (state.section === 'mine' || state.section === 'review') && item.album_name ? el('span', { class: 'ig-help' }, item.album_name) : null,
                el('span', { class: 'ig-card-meta' }, el('span', { class: 'ig-card-author' }, item.author || 'Unknown contributor'),
                    el('span', { class: `ig-status ig-status-${item.status}` }, statusLabels[item.status] || item.visibility)),
            ));
        if (item.kind === 'video' && item.has_preview) {
            frame.addEventListener('pointerenter', event => {
                if (event.pointerType !== 'mouse' || !window.matchMedia('(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)').matches) return;
                stopHoverPreview?.();
                const video = el('video', { class: 'ig-hover-preview', muted: true, playsinline: true, loop: true,
                    tabindex: -1, 'aria-hidden': 'true' });
                video.muted = true;
                const stop = () => {
                    if (stopHoverPreview !== stop) return;
                    stopHoverPreview = null;
                    frame.removeEventListener('pointerleave', stop);
                    releaseVideo(video);
                    video.remove();
                };
                stopHoverPreview = stop;
                frame.addEventListener('pointerleave', stop, { once: true });
                video.addEventListener('playing', () => video.classList.add('ig-preview-playing'), { once: true });
                video.addEventListener('error', stop, { once: true });
                frame.append(video);
                video.src = fileUrl(item, 'preview');
                video.play().catch(stop);
            });
        }
        card.addEventListener('click', () => {
            stopHoverPreview?.();
            openViewer(index, card, items);
        });
        return el('li', {}, card);
    }

    function mediaLifecycle(item, action, onDone) {
        const retention = actor.retention_days ?? 10;
        const kind = mediaName(item);
        const label = isVideo(item) ? 'Video' : 'Photo';
        const labels = {
            recycle: [`Delete ${kind}`, 'Move to Recycle Bin', `This moves the ${kind} out of the gallery and all of its albums. You can restore it from the Recycle Bin for ${retention === 1 ? '1 day' : `${retention} days`}.`, `${label} moved to the Recycle Bin.`],
            request: [`Request ${kind} removal`, 'Send removal request', `A media manager will review your request. The ${kind} stays visible to its current audience while the request is pending.`, 'Removal request sent.'],
            approve: ['Approve removal request', 'Approve and recycle', `The ${kind} will move to the Recycle Bin and disappear from all albums until restored.`, `Removal approved. ${label} moved to the Recycle Bin.`],
            deny: ['Decline removal request', 'Decline request', `The ${kind} will stay available to its current audience.`, 'Removal request declined.'],
            restore: [`Restore ${kind}`, `Restore ${kind}`, item.will_publish ? `Restoring this ${kind} will make it publicly visible again.` : `The ${kind} returns to its previous album placements and sharing settings.`, `${label} restored.`],
            unlink: [`Remove ${kind} from album`, 'Remove album reference', `The ${kind} stays in its other albums. If this is its only album, it moves to Unsorted and keeps its audience.`, `${label} removed from the album.`],
        };
        const [title, submitLabel, description, success] = labels[action];
        const reason = action === 'request' ? el('textarea', { rows: '3', maxlength: 2000 }) : null;
        const body = el('div', { class: 'ig-inline-form' }, el('p', {}, el('strong', {}, titleFor(item))),
            action === 'unlink' && item.album_name ? el('p', { class: 'ig-help' }, item.album_name) : null,
            action === 'recycle' && item.delete_until && !actor.manager && !actor.admin ?
                el('p', { class: 'ig-lifecycle-deadline' }, `You can delete this ${kind} until ${deadline(item.delete_until)}.`) : null,
            reason ? field('Reason (optional)', reason) : null);
        actionDialog({ title, description, body, submitLabel,
            danger: ['recycle', 'approve', 'unlink'].includes(action), submit: async () => {
                await api(itemPath(item) + '/lifecycle', { action, album: action === 'unlink' ? item.album : undefined, reason: reason?.value.trim() });
                return async () => {
                    notify(success);
                    await onDone?.();
                };
            } });
    }

    function renderRecoveryWarnings(recovery) {
        const count = (recovery.warnings?.length || 0) + (recovery.photos?.filter(photo => photo.warning).length || 0);
        recoveryWarning.replaceChildren();
        recoveryWarning.hidden = !count;
        if (count) recoveryWarning.append(icon('restore'), el('span', {}, count === 1 ?
            'One item in the Recycle Bin is approaching its recovery deadline.' : `${count} items in the Recycle Bin are approaching their recovery deadlines.`),
        button('Open Recycle Bin', null, () => selectSection('recovery'), 'ig-text-button'));
    }

    async function refreshRecoveryWarnings() {
        if (!actor.member) return;
        try {
            renderRecoveryWarnings(await api('/recovery'));
        } catch {
            recoveryWarning.hidden = true;
        }
    }

    async function showRecovery() {
        const requestId = ++state.requestId;
        const view = el('div', {}, el('p', { class: 'ig-loading', role: 'status' }, 'Loading the Recycle Bin…'));
        content.replaceChildren(sectionHeading('Recycle Bin', 'Restore media and albums before their recovery deadlines.'), view);
        try {
            const data = await api('/recovery');
            if (requestId !== state.requestId) return;
            renderRecoveryWarnings(data);
            view.replaceChildren();
            function group(title, rows, empty) {
                view.append(el('section', { class: 'ig-collection-section', 'aria-label': title }, el('h3', {}, title),
                    rows.length ? el('ul', { class: 'ig-lifecycle-list' }, ...rows) : el('p', { class: 'ig-help' }, empty)));
            }
            const metadata = (entry, visibility = false) => [
                entry.author ? el('p', {}, entry.author) : null,
                visibility && entry.visibility ? el('p', {}, entry.will_publish || entry.visibility === 'public' ? 'Public when restored' : 'No active public placement') : null,
                entry.deleted_at ? el('p', {}, `Recycled ${deadline(entry.deleted_at)}`) : null,
                entry.expires_at ? el('span', { class: 'ig-lifecycle-deadline' }, `${entry.warning ? 'Expiring soon · ' : ''}Restore by ${deadline(entry.expires_at)}`) : null,
            ];
            if (actor.admin || actor.manager) {
                group('Removal requests', (data.requests || []).map(item => {
                    const thumb = thumbnail(item);
                    thumb.classList.add('ig-recovery-thumb');
                    return el('li', { class: 'ig-lifecycle-row' }, el('div', { class: 'ig-recovery-entry' }, thumb,
                        el('div', {}, el('h4', {}, titleFor(item)), el('p', {}, item.author || 'Unknown contributor'),
                            el('p', {}, `Requested ${deadline(item.requested_at)}`),
                            item.reason ? el('p', { class: 'ig-lifecycle-note' }, item.reason) : null)),
                    el('div', { class: 'ig-actions' }, button('Approve removal', 'trash', () => mediaLifecycle(item, 'approve', showRecovery), 'ig-danger'),
                        button('Decline request', null, () => mediaLifecycle(item, 'deny', showRecovery))));
                }), 'There are no pending removal requests.');
            }
            group('Media', (data.photos || []).map(item => el('li', { class: 'ig-lifecycle-row' },
                el('div', {}, el('h4', {}, titleFor(item)), ...metadata(item, true)),
                item.can_restore ? button(`Restore ${mediaName(item)}`, 'restore', () => mediaLifecycle(item, 'restore', showRecovery), 'ig-primary') : null)),
            'There is no recycled media available to you.');
            if (data.albums?.length || actor.admin || actor.delete_album) {
                group('Albums', (data.albums || []).map(album => {
                    const action = el('div', { class: 'ig-actions' });
                    if (album.can_restore) action.append(button('Restore album', 'restore', () => recoverAlbum(album, 'restore'), 'ig-primary'));
                    if (album.can_purge) action.append(button('Permanently remove album', 'trash', () => recoverAlbum(album, 'purge'), 'ig-danger'));
                    const contents = album.contents?.length ? el('details', { class: 'ig-recovery-contents' },
                        el('summary', {}, `View media references (${album.contents.length})`),
                        el('ul', { class: 'ig-lifecycle-list' }, ...album.contents.map(item => {
                            const thumb = item.previewable ? thumbnail(item) : null;
                            thumb?.classList.add('ig-recovery-thumb');
                            return el('li', { class: 'ig-recovery-entry' }, thumb,
                                el('div', {}, el('strong', {}, titleFor(item)), el('p', {}, item.author || 'Unknown contributor')));
                        }))) : null;
                    return el('li', { class: 'ig-lifecycle-row ig-recovery-album' },
                        el('div', {}, el('h4', {}, album.name),
                            el('p', {}, `${album.albums} ${album.albums === 1 ? 'album' : 'albums'} · ${album.photos} ${album.photos === 1 ? 'item' : 'items'}`),
                            ...metadata(album)), action, contents);
                }), 'There are no recycled albums available to you.');
            }
        } catch (error) {
            if (requestId === state.requestId) view.replaceChildren(emptyState('trash', 'Couldn’t load the Recycle Bin', error.message,
                button('Try again', null, showRecovery)));
        }
    }

    function recoverAlbum(album, action) {
        const purge = action === 'purge';
        actionDialog({ title: purge ? 'Permanently remove album' : 'Restore album',
            description: purge ? 'This permanently removes the album and its references. Media without another album moves to Unsorted with its previous visibility, including public access for previously public media.' :
                'Restore this album, its recovered sub-albums and their media references with the saved permissions.',
            body: el('div', {}, el('p', {}, el('strong', {}, album.name)),
                el('p', { class: 'ig-help' }, `${album.albums} ${album.albums === 1 ? 'album' : 'albums'} · ${album.photos} ${album.photos === 1 ? 'item' : 'items'}`)),
            submitLabel: purge ? 'Permanently remove album' : 'Restore album', danger: purge,
            submit: async () => {
                await api(albumPath(album), { action });
                return async () => {
                    notify(purge ? 'Album permanently removed.' : 'Album restored.');
                    await showRecovery();
                };
            } });
    }

    function visibilitySelect(value = '', useBatch = false, inherit = false) {
        const select = el('select', { required: !useBatch, name: 'visibility' },
            el('option', { value: '', disabled: !useBatch }, useBatch ? 'Use batch visibility' : 'Choose visibility'),
            el('option', { value: 'member' }, 'Member'),
            el('option', { value: 'public' }, 'Public'),
            inherit ? selectOption('inherit', 'Use album visibility') : null,
        );
        select.value = value;
        return select;
    }

    function field(label, input, description) {
        return el('label', { class: 'ig-field' }, el('span', {}, label), input,
            description ? el('small', {}, description) : null);
    }

    const tagNames = { community: 'Community tag', admin: 'Admin tag', category: 'Official category' };
    const tagColors = ['grey', 'red', 'orange', 'amber', 'lime', 'green', 'teal', 'cyan', 'blue', 'indigo', 'violet', 'rose'];
    const tagDefaults = { community: 'grey', admin: 'orange', category: 'green' };

    function tagColor(kind, color) {
        return tagColors.includes(color) ? color : tagDefaults[kind];
    }

    function tagBadge(tag, action = null, kindOnly = false) {
        const known = Object.hasOwn(tagNames, tag.kind);
        const kind = known ? tag.kind : 'community';
        const css = `ig-tag ig-tag-${kind} ig-color-${tagColor(kind, tag.color)}`;
        const badge = action ? button('', null, action, css) : el('span', { class: css });
        badge.append(icon(kind === 'category' ? 'category' : 'tag'));
        if (!kindOnly) badge.append(el('span', { class: 'ig-tag-name' }, tag.name));
        badge.append(el('span', { class: 'ig-tag-kind' }, known ? tagNames[kind] : 'Tag'));
        return badge;
    }

    function tagEditor(initial = []) {
        let selected = initial.slice();
        let requestId = 0;
        let debounce;
        let suggestionsByName = new Map();
        const chips = el('ul', { class: 'ig-taxonomy', 'aria-label': 'Selected tags and categories' });
        const results = el('ul', { class: 'ig-tag-suggestions', 'aria-label': 'Suggested tags and categories', hidden: true });
        const input = el('input', { type: 'text', maxlength: '100', autocomplete: 'off' });
        const addButton = button('Add tag', 'plus', () => add({ name: input.value.trim() }));
        const node = el('div', { class: 'ig-tag-input' }, field('Tags and categories', input),
            el('div', { class: 'ig-actions' }, addButton), chips, results);
        const isSelected = name => selected.some(tag => tag.name.toLowerCase() === name.toLowerCase());

        function render() {
            chips.replaceChildren(...selected.map((tag, index) => {
                const remove = tag.can_assign === false ? null : button(`Remove ${tag.name}`, 'close', () => {
                    selected.splice(index, 1);
                    render();
                    input.focus();
                }, 'ig-tag-remove', true);
                return el('li', {}, tagBadge(tag), remove);
            }));
        }

        function add(tag) {
            if (!tag.name) return;
            if (!isSelected(tag.name)) selected.push(suggestionsByName.get(tag.name.toLowerCase()) ?? tag);
            input.value = '';
            requestId++;
            clearTimeout(debounce);
            results.hidden = true;
            render();
            input.focus();
        }

        async function suggestions() {
            const current = ++requestId;
            try {
                const { tags } = await api(`/tags?${new URLSearchParams({ q: input.value.trim() })}`);
                if (current !== requestId || !node.isConnected) return;
                suggestionsByName = new Map(tags.filter(tag => tag.can_assign).map(tag => [tag.name.toLowerCase(), tag]));
                const options = tags.filter(tag => tag.can_assign && !isSelected(tag.name)).slice(0, 10);
                results.replaceChildren(...options.map(tag => el('li', {}, tagBadge(tag, () => add(tag)))));
                results.hidden = !options.length;
            } catch {
                if (current === requestId) results.hidden = true;
            }
        }
        input.addEventListener('focus', suggestions);
        input.addEventListener('input', () => {
            clearTimeout(debounce);
            requestId++;
            debounce = setTimeout(suggestions, 180);
        });
        input.addEventListener('keydown', event => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            add({ name: input.value.trim() });
        });
        render();
        return { node, values: () => {
            const raw = input.value.trim();
            return [...selected.map(tag => tag.name), ...(raw && !isSelected(raw) ? [raw] : [])];
        } };
    }

    function openViewer(index, opener, collection) {
        const items = collection.slice();
        const dialog = el('dialog', { class: 'ig-viewer', 'aria-labelledby': 'ig-viewer-title' });
        const title = el('h2', { id: 'ig-viewer-title' });
        const counter = el('span', { class: 'ig-viewer-count' });
        const stage = el('div', { class: 'ig-stage', tabindex: -1 });
        const image = el('img', { draggable: 'false' });
        const panel = el('aside', { class: 'ig-info' });
        const download = el('a', { class: 'ig-button' }, icon('download'));
        const info = button('Media information (I)', 'info', toggleInfo, '', true);
        const full = button('Toggle fullscreen (F)', 'fullscreen', toggleFullscreen, '', true);
        const close = button('Close viewer (Escape)', 'close', () => { if (!pending) dialog.close(); }, '', true);
        const prev = button('Previous item', 'left', () => step(-1), 'ig-arrow ig-prev', true);
        const next = button('Next item', 'right', () => step(1), 'ig-arrow ig-next', true);
        const smaller = button('Zoom out', 'minus', () => zoomBy(1 / 1.35), '', true);
        const zoomLevel = button('100%', null, () => resetZoom());
        zoomLevel.setAttribute('aria-label', 'Reset zoom');
        const bigger = button('Zoom in', 'plus', () => zoomBy(1.35), '', true);
        const feedback = el('div', { role: 'status', class: 'ig-notice ig-viewer-notice', hidden: true });
        const albumActions = el('div', { class: 'ig-actions ig-viewer-lifecycle', 'aria-label': 'Album placement', hidden: true });
        const unavailable = el('span', { class: 'ig-image-error', role: 'status', hidden: true }, 'Couldn’t load this photo.');
        const imageBox = el('div', { class: 'ig-image-box' }, image, unavailable);
        const playerHost = el('div', { class: 'ig-player-host', hidden: true });
        const zoomControls = el('div', { class: 'ig-zoom', 'aria-label': 'Zoom controls' }, smaller, zoomLevel, bigger);
        let player = null;
        let zoom = 1;
        let x = 0;
        let y = 0;
        let drag = null;
        let pending = false;
        stage.append(imageBox, playerHost, prev, next, zoomControls);
        panel.id = 'ig-media-information';
        panel.hidden = state.section !== 'review' && !window.matchMedia('(min-width: 800px)').matches;
        info.setAttribute('aria-controls', panel.id);
        info.setAttribute('aria-expanded', String(!panel.hidden));
        full.hidden = typeof dialog.requestFullscreen !== 'function';
        dialog.append(el('div', { class: 'ig-viewer-toolbar' }, el('div', { class: 'ig-viewer-label' }, title, counter),
            el('div', { class: 'ig-viewer-actions' }, download, info, full, close)), albumActions, feedback,
        el('div', { class: 'ig-viewer-body' }, stage, panel));

        function applyZoom() {
            const maxX = Math.max(0, (image.clientWidth * zoom - stage.clientWidth) / 2);
            const maxY = Math.max(0, (image.clientHeight * zoom - stage.clientHeight) / 2);
            x = Math.min(maxX, Math.max(-maxX, x));
            y = Math.min(maxY, Math.max(-maxY, y));
            image.style.transform = `translate(${x}px, ${y}px) scale(${zoom})`;
            image.classList.toggle('ig-zoomed', zoom > 1);
            smaller.disabled = zoom === 1;
            bigger.disabled = zoom === 8;
            zoomLevel.textContent = `${Math.round(zoom * 100)}%`;
        }

        function zoomBy(factor) {
            zoom = Math.max(1, Math.min(8, zoom * factor));
            applyZoom();
        }

        function resetZoom() {
            zoom = 1;
            x = 0;
            y = 0;
            applyZoom();
        }

        function toggleInfo() {
            panel.hidden = !panel.hidden;
            info.setAttribute('aria-expanded', String(!panel.hidden));
            applyZoom();
            if (panel.hidden && panel.contains(document.activeElement)) info.focus();
        }

        async function toggleFullscreen() {
            try {
                if (document.fullscreenElement === dialog) await document.exitFullscreen();
                else await dialog.requestFullscreen();
            } catch {
                notify('Fullscreen is unavailable in this browser.', true, feedback);
            }
        }

        function step(direction) {
            const target = index + direction;
            if (pending || target < 0 || target >= items.length) return;
            index = target;
            renderMedia();
        }

        function clearPlayer() {
            if (player) releaseVideo(player);
            player = null;
            playerHost.replaceChildren();
        }

        function showPlayer(item) {
            if (item.kind === 'video') {
                const video = el('video', { controls: true, playsinline: true, preload: 'metadata',
                    poster: fileUrl(item, 'thumb'), 'aria-label': titleFor(item) });
                player = video;
                video.addEventListener('error', () => {
                    if (player !== video) return;
                    player = null;
                    releaseVideo(video);
                    video.replaceWith(el('p', { class: 'ig-image-error', role: 'status' }, 'Couldn’t play this video here. Use Download video to save a copy.'));
                });
                video.src = fileUrl(item, 'video');
                playerHost.append(video);
                return;
            }
            const provider = providerName(item);
            const watch = httpsUrl(item.url);
            const embed = actor.external_players && allowedProviders.includes(item.provider) ? httpsUrl(item.embed_url) : null;
            const embedded = embed && (
                (item.provider === 'youtube' && ['www.youtube.com', 'www.youtube-nocookie.com'].includes(embed.host)
                    && /^\/embed\/[a-zA-Z0-9_-]{11}$/.test(embed.pathname) && !embed.search) ||
                (item.provider === 'vimeo' && embed.host === 'player.vimeo.com' && /^\/video\/\d+$/.test(embed.pathname)
                    && (!embed.search || /^\?h=[a-fA-F0-9]{10}$/.test(embed.search))));
            playerHost.classList.add('ig-player-linked');
            const placeholder = el('div', { class: 'ig-player-placeholder' }, icon('video'),
                el('p', {}, embedded ? `Loading the player shares your IP address with ${provider}.` : `This video plays on ${provider}.`));
            if (embedded) placeholder.append(button(`Load ${provider} player`, null, () => {
                const frame = el('iframe', { src: embed.href, title: `${titleFor(item)} on ${provider}`,
                    allow: 'encrypted-media; picture-in-picture; fullscreen', allowfullscreen: true,
                    sandbox: 'allow-scripts allow-same-origin allow-presentation', referrerpolicy: 'strict-origin-when-cross-origin' });
                placeholder.replaceWith(frame);
                frame.focus();
            }, 'ig-primary'));
            playerHost.append(placeholder);
            if (watch) playerHost.append(el('a', { class: 'ig-button ig-provider-watch', href: watch.href,
                target: '_blank', rel: 'noopener noreferrer' }, icon('play'), `Watch on ${provider}`));
        }

        function renderMedia() {
            const item = items[index];
            const path = itemPath(item);
            const albumContext = item.album === undefined ? 'unsorted' : item.album;
            const kind = mediaName(item);
            const videoItem = isVideo(item);
            const information = videoItem ? 'Video information' : 'Photo information';
            notify('', false, feedback);
            title.textContent = titleFor(item);
            counter.textContent = `${index + 1} of ${items.length}`;
            info.setAttribute('aria-label', `${information} (I)`);
            info.title = `${information} (I)`;
            panel.setAttribute('aria-label', information);
            const afterLifecycle = () => {
                dialog.close();
                return refreshMediaLists();
            };
            const runLifecycle = action => { if (!pending) mediaLifecycle(item, action, afterLifecycle); };
            const unlink = item.can_unlink && albumContext ? button('Remove from album', 'unlink', () => runLifecycle('unlink')) : null;
            albumActions.replaceChildren(...(unlink ? [unlink] : []));
            albumActions.hidden = !unlink;
            clearPlayer();
            unavailable.hidden = true;
            imageBox.hidden = image.hidden = zoomControls.hidden = videoItem;
            playerHost.hidden = !videoItem;
            playerHost.classList.remove('ig-player-linked');
            stage.classList.toggle('ig-stage-video', videoItem);
            download.hidden = item.kind === 'link';
            download.setAttribute('aria-label', `Download ${kind}`);
            download.title = `Download ${kind}`;
            if (download.hidden) download.removeAttribute('href');
            else download.href = fileUrl(item, videoItem ? 'video' : 'image', true);
            if (videoItem) {
                image.removeAttribute('src');
                showPlayer(item);
            } else {
                image.alt = titleFor(item);
                image.src = fileUrl(item, 'image');
                resetZoom();
            }
            prev.disabled = index === 0;
            next.disabled = index === items.length - 1;
            const details = el('dl', { class: 'ig-details' },
                el('dt', {}, 'Contributor'), el('dd', {}, item.contributor_id ? button(item.author || 'Unknown contributor', null, () => {
                    if (pending) return;
                    dialog.close();
                    selectSection('explore', false, { contributor: item.contributor_id, title: item.author || 'Contributor' });
                }, 'ig-text-button') : item.author || 'Unknown contributor'),
                el('dt', {}, 'Added'), el('dd', {}, dateFor(item)),
                el('dt', {}, 'Visibility'), el('dd', {}, item.visibility === 'public' ? 'Public' : 'Member'),
                el('dt', {}, 'Status'), el('dd', {}, statusLabels[item.status] || item.status),
                item.kind === 'link' ? el('dt', {}, 'Provider') : null,
                item.kind === 'link' ? el('dd', {}, providerName(item)) : null,
                item.protected ? el('dt', {}, 'Deletion') : null,
                item.protected ? el('dd', {}, 'Protected') : null,
                item.album_name ? el('dt', {}, 'Placement') : null,
                item.album_name ? el('dd', {}, `${item.album_name}${item.inherited ? ' (inherited visibility)' : ''}`) : null,
            );
            panel.replaceChildren(el('h3', {}, information), details);
            if (item.description) panel.append(el('p', { class: 'ig-caption' }, item.description));
            if (item.rejection_reason) {
                panel.append(el('h4', {}, 'Rejection reason'), el('p', { class: 'ig-caption' }, item.rejection_reason));
            }
            if (item.albums?.length) {
                const albums = el('ul', { class: 'ig-taxonomy' }, ...item.albums.map(album =>
                    el('li', {}, button(album.name, 'album', () => {
                        if (pending) return;
                        dialog.close();
                        selectSection('albums', false, album.id);
                    }, 'ig-text-button'))));
                panel.append(el('h4', {}, 'Albums'), albums);
            }
            if (item.tags?.length) {
                const tags = el('ul', { class: 'ig-taxonomy' }, ...item.tags.map(tag => el('li', {}, tagBadge(tag, () => {
                    if (pending) return;
                    dialog.close();
                    selectSection('explore', false, { tag: tag.name, title: tag.name });
                }))));
                panel.append(el('h4', {}, 'Tags and categories'), tags);
            }
            if (item.can_manage && albumContext) {
                const original = item.inherited ? 'inherit' : item.visibility;
                const select = visibilitySelect(original, false, albumContext !== 'unsorted');
                const save = button('Save visibility', null, () => changeVisibility(), 'ig-primary');
                save.disabled = true;
                select.addEventListener('change', () => { save.disabled = select.value === original; });
                async function changeVisibility() {
                    if (pending || select.value === original) return;
                    pending = true;
                    save.disabled = true;
                    select.disabled = true;
                    try {
                        const { item: updated } = await api(path + '/visibility', { visibility: select.value, album: albumContext });
                        dialog.close();
                        notify(updated.status === 'pending' ? 'Public visibility is pending review.' : `${videoItem ? 'Video' : 'Photo'} visibility updated.`);
                        await refreshList();
                    } catch (error) {
                        notify(error.message, true, feedback);
                    } finally {
                        pending = false;
                        save.disabled = false;
                        select.disabled = false;
                    }
                }
                panel.append(el('div', { class: 'ig-panel-form' }, field('Change visibility', select, approvalHelp), save));
            }
            if (state.section === 'review' && item.status === 'pending' && albumContext) panel.append(reviewForm(path, albumContext, item));
            if (item.can_tag) panel.append(editTagForm(item, path));
            if (item.can_place) panel.append(placeForm(item, path));
            const removal = el('div', { class: 'ig-panel-form' });
            if (item.can_delete) removal.append(button(`Delete ${kind}`, 'trash', () => runLifecycle('recycle'), 'ig-danger'));
            else if (item.can_request && !item.removal_pending) removal.append(button('Request removal', 'trash', () => runLifecycle('request')));
            if (item.removal_pending) removal.append(el('span', { class: 'ig-lifecycle-deadline' }, 'Removal requested'));
            if (removal.childElementCount) panel.append(removal);
        }

        function editTagForm(item, path) {
            const editor = tagEditor(item.tags || []);
            const submit = button('Save tags', null, async () => {
                if (pending) return;
                pending = true;
                submit.disabled = true;
                notify('', false, feedback);
                try {
                    await api(path + '/tags', { tags: editor.values() });
                    dialog.close();
                    notify(`${isVideo(item) ? 'Video' : 'Photo'} tags updated.`);
                    await refreshList();
                } catch (error) {
                    notify(error.message, true, feedback);
                } finally {
                    pending = false;
                    submit.disabled = false;
                }
            }, 'ig-primary');
            return el('details', { class: 'ig-panel-form ig-viewer-editor' }, el('summary', {}, 'Edit tags and categories'),
                el('div', { class: 'ig-inline-form' }, editor.node, el('div', { class: 'ig-actions' }, submit)));
        }

        function placeForm(item, path) {
            const editor = el('div', { class: 'ig-inline-form' });
            const details = el('details', { class: 'ig-panel-form ig-viewer-editor' }, el('summary', {}, 'Add to an album'), editor);
            let loaded = false;
            details.addEventListener('toggle', async () => {
                if (!details.open || loaded) return;
                loaded = true;
                editor.replaceChildren(el('p', { class: 'ig-loading', role: 'status' }, 'Loading albums…'));
                try {
                    const { albums } = await api('/albums');
                    if (!details.isConnected) return;
                    const existing = new Set((item.albums || []).map(album => album.id));
                    const destinations = albums.filter(album => album.id !== 'unsorted' && album.can_contribute && !existing.has(album.id));
                    if (!destinations.length) {
                        editor.replaceChildren(el('p', { class: 'ig-help' }, `There are no available albums for this ${mediaName(item)}.`));
                        return;
                    }
                    const album = albumSelect(albums.map(entry => ({ ...entry, can_contribute: destinations.includes(entry) })));
                    album.querySelector('option[value="unsorted"]').remove();
                    album.prepend(selectOption('', 'Choose album'));
                    album.value = '';
                    album.required = true;
                    const visibility = visibilitySelect('', false, true);
                    const submit = el('button', { type: 'submit', class: 'ig-button ig-primary' }, `Add ${mediaName(item)}`);
                    const form = el('form', { class: 'ig-inline-form' }, field('Album', album),
                        field('Placement visibility', visibility, approvalHelp),
                        el('div', { class: 'ig-actions' }, submit));
                    form.addEventListener('submit', async event => {
                        event.preventDefault();
                        if (pending) return;
                        const payload = { album: album.value, visibility: visibility.value };
                        pending = true;
                        album.disabled = visibility.disabled = submit.disabled = true;
                        notify('', false, feedback);
                        try {
                            const { item: placement } = await api(path + '/place', payload);
                            dialog.close();
                            notify(placement?.status === 'pending' ? 'Album placement submitted for approval.' : `${isVideo(item) ? 'Video' : 'Photo'} added to the album.`);
                            await refreshList();
                        } catch (error) {
                            notify(error.message, true, feedback);
                        } finally {
                            pending = false;
                            album.disabled = visibility.disabled = submit.disabled = false;
                        }
                    });
                    editor.replaceChildren(form);
                } catch (error) {
                    loaded = false;
                    editor.replaceChildren(el('p', { class: 'ig-notice ig-error', role: 'status' }, error.message));
                }
            });
            return details;
        }

        function reviewForm(path, album, item) {
            const reason = el('textarea', { rows: '3', maxlength: '2000' });
            const approve = button('Approve', null, () => decide('approve'), 'ig-primary');
            const reject = button('Reject', null, () => decide('reject'), 'ig-danger');
            const blocked = item.can_approve === false;
            approve.disabled = blocked;
            reason.addEventListener('input', () => reason.setCustomValidity(''));

            async function decide(action) {
                if (pending || (action === 'approve' && blocked)) return;
                const explanation = reason.value.trim();
                if (action === 'reject' && !explanation) {
                    reason.setCustomValidity('Enter a reason for rejecting this submission.');
                    reason.reportValidity();
                    reason.focus();
                    return;
                }
                reason.setCustomValidity('');
                pending = true;
                approve.disabled = reject.disabled = reason.disabled = true;
                try {
                    await api(path + '/decision', { action, reason: explanation, album });
                    dialog.close();
                    notify(action === 'approve' ? `${isVideo(item) ? 'Video' : 'Photo'} approved for public viewing.` : 'Submission rejected.');
                    await refreshList();
                } catch (error) {
                    notify(error.message, true, feedback);
                } finally {
                    pending = false;
                    approve.disabled = blocked;
                    reject.disabled = reason.disabled = false;
                }
            }
            return el('div', { class: 'ig-panel-form' }, el('h3', {}, 'Review public submission'),
                blocked ? el('p', { class: 'ig-system-alert' }, 'Another publisher must approve this submission. You can still reject it.') : null,
                field('Rejection reason', reason, 'Required when rejecting.'), el('div', { class: 'ig-actions' }, approve, reject));
        }

        stage.addEventListener('wheel', event => {
            if (image.hidden) return;
            event.preventDefault();
            zoomBy(event.deltaY < 0 ? 1.15 : 1 / 1.15);
        }, { passive: false });
        image.addEventListener('load', applyZoom);
        image.addEventListener('error', () => {
            if (isVideo(items[index])) return;
            image.hidden = true;
            unavailable.hidden = false;
        });
        image.addEventListener('pointerdown', event => {
            if (zoom === 1 || event.button !== 0) return;
            drag = { x: event.clientX - x, y: event.clientY - y };
            image.setPointerCapture(event.pointerId);
            image.classList.add('ig-dragging');
        });
        image.addEventListener('pointermove', event => {
            if (!drag) return;
            x = event.clientX - drag.x;
            y = event.clientY - drag.y;
            applyZoom();
        });
        image.addEventListener('lostpointercapture', () => {
            drag = null;
            image.classList.remove('ig-dragging');
        });
        dialog.addEventListener('keydown', event => {
            if (event.target.closest('dialog') !== dialog) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                if (!pending) dialog.close();
                return;
            }
            if (event.target.closest('input, textarea, select, video, iframe, [contenteditable]') || event.altKey || event.ctrlKey || event.metaKey) return;
            if (event.key === ' ' && player && !event.target.closest('button, a, summary')) {
                event.preventDefault();
                if (player.paused) player.play().catch(() => {});
                else player.pause();
                return;
            }
            if (isVideo(items[index]) && ['+', '=', '-', '0'].includes(event.key)) return;
            switch (event.key.toLowerCase()) {
                case 'arrowleft': step(-1); break;
                case 'arrowright': step(1); break;
                case 'i': toggleInfo(); break;
                case 'f': if (!full.hidden) toggleFullscreen(); break;
                case '+': case '=': zoomBy(1.35); break;
                case '-': zoomBy(1 / 1.35); break;
                case '0': resetZoom(); break;
                default: return;
            }
            event.preventDefault();
        });
        dialog.addEventListener('cancel', event => { if (pending) event.preventDefault(); });
        dialog.addEventListener('close', () => {
            clearPlayer();
            if (document.fullscreenElement === dialog) document.exitFullscreen().catch(() => {});
            window.removeEventListener('resize', applyZoom);
            dialog.remove();
            opener.focus();
        });
        root.append(dialog);
        renderMedia();
        dialog.showModal();
        window.addEventListener('resize', applyZoom);
        (isVideo(items[index]) ? stage : close).focus();
    }

    function videoResolution(short) {
        return `${short === 2160 ? 4096 : Math.ceil(short * 16 / 9)} × ${short} px`;
    }

    function showUpload(destination = null) {
        if (uploadView) {
            content.replaceChildren(...uploadView.nodes);
            if (destination) uploadView.loadAlbums(destination);
            return;
        }
        const enabledProviders = actor.external_links ? allowedProviders : [];
        const videoLimit = actor.video_max_mib ?? 64;
        const photoLimit = actor.image_max_mib ?? 10;
        const pixelLimit = actor.image_max_mp ?? 24;
        const videoUploads = actor.video_uploads !== false;
        const chooseLabel = videoUploads ? 'Choose photos and videos' : 'Choose photos';
        const chooser = el('input', { class: 'ig-file', type: 'file', multiple: true,
            accept: (videoUploads ? [...fileTypes, ...videoTypes, '.mp4', '.webm'] : [...fileTypes]).join(','),
            'aria-label': chooseLabel });
        const linkInput = el('textarea', { rows: 2, inputmode: 'url', maxlength: 12000, placeholder: 'https://…' });
        const addLink = button('Add video links', 'plus', queueLinks);
        addLink.disabled = true;
        const allowedProviderNames = enabledProviders.map(provider => providers[provider]).filter(Boolean).join(', ');
        const videoRequirements = videoUploads
            ? `Videos · MP4 (H.264) or WebM (VP8/VP9) · up to ${videoLimit} MiB, ${actor.video_max_seconds ?? 600} seconds and ${videoResolution(actor.video_max_height ?? 1080)} in either orientation`
            : 'Video file uploads are unavailable.' + (enabledProviders.length ? ' You can still add video links below.' : '');
        const linkPanel = el('div', { class: 'ig-form-panel ig-link-panel', hidden: !enabledProviders.length },
            field('Video links', linkInput, 'Paste one link per line.'),
            el('p', { class: 'ig-help' }, allowedProviderNames),
            el('p', { class: 'ig-help' }, 'The provider controls access to the original video.'), addLink);
        const previews = el('ul', { class: 'ig-previews', 'aria-label': 'Selected media' });
        const batchHelp = el('p', { class: 'ig-help', hidden: true }, 'Choose defaults for the batch, then open each item’s options to customize it.');
        const errors = el('div', { class: 'ig-notice', role: 'status', hidden: true });
        const progress = el('div', { role: 'status', 'aria-live': 'polite', class: 'ig-upload-progress' });
        const album = albumSelect([]);
        const select = visibilitySelect('', false, true);
        const title = el('input', { name: 'title', maxlength: '180' });
        const description = el('textarea', { name: 'description', rows: '4', maxlength: '2000' });
        const tags = tagEditor();
        const submit = el('button', { type: 'submit', class: 'ig-button ig-primary', disabled: true }, icon('upload'), 'Submit media');
        const selected = [];
        let albums = [];
        let albumRequestId = 0;
        let processing = false;
        const albumStatus = el('p', { class: 'ig-help', role: 'status', hidden: true });
        const batchFields = el('fieldset', { class: 'ig-form-panel ig-batch-fields' }, el('legend', { class: 'ig-sr-only' }, 'Upload defaults'),
            field('Album (optional)', album, 'Media without an album goes to Unsorted.'), albumStatus,
            field('Visibility', select, approvalHelp),
            field('Title (optional)', title), field('Description (optional)', description), tags.node,
            el('p', { class: 'ig-help' }, 'People with access can view and download your media. By uploading, you allow authorized staff to reuse it for organizational purposes. The gallery credits you as the contributor.'),
            submit, progress,
        );
        const form = el('form', { class: 'ig-upload-form' },
            el('div', { class: 'ig-upload-files' },
                el('label', { class: 'ig-drop' }, chooser, icon('upload'), el('strong', {}, chooseLabel),
                    el('span', {}, `Photos · JPEG, PNG or WebP · up to ${photoLimit} MiB and ${pixelLimit} MP each`),
                    el('span', {}, videoRequirements)),
                linkPanel, errors, batchHelp, previews),
            batchFields);
        uploadView = { nodes: [sectionHeading('Add media'), form], loadAlbums };
        content.replaceChildren(...uploadView.nodes);
        album.addEventListener('change', syncInheritance);
        linkInput.addEventListener('input', syncUploadControls);
        syncInheritance();
        loadAlbums(destination);

        function syncInheritance() {
            select.querySelector('option[value="inherit"]').disabled = album.value === 'unsorted';
            for (const { options } of selected) {
                if (options) options.visibility.querySelector('option[value="inherit"]').disabled = (options.album.value || album.value) === 'unsorted';
            }
        }

        async function loadAlbums(requested = null) {
            if (processing) return;
            const requestId = ++albumRequestId;
            album.disabled = submit.disabled = true;
            notify('Loading album options…', false, albumStatus);
            try {
                const response = await api('/albums');
                if (requestId !== albumRequestId) return;
                albums = response.albums;
                const defaultAlbum = requested || album.value;
                const choices = albumSelect(albums, defaultAlbum);
                const choice = choices.value;
                album.replaceChildren(...choices.options);
                album.value = choice;
                for (const { options } of selected) {
                    if (!options) continue;
                    const previous = options.album.value;
                    const individual = albumSelect(albums, previous, true);
                    options.album.replaceChildren(...individual.options);
                    options.album.value = [...options.album.options].some(option => option.value === previous) ? previous : '';
                }
                notify(requested && album.value !== requested ? 'The selected album is unavailable. Choose a different album.' : '', false, albumStatus);
                syncInheritance();
            } catch (error) {
                if (requestId === albumRequestId) notify(error.message, true, albumStatus);
            } finally {
                if (requestId === albumRequestId) {
                    album.disabled = false;
                    syncUploadControls();
                }
            }
        }

        function mediaOptions(file) {
            const individualAlbum = albumSelect(albums, '', true);
            individualAlbum.addEventListener('change', syncInheritance);
            const visibility = visibilitySelect('', true, true);
            const individualTags = tagEditor();
            const customTitle = el('input', { maxlength: '180' });
            const customDescription = el('textarea', { rows: '3', maxlength: '2000' });
            const editTitle = el('input', { type: 'checkbox' });
            const editDescription = el('input', { type: 'checkbox' });
            const editTags = el('input', { type: 'checkbox' });
            function optionalOverride(toggle, label, inputField) {
                inputField.hidden = true;
                toggle.addEventListener('change', () => { inputField.hidden = !toggle.checked; });
                return el('div', { class: 'ig-override' },
                    el('label', { class: 'ig-role' }, toggle, `Override ${label.toLowerCase()}`), inputField);
            }
            const controls = el('fieldset', { class: 'ig-photo-fields' },
                el('legend', { class: 'ig-sr-only' }, `Options for ${file.name}`),
                field('Album', individualAlbum),
                field('Visibility', visibility),
                optionalOverride(editTitle, 'Title', field('Title', customTitle, file.kind === 'link' ? 'Leave blank to use the provider name.' : 'Leave blank to use the filename.')),
                optionalOverride(editDescription, 'Description', field('Description', customDescription, 'Leave blank to upload without a description.')),
                optionalOverride(editTags, 'Tags and categories', individualTags.node),
            );
            const details = el('details', { class: 'ig-photo-options' },
                el('summary', { 'aria-label': `${file.kind === 'image' ? 'Photo' : 'Video'} options for ${file.name}` },
                    file.kind === 'image' ? 'Photo options' : 'Video options'), controls);
            return { details, controls, album: individualAlbum, visibility, customTitle, customDescription,
                tags: individualTags, editTitle, editDescription, editTags };
        }

        function renderPreviews() {
            batchHelp.hidden = selected.length < 2;
            previews.replaceChildren(...selected.map((file, index) => {
                const remove = button(`Remove ${file.name}`, 'close', () => {
                    selected.splice(index, 1);
                    renderPreviews();
                    const buttons = previews.querySelectorAll(':scope > li > button');
                    (buttons[Math.min(index, buttons.length - 1)] || chooser).focus();
                }, '', true);
                remove.disabled = processing;
                if (selected.length > 1 && !file.options) file.options = mediaOptions(file);
                if (file.options) file.options.controls.disabled = processing;
                return el('li', {}, file.preview,
                    el('span', {}, el('strong', {}, file.name), el('small', {}, file.detail)),
                    remove, file.options?.details);
            }));
            syncInheritance();
            syncUploadControls();
        }

        function syncUploadControls() {
            const pendingLink = Boolean(linkInput.value.trim());
            linkInput.disabled = processing;
            addLink.disabled = processing || !pendingLink;
            submit.disabled = processing || album.disabled || (!selected.length && !pendingLink);
        }

        function queueLinks() {
            if (processing) return false;
            const urls = [...new Set(linkInput.value.split(/\r?\n/).map(line => line.trim()).filter(Boolean))];
            const entries = [];
            const invalid = [];
            for (const entry of urls) {
                const url = httpsUrl(entry);
                if (!url) {
                    invalid.push(`${entry} must be an HTTPS video link.`);
                    continue;
                }
                const provider = Object.keys(providerDomains).find(key => providerDomains[key].some(domain => url.hostname === domain || url.hostname.endsWith(`.${domain}`)));
                if (!provider || !enabledProviders.includes(provider)) {
                    invalid.push(`${url.hostname} is unavailable. Choose an enabled video provider.`);
                    continue;
                }
                if (![...selected, ...entries].some(file => file.kind === 'link' && file.url === url.href)) entries.push({ kind: 'link', url: url.href, provider,
                    name: url.href, detail: `${providers[provider]} video link`, preview: el('span', { class: 'ig-upload-placeholder' }, icon('video')) });
            }
            if (invalid.length) {
                notify(invalid.join('\n'), true, errors);
                linkInput.focus();
                return false;
            }
            selected.push(...entries);
            linkInput.value = '';
            notify('', false, errors);
            renderPreviews();
            return true;
        }

        async function addFiles(files) {
            processing = true;
            chooser.disabled = true;
            renderPreviews();
            const invalid = [];
            for (const source of files) {
                const size = `${(source.size / 1048576).toFixed(1)} MiB`;
                if (videoTypes.has(source.type) || /\.(mp4|webm)$/i.test(source.name)) {
                    if (!videoUploads) invalid.push(`${source.name} cannot be added. Video file uploads are unavailable.`);
                    else if (source.size > videoLimit * 1048576) invalid.push(`${source.name} exceeds the ${videoLimit} MiB video limit.`);
                    else selected.push({ kind: 'video', source, name: source.name, detail: `Video · ${size}`,
                        preview: el('span', { class: 'ig-upload-placeholder' }, icon('video')) });
                    continue;
                }
                if (!fileTypes.has(source.type)) {
                    invalid.push(`${source.name} must be a ${videoUploads ? 'JPEG, PNG, WebP, MP4 or WebM' : 'JPEG, PNG or WebP'}.`);
                    continue;
                }
                if (source.size > photoLimit * 1048576) {
                    invalid.push(`${source.name} exceeds the ${photoLimit} MiB photo limit.`);
                    continue;
                }
                let image;
                try {
                    image = await createImageBitmap(source);
                    const { width, height } = image;
                    if (width * height > pixelLimit * 1_000_000 || Math.max(width, height) > 16383) {
                        invalid.push(`${source.name} exceeds ${pixelLimit} MP or 16,383 pixels on one side.`);
                        continue;
                    }
                    const scale = Math.min(134 / width, 96 / height, 1);
                    const preview = el('canvas', {
                        width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)),
                        'aria-hidden': 'true',
                    });
                    preview.getContext('2d').drawImage(image, 0, 0, preview.width, preview.height);
                    selected.push({ kind: 'image', source, preview, name: source.name, detail: `${width} × ${height} · ${size}` });
                } catch {
                    invalid.push(`${source.name} couldn’t be opened as an image.`);
                } finally {
                    image?.close();
                }
            }
            processing = false;
            chooser.disabled = false;
            notify(invalid.join('\n'), true, errors);
            renderPreviews();
        }

        chooser.addEventListener('change', () => {
            const files = [...chooser.files];
            chooser.value = '';
            if (files.length) addFiles(files);
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (processing || album.disabled || !form.reportValidity()) return;
            if (linkInput.value.trim() && !queueLinks()) return;
            if (!selected.length) return;
            if (select.value === 'inherit' && album.value === 'unsorted') {
                notify('Choose Member or Public for the Unsorted album.', true, errors);
                select.focus();
                return;
            }
            const invalid = selected.find(({ options }) => (options?.visibility.value || select.value) === 'inherit' &&
                (options?.album.value || album.value) === 'unsorted');
            if (invalid) {
                notify(`Choose Member or Public for ${invalid.name} in Unsorted.`, true, errors);
                invalid.options.details.open = true;
                invalid.options.visibility.focus();
                return;
            }
            processing = true;
            const fields = { title: title.value.trim(), description: description.value.trim(), visibility: select.value, album: album.value, tags: tags.values() };
            const files = selected.slice();
            const failures = [];
            let awaitingReview = 0;
            chooser.disabled = batchFields.disabled = true;
            notify('', false, errors);
            renderPreviews();
            for (const [index, file] of files.entries()) {
                progress.textContent = `Submitting ${index + 1} of ${files.length}…`;
                const body = new FormData();
                if (file.kind === 'link') body.append('url', file.url);
                else body.append(file.kind, file.source);
                const options = file.options;
                body.append('album', options?.album.value || fields.album);
                body.append('visibility', options?.visibility.value || fields.visibility);
                const itemTitle = options?.editTitle.checked ? options.customTitle.value.trim() : fields.title;
                body.append('title', itemTitle || (file.kind === 'link' ? `${providers[file.provider]} video` : ''));
                body.append('description', options?.editDescription.checked ? options.customDescription.value.trim() : fields.description);
                body.append('tags', JSON.stringify(options?.editTags.checked ? options.tags.values() : fields.tags));
                try {
                    const { item } = await api('/items', body);
                    if (item.status === 'pending') awaitingReview++;
                    selected.splice(selected.indexOf(file), 1);
                } catch (error) {
                    failures.push(`${file.name} — ${error.message}`);
                    if ([429, 503, 507].includes(error.status) && index + 1 < files.length) {
                        failures.push('Batch paused. Remaining items are still selected for retry.');
                        break;
                    }
                }
            }
            processing = false;
            chooser.disabled = batchFields.disabled = false;
            const done = files.length - selected.length;
            const uploaded = `${done} ${done === 1 ? 'item' : 'items'} submitted.` +
                (awaitingReview ? ` ${awaitingReview} pending review.` : '');
            if (!failures.length) {
                uploadView = undefined;
                notify(uploaded);
                if (form.isConnected) selectSection('mine', true);
            } else {
                progress.textContent = done ? uploaded : '';
                notify(failures.join('\n'), true, errors);
                renderPreviews();
                if (!form.isConnected) notify('Some items need attention. Open Upload to review or retry them.', true);
            }
        });
    }

    function tagColorPicker(tag, kind, name) {
        const label = el('span', { class: 'ig-help', role: 'status' });
        const preview = el('div', { class: 'ig-tag-preview' });
        const radios = tagColors.map(color => el('input', { type: 'radio', name: 'color', value: color,
            checked: tag?.color === color, 'aria-label': color[0].toUpperCase() + color.slice(1) }));
        // An explicit choice stays fixed across promotion, even when it matches the type default.
        const value = () => radios.find(radio => radio.checked)?.value ?? 'default';
        const reset = button('Use default', null, () => {
            radios.forEach(radio => { radio.checked = false; });
            node.dispatchEvent(new Event('input', { bubbles: true }));
        }, 'ig-text-button');
        const swatches = el('div', { class: 'ig-color-swatches', role: 'radiogroup', 'aria-label': 'Color' },
            ...radios.map(radio => el('label', { class: `ig-swatch ig-color-${radio.value}`,
                title: radio.getAttribute('aria-label') }, radio, icon('check'))));
        const node = el('div', { class: 'ig-color-picker' },
            el('div', { class: 'ig-tag-row-title' }, el('span', {}, el('strong', {}, 'Color'), ' ', label), reset),
            swatches, preview);
        function refresh() {
            const color = tagColor(kind.value, value());
            const title = color[0].toUpperCase() + color.slice(1);
            label.textContent = value() === 'default' ? `${title} (default)` : title;
            preview.replaceChildren(el('span', { class: 'ig-help' }, 'Preview'),
                tagBadge({ kind: kind.value, name: name.value.trim() || 'Sample', color }));
        }
        node.addEventListener('input', refresh);
        kind.addEventListener('change', refresh);
        name.addEventListener('input', refresh);
        refresh();
        return { node, value };
    }

    function tagDirectory(tags, select) {
        const create = button('New tag', 'plus', () => select(null), 'ig-text-button');
        create.setAttribute('aria-controls', 'ig-tag-editor');
        const count = el('span', { class: 'ig-help', role: 'status' });
        const search = el('input', { type: 'search', autocomplete: 'off', placeholder: 'Search tags and categories',
            'aria-label': 'Search tags and categories', 'aria-controls': 'ig-tag-results' });
        const empty = el('p', { class: 'ig-help' }, tags.length ? 'No matching tags.' : 'No tags yet.');
        const rows = tags.map(tag => {
            const creator = tag.creator_name?.trim() || 'Unknown creator';
            const description = tag.description?.trim() || 'No description';
            const kind = tagNames[tag.kind];
            const row = el('button', { type: 'button', class: 'ig-tag-row', 'aria-controls': 'ig-tag-editor' },
                el('span', { class: 'ig-tag-row-title' }, el('strong', {}, tag.name), tagBadge(tag, null, true)),
                el('span', { class: 'ig-tag-row-meta' }, el('span', {}, `By ${creator}`),
                    el('span', {}, `${tag.count} visible ${tag.count === 1 ? 'item' : 'items'}`)),
                el('span', { class: 'ig-tag-description', title: description }, description));
            row.addEventListener('click', () => select(tag));
            const text = [tag.name, kind, creator, tag.description, ...tag.aliases].join(' ').toLowerCase();
            return { id: tag.id, row, text };
        });
        const results = el('div', { id: 'ig-tag-results' }, ...rows.map(entry => entry.row), empty);
        const node = el('section', { class: 'ig-tag-directory', 'aria-labelledby': 'ig-existing-tags' },
            el('div', { class: 'ig-tag-row-title' }, el('h3', { id: 'ig-existing-tags' }, 'Existing tags ', count), create),
            el('label', { class: 'ig-search' }, icon('search'), search), results);

        function filter() {
            const term = search.value.trim().toLowerCase();
            let matches = 0;
            for (const { row, text } of rows) {
                row.hidden = !text.includes(term);
                if (!row.hidden) matches++;
            }
            count.textContent = term ? `(${matches} of ${tags.length})` : `(${tags.length})`;
            empty.hidden = matches > 0;
        }
        search.addEventListener('input', filter);
        function highlight(tag) {
            for (const { row, id } of rows) {
                if (tag?.id === id) row.setAttribute('aria-current', 'true');
                else row.removeAttribute('aria-current');
            }
        }
        return { node, search, filter, highlight };
    }

    function tagManagement(roles) {
        const result = el('p', { class: 'ig-save-result', role: 'status', hidden: true });
        const list = el('div', { class: 'ig-tag-workspace' });
        const node = el('div', { class: 'ig-taxonomy-admin' }, list, result);
        let busy = false;
        let dirty = false;
        let query = '';

        function setDirty(value) {
            dirty = value;
            document.getElementById('ig-tab-tags').classList.toggle('ig-unsaved', dirty);
        }

        async function load(preferredId = null) {
            list.replaceChildren(el('p', { class: 'ig-loading', role: 'status' }, 'Loading tags…'));
            try {
                const { tags } = await api('/tags');
                if (!node.isConnected) return;
                const lookup = new Map(tags.map(tag => [String(tag.id), tag]));
                const edit = el('div', { id: 'ig-tag-editor' });
                let active = lookup.get(String(preferredId)) ?? null;
                const directory = tagDirectory(tags, tag => {
                    if (busy) return;
                    if (tag !== active) {
                        if (dirty && !window.confirm('Discard unsaved changes to this tag?')) return;
                        active = tag;
                        setDirty(false);
                        notify('', false, result);
                        renderEditor(tag);
                    }
                    edit.querySelector('input[name="name"]').focus();
                });
                list.replaceChildren(edit, directory.node);
                directory.search.value = query;
                directory.filter();
                renderEditor(active);
                const selected = directory.node.querySelector('[aria-current]');
                if (selected?.hidden) {
                    directory.search.value = '';
                    directory.filter();
                }
                if (selected) selected.parentElement.scrollTop = selected.offsetTop;

                function renderEditor(tag) {
                    directory.highlight(tag);
                    const name = el('input', { name: 'name', maxlength: '100', required: true });
                    const description = el('textarea', { name: 'description', rows: '3', maxlength: '500' });
                    const aliases = el('textarea', { name: 'aliases', rows: '2' });
                    const kind = el('select', {}, !tag ? selectOption('admin', 'Admin tag') :
                        tag.kind === 'community' ? selectOption('community', 'Community tag') : selectOption(tag.kind, tagNames[tag.kind]),
                        !tag || tag.kind === 'community' ? selectOption('category', 'Official category') : null);
                    name.value = tag?.name || '';
                    description.value = tag?.description || '';
                    aliases.value = (tag?.aliases || []).join('\n');
                    const color = tagColorPicker(tag, kind, name);
                    const permissions = grantPicker('Roles allowed to assign this category', roles, tag?.roles);
                    permissions.node.hidden = kind.value !== 'category';
                    kind.addEventListener('change', () => { permissions.node.hidden = kind.value !== 'category'; });
                    const save = el('button', { class: 'ig-button ig-primary', type: 'submit' }, tag ? 'Save tag' : 'Create tag');
                    permissions.node.append(el('p', { class: 'ig-help' }, 'Administrators also need a selected role to assign this category.'));
                    const form = el('form', { class: 'ig-inline-form', autocomplete: 'off' },
                        el('h3', {}, tag ? 'Edit tag' : 'Create a tag'),
                        el('div', { class: 'ig-tag-fields' }, field('Name', name), kind.options.length > 1 ? field('Type', kind) : null),
                        color.node,
                        field('Description (optional)', description),
                        permissions.node,
                        field('Aliases (optional)', aliases, 'Enter one alias per line.'), el('div', { class: 'ig-actions' }, save, result));
                    const values = () => JSON.stringify([name.value, description.value, kind.value, color.value(), aliases.value, permissions.values()]);
                    const original = values();
                    form.addEventListener('input', () => {
                        setDirty(values() !== original);
                        result.classList.remove('ig-saved');
                        notify(dirty ? 'Unsaved changes' : '', false, result);
                    });
                    form.addEventListener('submit', event => {
                        event.preventDefault();
                        const action = !tag ? 'create' : kind.value !== tag.kind ? 'promote' : 'update';
                        const body = { action, id: tag?.id, name: name.value.trim(), color: color.value(), description: description.value.trim(),
                            aliases: aliases.value.split(/\r?\n/).map(alias => alias.trim()).filter(Boolean) };
                        if (action !== 'update') body.kind = kind.value;
                        if (kind.value === 'category') body.roles = permissions.values();
                        apply(body, tag?.id, action === 'promote' ? 'Tag promoted to an official category.' : 'Tag saved.');
                    });
                    edit.replaceChildren(form);
                    if (!tag) return;

                    const others = tags.filter(other => other.id !== tag.id);
                    if (others.length) {
                        const target = el('select', { required: true }, selectOption('', 'Choose a tag or category'),
                            ...others.map(other => selectOption(other.id, other.name)));
                        const merge = el('button', { class: 'ig-button', type: 'submit' }, 'Merge tags');
                        const mergeForm = el('form', { class: 'ig-inline-form' }, field('Keep this tag', target,
                            'The current tag and its aliases will point to the selected tag.'), el('div', { class: 'ig-actions' }, merge));
                        mergeForm.addEventListener('submit', event => {
                            event.preventDefault();
                            const targetId = Number(target.value);
                            if (window.confirm(`Merge “${tag.name}” into “${lookup.get(target.value).name}”?${dirty ? ' Unsaved changes will be discarded.' : ''}`)) {
                                apply({ action: 'merge', id: tag.id, target_id: targetId }, targetId, 'Tags merged.');
                            }
                        });
                        edit.append(el('details', { class: 'ig-tag-admin-operation' }, el('summary', {}, 'Merge into another tag'), mergeForm));
                    }
                    edit.append(el('div', { class: 'ig-tag-admin-operation' }, button('Delete tag', null, () => {
                        if (window.confirm(`Delete “${tag.name}”? Media using this tag will be kept.${dirty ? ' Unsaved changes will be discarded.' : ''}`)) {
                            apply({ action: 'delete', id: tag.id }, null, 'Tag deleted.');
                        }
                    }, 'ig-danger')));
                }
            } catch (error) {
                if (node.isConnected) list.replaceChildren(emptyState('tag', 'Couldn’t load tags', error.message,
                    button('Try again', null, () => load(preferredId))));
            }
        }

        async function apply(payload, preferredId, message) {
            if (busy) return;
            busy = true;
            query = list.querySelector('input[type="search"]').value;
            result.classList.remove('ig-saved');
            notify('Saving…', false, result);
            const controls = [...list.querySelectorAll('button, input, select, textarea')];
            controls.forEach(control => { control.disabled = true; });
            try {
                const saved = await api('/tags', payload);
                setDirty(false);
                result.classList.add('ig-saved');
                notify(message, false, result);
                if (node.isConnected) await load(payload.action === 'create' ? saved.id : preferredId);
            } catch (error) {
                notify(error.message, true, result);
            } finally {
                busy = false;
                controls.forEach(control => { control.disabled = false; });
            }
        }

        return { node, load };
    }

    const accessRights = [
        ['member', 'Member', 'View member media and contribute.'],
        ['publish', 'Publish', 'Publish media and review submissions.'],
        ['manager', 'Manage', 'Change visibility and handle removal requests for accessible media.'],
        ['gallery_admin', 'Gallery manager',
            'Includes membership, album management, tags and recovery. Publishing is separate. Only BookStack admins can change gallery settings.'],
    ];
    const albumRights = [
        ['create_album', 'Top level', 'Create top-level albums.'],
        ['create_subalbum', 'Sub-albums', 'Create albums inside existing albums.'],
        ['delete_album', 'Delete', 'Move albums you manage to the Recycle Bin.'],
    ];
    const rightLabels = { site_admin: 'BookStack admin', ...Object.fromEntries(accessRights),
        create_album: 'Create albums', create_subalbum: 'Create sub-albums', delete_album: 'Delete albums' };

    function userPermissions({ id, name, roles, effective, sources }) {
        const names = new Map(roles.map(role => [role.id, role.name]));
        const rights = [];
        const details = el('div', { class: 'ig-permission-key' },
            el('p', {}, el('strong', {}, 'BookStack roles'), ' · ', [...names.values()].join(', ') || 'None'));
        for (const [key, label] of Object.entries(rightLabels)) {
            const grants = sources[key] || [];
            if (!effective[key] && !grants.length) continue;
            if (effective[key]) rights.push(label);
            const from = grants.map(roleId => names.get(roleId) || `Role #${roleId}`).join(', ');
            const inactive = effective[key] ? '' : ' (inactive until membership is granted)';
            details.append(el('p', {}, el('strong', {}, label), inactive, ' · ', from || 'Automatic'));
        }
        return el('details', {}, el('summary', {}, el('strong', {}, `${name} #${id}`),
            ' · ', rights.join(', ') || 'No gallery access'), details);
    }

    function permissionLookup() {
        const query = el('input', { type: 'search', placeholder: 'Name or #ID', maxlength: 150, 'aria-label': 'BookStack user' });
        const form = el('form', { class: 'ig-actions', role: 'search', 'aria-label': 'Gallery permissions' },
            el('div', { class: 'ig-search' }, icon('search'), query),
            el('button', { class: 'ig-button', type: 'submit' }, 'Check access'));
        const status = el('p', { role: 'status', class: 'ig-save-result', hidden: true });
        const results = el('div', {});
        const node = el('section', { class: 'ig-user-permissions' }, el('h3', {}, 'Effective permissions by user'),
            el('p', { class: 'ig-help' }, 'Shows saved gallery-wide permissions. Album rules may differ. Open a user to see which roles grant access.'), form, status, results);
        let request;
        function reset() {
            request?.abort();
            results.replaceChildren();
            notify('', false, status);
        }
        query.addEventListener('input', reset);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            reset();
            request = new AbortController();
            const { signal } = request;
            notify('Checking access…', false, status);
            try {
                const { users, more } = await api('/permissions?' + new URLSearchParams({ q: query.value.trim() }), undefined, signal);
                if (signal.aborted) return;
                results.replaceChildren(...users.map(userPermissions));
                notify(!users.length ? 'No matching users.' : more ? `Showing the first ${users.length} matches. Narrow your search.`
                    : `${users.length} ${users.length === 1 ? 'user' : 'users'} found.`, false, status);
            } catch (error) {
                if (!signal.aborted) notify(error.message, true, status);
            }
        });
        return { node, reset };
    }

    function roleSettings(config, section, help, permissions) {
        const header = el('tr', {}, el('th', { scope: 'col' }, 'BookStack role'),
            ...permissions.map(([, label]) => el('th', { scope: 'col' }, label)));
        function permissionCell(role, [name, label]) {
            const checked = config[name].includes(role.id);
            if (role.is_admin && name !== 'publish') {
                // Show effective rights without adding or dropping an existing explicit grant.
                return el('td', { class: 'ig-automatic' }, 'Always',
                    checked ? el('input', { type: 'hidden', name, value: role.id }) : null);
            }
            return el('td', {}, el('label', {}, el('input', {
                type: 'checkbox', name, value: role.id, checked, 'aria-label': `${role.name} — ${label}`,
            })));
        }
        const registrationLabel = el('small', { class: 'ig-registration-role' }, 'Default for new users');
        const rows = config.roles.map(role => el('tr', {}, el('th', { scope: 'row', 'data-role-id': role.id }, role.name),
            ...permissions.map(permission => permissionCell(role, permission))));
        const table = el('table', { class: 'ig-permissions', 'aria-labelledby': `ig-tab-${section}` },
            el('thead', {}, header), el('tbody', {}, ...rows));
        const approval = section === 'access' ? toggleSetting(config, 'independent_approval', 'Require independent approval',
            'A publisher other than the uploader or submitter must approve each public submission. Make sure another publisher is available.') : null;
        const warning = el('p', { class: 'ig-system-alert', role: 'status', hidden: true });
        function refresh() {
            const role = config.roles.find(role => role.is_default);
            warning.hidden = true;
            registrationLabel.remove();
            if (!role) return;
            table.querySelector(`th[data-role-id="${role.id}"]`)?.append(registrationLabel);
            // Combine edits in this section with saved grants from the other section.
            const assigned = key => table.querySelector(`input[type="checkbox"][name="${key}"][value="${role.id}"]`)?.checked
                ?? config[key].includes(role.id);
            const elevated = Object.keys(rightLabels).filter(key => key !== 'site_admin' && key !== 'member' && assigned(key));
            if (!elevated.length && !role.is_admin) return;
            const rights = elevated.map(key => rightLabels[key]);
            if (role.is_admin) rights.unshift(rightLabels.site_admin);
            warning.textContent = `BookStack assigns “${role.name}” to new users. This role grants ${rights.join(', ')}. ` +
                'Gallery membership from any role can activate these permissions.';
            warning.hidden = false;
            if (elevated.some(key => !config[key].includes(role.id)) || (assigned('member') && !config.member.includes(role.id))) {
                return role.id;
            }
        }
        function read(data) {
            const values = Object.fromEntries(permissions.map(([name]) => [name, data.getAll(name).map(Number)]));
            if (approval) values.independent_approval = approval.input.checked;
            const confirmRole = refresh();
            if (confirmRole != null) {
                if (!window.confirm(`${warning.textContent}\n\nSave these permissions for the default registration role?`)) return null;
                values.confirm_default_role = confirmRole;
            }
            return values;
        }
        const node = settingsForm(section, read, el('p', { class: 'ig-help' }, help), table, warning,
            el('div', { class: 'ig-permission-key' }, ...permissions.map(([, label, detail]) =>
                el('p', {}, el('strong', {}, label), ' · ', detail))), approval?.node);
        table.addEventListener('input', refresh);
        refresh();
        return { node, refresh };
    }

    function numberSetting(config, name, label, unit, min, max, detail) {
        const input = el('input', { type: 'number', name, min, max, step: 1, required: true,
            value: config[name], 'aria-label': `${label} (${unit})`, 'aria-describedby': `ig-help-${name}` });
        const node = el('label', { class: 'ig-field ig-setting-row' },
            el('span', {}, label, el('small', { id: `ig-help-${name}` }, detail)),
            el('span', { class: 'ig-setting-value' }, input, unit));
        return { input, node };
    }

    function toggleSetting(config, name, label, detail) {
        const input = el('input', { type: 'checkbox', name, checked: config[name],
            'aria-label': label, 'aria-describedby': `ig-help-${name}` });
        const node = el('label', { class: 'ig-field ig-setting-row ig-setting-toggle' },
            input, el('span', {}, label, el('small', { id: `ig-help-${name}` }, detail)));
        return { input, node };
    }

    function optionForm(section, ...options) {
        const read = data => Object.fromEntries(options.map(({ input, name }) => {
            if (name) return [name, data.getAll(name)];
            return [input.name, input.type === 'checkbox' ? input.checked : input.valueAsNumber];
        }));
        return settingsForm(section, read, ...options.map(option => option.node));
    }

    function imageSettings(config) {
        const form = optionForm('images',
            numberSetting(config, 'image_max_mib', 'Maximum image size', 'MiB', 1, 30, 'Per JPEG, PNG or WebP file.'),
            numberSetting(config, 'image_max_mp', 'Maximum resolution', 'MP', 1, 40, 'Width × height in millions of pixels. Each side is limited to 16,383 pixels.'),
            numberSetting(config, 'image_quality', 'JPEG and WebP quality', '%', 60, 100, 'Higher quality uses more storage.'),
            toggleSetting(config, 'retain_originals', 'Keep a private copy of new originals',
                'Originals may include location and device data. Keeping them uses extra storage. Turning this off affects future uploads only.'));
        form.prepend(el('p', { class: 'ig-help' }, 'The gallery re-encodes new images for viewing and download, removing GPS, device, author and comment metadata.'));
        return form;
    }

    function videoSettings(config) {
        const short = numberSetting(config, 'video_max_height', 'Maximum short side', 'px', 240, 2160, '');
        const form = optionForm('videos',
            numberSetting(config, 'video_max_mib', 'Maximum video size', 'MiB', 1, 90, 'Per MP4 or WebM file.'),
            numberSetting(config, 'video_max_seconds', 'Maximum duration', 'sec', 1, 3600, 'Up to one hour per video.'),
            short);
        function updateResolution() {
            short.node.querySelector('small').textContent = short.input.validity.valid
                ? `Up to ${videoResolution(short.input.valueAsNumber)}, landscape or portrait.`
                : 'Choose 240–2160 pixels.';
        }
        short.input.addEventListener('input', updateResolution);
        form.addEventListener('saved', updateResolution);
        updateResolution();
        return form;
    }

    function externalSettings(config) {
        const sources = el('fieldset', { class: 'ig-providers' }, el('legend', {}, 'External video providers'),
            el('p', { class: 'ig-help' }, 'Unchecking a provider blocks new links, thumbnails and embedded players. Existing direct links stay available.'),
            el('div', { class: 'ig-roles' }, ...Object.entries(providers).map(([id, label]) =>
                el('label', { class: 'ig-role' }, el('input', { type: 'checkbox', name: 'video_providers',
                    value: id, checked: config.video_providers.includes(id) }), label))));
        return optionForm('external',
            toggleSetting(config, 'external_links', 'Allow new video links', 'Contributors can submit links from the providers selected below.'),
            toggleSetting(config, 'external_thumbnails', 'Load YouTube thumbnails',
                'When enabled, browsing a gallery can share the viewer’s IP address with YouTube. Otherwise the gallery shows a local icon.'),
            toggleSetting(config, 'external_players', 'Offer embedded players',
                'YouTube and Vimeo load only when a viewer clicks to load the player. Turn off to show direct links only.'),
            { name: 'video_providers', node: sources });
    }

    function limitSettings(config) {
        const warning = numberSetting(config, 'warn_percent', 'Disk usage warning', '%', 1, 98, 'Warn administrators when disk usage reaches this level.');
        const stop = numberSetting(config, 'stop_percent', 'Stop uploads', '%', 2, 99, 'Set above the warning level.');
        const form = optionForm('limits',
            numberSetting(config, 'uploads_minute', 'Uploads per minute', 'items', 1, 500, 'Per contributor.'),
            numberSetting(config, 'uploads_day', 'Uploads per 24 hours', 'items', 1, 10000, 'Per contributor, over a rolling day.'),
            numberSetting(config, 'upload_mib_day', 'Upload volume per 24 hours', 'MiB', 1, 1048576, 'Combined file size per contributor.'),
            numberSetting(config, 'storage_mib_user', 'Storage per contributor', 'MiB', 0, 1048576, 'Recycled items count until permanently removed. Set to 0 for unlimited storage.'),
            numberSetting(config, 'video_jobs', 'Concurrent video jobs', 'jobs', 1, 8, 'Maximum across the gallery.'),
            numberSetting(config, 'reserve_mib', 'Minimum free disk space', 'MiB', 512, 1048576, 'Keep this much space free even below the stop threshold.'),
            warning, stop);
        function updateMinimum() {
            stop.input.min = warning.input.validity.valid ? warning.input.valueAsNumber + 1 : 2;
        }
        warning.input.addEventListener('input', updateMinimum);
        form.addEventListener('saved', updateMinimum);
        updateMinimum();
        return form;
    }

    function securitySettings(config, system) {
        const scan = toggleSetting(config, 'scan_uploads', 'Require malware scanning',
            'Scan new file uploads with ClamAV. Files are rejected if the scan fails or the scanner is unavailable.');
        if (!system.scanner && !config.scan_uploads) scan.input.disabled = true;
        const form = optionForm('security',
            scan,
            toggleSetting(config, 'security_alerts', 'Show security notices',
                'Alert site administrators in Gallery settings about storage, scanner failures and repeated blocked actions.'),
            numberSetting(config, 'audit_days', 'Activity log retention', 'days', 1, 365,
                'Older entries are removed automatically. Shortening this period can permanently remove history.'));
        form.prepend(el('p', { class: system.scanner ? 'ig-system-ready' : 'ig-system-alert' },
            system.scanner ? 'ClamAV scanner available.' : 'Install a trusted local ClamAV scanner and reload this page to enable scanning. Required scans block file uploads while the scanner is unavailable.'));
        return form;
    }

    function recoverySettings(config) {
        const grace = numberSetting(config, 'grace_hours', 'Uploader deletion window', 'hours', 0, 8760,
            'Time after upload to delete unprotected media. Set to 0 to require a removal request immediately.');
        const retention = numberSetting(config, 'retention_days', 'Recycle Bin retention', 'days', 1, 365,
            'Applies to media and albums moved to the bin after you save. Existing deadlines stay the same.');
        const warning = numberSetting(config, 'warning_hours', 'Expiry warning', 'hours', 0, 8759,
            'How long before expiry to warn users. Choose less than the retention period or 0 to turn warnings off.');
        function updateWarningMaximum() {
            const days = retention.input.valueAsNumber;
            warning.input.max = days >= 1 ? Math.min(8759, days * 24 - 1) : 8759;
        }
        retention.input.addEventListener('input', updateWarningMaximum);
        updateWarningMaximum();
        const form = settingsForm('recovery', () => ({
            grace_hours: grace.input.valueAsNumber, retention_days: retention.input.valueAsNumber,
            warning_hours: warning.input.valueAsNumber,
        }), grace.node, retention.node, warning.node);
        form.addEventListener('saved', updateWarningMaximum);
        return form;
    }

    function settingsForm(section, read, ...fields) {
        const submit = el('button', { type: 'submit', class: 'ig-button ig-primary' }, 'Save changes');
        const result = el('span', { role: 'status', class: 'ig-save-result' });
        const form = el('form', { class: 'ig-settings-form', autocomplete: 'off' },
            ...fields, el('div', { class: 'ig-actions' }, submit, result));
        const inputs = [...form.querySelectorAll('input:not([type="hidden"])')];
        form.addEventListener('input', () => {
            const dirty = inputs.some(input => input.type === 'checkbox'
                ? input.checked !== input.defaultChecked : input.value !== input.defaultValue);
            result.classList.remove('ig-saved');
            notify(dirty ? 'Unsaved changes' : '', false, result);
            document.getElementById(`ig-tab-${section}`).classList.toggle('ig-unsaved', dirty);
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submit.disabled) return;
            const values = read(new FormData(form));
            if (values == null) return;
            const payload = { section, ...values };
            // All sections update one stored map. Only allow one save at a time.
            const saves = root.querySelectorAll('.ig-settings-form button[type="submit"]');
            saves.forEach(control => { control.disabled = true; });
            const editable = inputs.filter(input => !input.disabled);
            editable.forEach(input => { input.disabled = true; });
            result.classList.remove('ig-saved');
            notify('Saving…', false, result);
            try {
                const saved = await api('/settings', payload);
                // Leave edits in other panels untouched when the API returns the full map.
                for (const input of inputs) {
                    if (input.type === 'checkbox') {
                        const value = input.name === 'video_providers' ? input.value : Number(input.value);
                        const setting = saved[input.name];
                        input.defaultChecked = input.checked = Array.isArray(setting) ? setting.includes(value) : setting;
                    } else {
                        input.defaultValue = input.value = saved[input.name];
                    }
                }
                form.dispatchEvent(new CustomEvent('saved', { bubbles: true, detail: saved }));
                document.getElementById(`ig-tab-${section}`).classList.remove('ig-unsaved');
                result.classList.add('ig-saved');
                notify('Changes saved.', false, result);
            } catch (error) {
                notify(error.message, true, result);
            } finally {
                editable.forEach(input => { input.disabled = false; });
                saves.forEach(control => { control.disabled = false; });
            }
        });
        return form;
    }

    function diskAlert({ warning, stopped }) {
        if (!warning && !stopped) return null;
        return el('p', { class: 'ig-system-alert', role: 'status' },
            stopped ? 'Uploads blocked by disk limits. Free up space or review ' : 'Disk usage has reached the warning level. Review ',
            el('a', { href: '#limits' }, 'resource limits'), '.');
    }

    function systemWarnings(system, config) {
        const used = system.total_mib > 0 && system.free_mib != null ? 100 * (1 - system.free_mib / system.total_mib) : null;
        return el('div', { class: 'ig-system-warnings' },
            used == null ? el('p', { class: 'ig-system-alert' }, 'Disk capacity unavailable. Uploads may be blocked.') :
                diskAlert({ warning: used >= config.warn_percent,
                    stopped: used >= config.stop_percent || system.free_mib < config.reserve_mib }),
            !system.scanner ? el('p', { class: 'ig-system-alert' },
                config.scan_uploads ? 'Required scanner unavailable. File uploads are blocked.' : 'ClamAV unavailable. File uploads are not scanned.') : null,
            system.upload_mib != null && system.upload_mib < Math.max(config.image_max_mib, system.ffmpeg ? config.video_max_mib : 0)
                ? el('p', { class: 'ig-system-alert' }, 'The PHP upload limit is lower than a configured file limit.') : null);
    }

    function systemSettings(system, config) {
        const { enabled, initialized, existing } = system;
        const stateLabel = enabled ? 'Active' : initialized ? 'Paused' : 'Setup required';
        const actionLabel = enabled ? 'Pause gallery' : initialized ? 'Resume gallery' : 'Enable gallery';
        const problem = system.error || (!enabled && !system.can_enable
            ? 'Check that SQLite and GD are available and BookStack can write to the storage folder.' : null);
        const result = el('p', { class: 'ig-save-result', role: 'status', hidden: true });
        const toggle = button(actionLabel, null, changeState, enabled ? 'ig-danger' : 'ig-primary');
        toggle.disabled = !enabled && !system.can_enable;

        async function changeState() {
            const prompts = [];
            if (enabled) prompts.push('Pause the gallery for everyone? Media, albums and settings will be kept.');
            if (root.querySelector('.ig-unsaved')) prompts.push('Reloading settings will discard unsaved changes. Continue?');
            if (prompts.length && !window.confirm(prompts.join('\n\n'))) return;
            toggle.disabled = true;
            notify(enabled ? 'Pausing gallery…' : 'Preparing gallery storage…', false, result);
            try {
                const saved = await api('/system', { action: enabled ? 'pause' : 'enable' });
                if (saved.enabled === enabled) throw new Error(saved.error || 'The gallery status did not change.');
                // BookStack renders the gallery link and session permissions with the page.
                history.replaceState(history.state, '', saved.enabled ? '#access' : '#system');
                location.reload();
            } catch (error) {
                notify(error.message, true, result);
                toggle.disabled = false;
            }
        }

        const storage = initialized && !existing ? 'Restore the original catalog and media folder here.' : existing
            ? enabled ? 'The gallery uses the existing catalog and media folder.' : 'Enabling the gallery reuses the existing catalog and media folder.'
            : 'Enabling the gallery automatically creates the catalog and media folder here.';
        const size = mib => mib == null ? 'Unknown' : `${mib.toLocaleString()} MiB`;
        const detail = (label, value) => el('div', {}, el('dt', {}, label), el('dd', {}, value));
        const check = (label, available) => detail(label, el('span', {
            class: available ? 'ig-system-ready' : 'ig-system-missing',
        }, available ? 'Available' : 'Unavailable'));
        return el('div', { class: 'ig-system' },
            el('div', { class: 'ig-system-header' },
                el('strong', { class: enabled ? 'ig-system-ready' : '' }, stateLabel),
                el('span', { class: 'ig-help' }, `Version ${system.version} · Schema ${system.schema}`)),
            el('p', {}, 'The gallery uses your BookStack session and role permissions. ',
                enabled ? el('a', { href: '#access' }, 'Review access & roles') : 'Review access and roles after enabling it.'),
            el('div', { class: 'ig-actions' }, toggle, result),
            problem ? el('p', { class: 'ig-save-result ig-error', role: 'alert' }, problem) : null,
            el('section', {}, el('h3', {}, 'Storage'), el('p', {}, storage),
                el('div', { class: 'ig-system-path', dir: 'ltr' }, system.path),
                el('p', { class: 'ig-help' }, 'Include this entire folder and the BookStack database in your backups.')),
            el('section', {}, el('h3', {}, 'Server checks'),
                systemWarnings(system, config),
                el('dl', { class: 'ig-system-checks' },
                    detail('Free space', size(system.free_mib)), detail('Disk capacity', size(system.total_mib)),
                    detail('PHP upload limit', size(system.upload_mib)), check('SQLite', system.sqlite),
                    check('GD', system.gd), check('Video tools', system.ffmpeg), check('ClamAV', system.scanner)),
                !system.ffmpeg ? el('p', { class: 'ig-help' },
                    'Video file uploads require FFmpeg, ffprobe and prlimit.') : null));
    }

    function storageSize(bytes) {
        if (!bytes) return '0 B';
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        const power = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
        return `${(bytes / 1024 ** power).toLocaleString(undefined, { maximumFractionDigits: 2 })} ${units[power]}`;
    }

    function usageReport({ disk, users, totals }, config) {
        const userLimit = config.storage_mib_user * 1048576;
        const row = (label, usage, over = false) => el('tr', {},
            el('th', { scope: 'row' }, label),
            el('td', {}, usage.items.toLocaleString()),
            el('td', {}, storageSize(usage.bytes), over ? el('strong', { class: 'ig-limit-reached' }, 'Quota reached') : null),
            el('td', {}, storageSize(usage.recycled_bytes)));
        const table = el('table', { class: 'ig-usage-table', 'aria-label': 'Gallery storage by contributor' },
            el('thead', {}, el('tr', {}, ...['Contributor', 'Items', 'Size', 'In bin'].map(label => el('th', { scope: 'col' }, label)))),
            el('tbody', {}, ...users.map(user => row(`${user.author || 'Unknown'} (#${user.owner_id})`, user,
                userLimit > 0 && user.bytes >= userLimit))),
            el('tfoot', {}, row('Total', totals)));
        return el('div', { class: 'ig-system' },
            el('section', {}, el('h3', {}, 'Disk usage'), diskAlert(disk),
                el('p', {}, `${disk.used_percent}% used · ${storageSize(disk.free_bytes)} free of ${storageSize(disk.total_bytes)}`),
                el('progress', { value: disk.used_percent, max: 100, 'aria-label': 'Disk space used' }),
                el('p', { class: 'ig-help' }, `${storageSize(disk.reserved_bytes)} reserved for pending uploads · Minimum free space ${storageSize(config.reserve_mib * 1048576)}`),
                el('p', { class: 'ig-help' }, `Warn at ${config.warn_percent}% · Stop at ${config.stop_percent}% · `,
                    el('a', { href: '#limits' }, 'Resource limits'))),
            el('section', {}, el('h3', {}, 'Gallery storage'),
                el('p', {}, `Per contributor · ${userLimit ? storageSize(userLimit) : 'Unlimited'}`),
                el('p', { class: 'ig-help' }, 'Sizes include recycled items. Duplicate uploads count separately, even when they share the same file on disk.'),
                table));
    }

    function activityReport(events) {
        const denials = new Map();
        const rows = events.map(event => {
            const blocked = ['Access denied', 'Upload blocked'].includes(event.action);
            if (blocked) denials.set(event.actor_id, (denials.get(event.actor_id) || 0) + 1);
            return el('li', {}, el('div', { class: 'ig-system-header' },
                el('strong', { class: blocked ? 'ig-limit-reached' : '' }, event.action),
                el('time', { class: 'ig-help', datetime: event.created_at }, deadline(event.created_at))),
                el('p', {}, event.actor_name || 'Unknown', event.actor_id ? ` (#${event.actor_id})` : null,
                    event.target ? ` · ${event.target}` : null),
                event.details ? el('p', { class: 'ig-help' }, event.details) : null);
        });
        const repeated = [...denials].filter(([, count]) => count > 1).map(([id, count]) => `#${id} (${count})`);
        return el('div', {},
            repeated.length ? el('p', { class: 'ig-system-alert' },
                `Repeated denials in the entries shown for ${repeated.join(', ')}. Check permissions and upload limits.`) : null,
            rows.length ? el('ol', { class: 'ig-activity' }, ...rows) : el('p', { class: 'ig-help' }, 'No activity recorded.'));
    }

    function settingsReport(section, config) {
        const result = el('p', { class: 'ig-save-result', role: 'status' });
        const body = el('div');
        const refresh = button('Refresh', 'restore', () => load());
        const more = button('Show older entries', null, () => load(events.at(-1).id));
        more.hidden = true;
        const node = el('div', { class: 'ig-system' }, el('div', { class: 'ig-actions' }, refresh, result), body,
            el('div', { class: 'ig-actions' }, more));
        let events = [];
        async function load(before) {
            if (refresh.disabled) return;
            refresh.disabled = more.disabled = true;
            notify('Loading…', false, result);
            try {
                const data = await api(`/${section}` + (before ? `?before=${encodeURIComponent(before)}` : ''));
                if (section === 'activity') {
                    events = before ? events.concat(data.events) : data.events;
                    body.replaceChildren(activityReport(events));
                    more.hidden = !data.more;
                    notify(`${events.length} ${events.length === 1 ? 'entry' : 'entries'} shown · ${config.audit_days} ${config.audit_days === 1 ? 'day' : 'days'} retained`, false, result);
                } else {
                    body.replaceChildren(usageReport(data, config));
                    notify('', false, result);
                }
            } catch (error) {
                notify(error.message, true, result);
            } finally {
                refresh.disabled = more.disabled = false;
            }
        }
        return { node, load };
    }

    async function showSettings() {
        root.replaceChildren(el('p', { class: 'ig-loading', role: 'status' }, 'Loading gallery settings…'));
        try {
            const [config, system] = await Promise.all([api('/settings'), api('/system')]);
            const tags = system.enabled ? tagManagement(config.roles) : null;
            const usage = actor.site_admin && system.initialized ? settingsReport('usage', config) : null;
            const activity = actor.site_admin && system.initialized ? settingsReport('activity', config) : null;
            const lookup = actor.site_admin ? permissionLookup() : null;
            const access = actor.site_admin ? roleSettings(config, 'access',
                'Publishing and moderation require membership. Permissions can come from different roles.', accessRights) : null;
            const albums = actor.site_admin ? roleSettings(config, 'albums',
                'These permissions require gallery membership. Public albums also require publishing rights.', albumRights) : null;
            const categories = actor.site_admin ? [
                ['system', 'System & storage', 'settings', systemSettings(system, config)],
                ['access', 'Access & roles', 'user', el('div', {}, access.node, lookup.node)],
                ['albums', 'Albums', 'album', albums.node],
                ['images', 'Images & metadata', 'image', imageSettings(config)],
                ['videos', 'Videos', 'video', videoSettings(config)],
                ['external', 'External content', 'play', externalSettings(config)],
                ['limits', 'Resource limits', 'settings', limitSettings(config)],
                ['security', 'Security', 'review', securitySettings(config, system)],
                ['recovery', 'Removal & recovery', 'restore', recoverySettings(config)],
            ] : [];
            categories.push(['tags', 'Tags & categories', 'tag', tags?.node ?? el('p', {},
                actor.site_admin ? 'To manage tags and categories, enable the gallery in ' : 'Tag management is unavailable while the gallery is inactive.',
                actor.site_admin ? el('a', { href: '#system' }, 'System & storage') : null)]);
            if (usage) categories.push(['usage', 'Storage usage', 'grid', usage.node]);
            if (activity) categories.push(['activity', 'Activity log', 'restore', activity.node]);
            const menu = el('div', { class: 'ig-settings-menu', role: 'tablist',
                'aria-label': 'Gallery settings', 'aria-orientation': 'vertical' });
            const panels = categories.map(([key, label, glyph, editor], index) => {
                const tab = el('button', { type: 'button', role: 'tab', id: `ig-tab-${key}`,
                    'aria-controls': `ig-panel-${key}` }, icon(glyph), label);
                tab.addEventListener('click', () => activate(index));
                tab.addEventListener('keydown', event => {
                    const count = categories.length;
                    const next = (index + 1) % count;
                    const previous = (index + count - 1) % count;
                    const target = { ArrowUp: previous, ArrowDown: next, ArrowLeft: previous,
                        ArrowRight: next, Home: 0, End: count - 1 }[event.key];
                    if (target == null) return;
                    event.preventDefault();
                    activate(target);
                    menu.children[target].focus();
                });
                menu.append(tab);
                return el('section', { class: 'ig-settings-panel', role: 'tabpanel', id: `ig-panel-${key}`,
                    'aria-labelledby': tab.id }, el('h2', {}, label), editor);
            });
            let tagsLoaded = false;
            function activate(index, updateHash = true) {
                panels.forEach((panel, i) => {
                    panel.hidden = i !== index;
                    menu.children[i].tabIndex = i === index ? 0 : -1;
                    menu.children[i].setAttribute('aria-selected', String(i === index));
                });
                const key = categories[index][0];
                if (updateHash) history.replaceState(history.state, '', `#${key}`);
                if (key === 'usage') usage.load();
                if (key === 'activity') activity.load();
                if (key === 'tags' && tags && !tagsLoaded) {
                    tagsLoaded = true;
                    tags.load();
                }
            }
            function fromHash() {
                const requested = location.hash.slice(1) || (system.enabled ? 'access' : 'system');
                const index = categories.findIndex(([key]) => key === requested);
                activate(Math.max(0, index), false);
            }
            const settings = el('div', { class: 'ig-settings' }, menu, ...panels);
            const alerts = el('div', { class: 'ig-system-warnings', role: 'status' });
            function refreshAlerts() {
                alerts.replaceChildren();
                if (!actor.site_admin || !config.security_alerts || !system.initialized) return;
                const messages = [];
                if (system.recent_blocks >= 3) messages.push(el('a', { href: '#activity' },
                    `${system.recent_blocks} blocked actions logged within the past hour`));
                if (config.scan_uploads && !system.scanner) messages.push(el('a', { href: '#security' },
                    'Required scanner unavailable. File uploads blocked.'));
                if (system.total_mib && system.free_mib != null) {
                    const used = 100 * (1 - system.free_mib / system.total_mib);
                    if (used >= config.warn_percent || system.free_mib < config.reserve_mib) {
                        messages.push(el('a', { href: '#usage' }, 'Review low disk space'));
                    }
                }
                if (messages.length) alerts.append(el('div', { class: 'ig-system-alert' },
                    ...messages.map(message => el('div', {}, message))));
            }
            settings.addEventListener('saved', event => {
                Object.assign(config, event.detail);
                access?.refresh();
                albums?.refresh();
                if (event.target === access?.node || event.target === albums?.node) lookup.reset();
                settings.querySelector('.ig-system-warnings')?.replaceWith(systemWarnings(system, config));
                refreshAlerts();
            });
            refreshAlerts();
            root.replaceChildren(alerts, settings);
            new ResizeObserver(() => {
                const vertical = getComputedStyle(menu).flexDirection === 'column';
                menu.setAttribute('aria-orientation', vertical ? 'vertical' : 'horizontal');
            }).observe(menu);
            fromHash();
            window.addEventListener('hashchange', fromHash);
        } catch (error) {
            root.replaceChildren(emptyState('settings', 'Couldn’t load settings', error.message,
                button('Try again', null, showSettings)));
        }
    }

    if (root.dataset.mode === 'settings') {
        if (actor.admin) showSettings();
        return;
    }

    root.append(el('div', { class: 'ig-shell' },
        el('div', { class: 'ig-heading' }, el('h1', {}, 'Media Gallery')),
        nav, recoveryWarning, notice, content,
    ));
    for (const [key, [label, glyph]] of Object.entries(sections)) {
        if (!permitted(key)) continue;
        const tab = button(label, glyph, () => selectSection(key), key === 'upload' ? 'ig-nav-upload' : '');
        tabs.set(key, tab);
        nav.append(tab);
    }
    if (actor.admin && root.dataset.settingsUrl) {
        nav.append(el('a', { class: 'ig-button', href: root.dataset.settingsUrl }, icon('settings'), 'Settings'));
    }

    const requestedAlbum = new URLSearchParams(window.location.search).get('album');
    if (requestedAlbum) selectSection('albums', false, requestedAlbum);
    else selectSection('explore');
    refreshRecoveryWarnings();
})();
