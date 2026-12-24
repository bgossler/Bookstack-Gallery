// Run with node tests/gallery_ui.cjs. Set PLAYWRIGHT_CHANNEL=msedge to use installed Edge.
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const assets = path.join(__dirname, '../module/assets');
const origin = 'https://gallery.test';
const roles = [{ id: 1, name: 'Site operators', is_admin: true }, { id: 2, name: 'Editors' },
    { id: 3, name: 'Readers', is_default: true }];
const defaults = {
    roles, member: [2], publish: [], manager: [], gallery_admin: [], create_album: [], create_subalbum: [], delete_album: [],
    independent_approval: false, grace_hours: 24, retention_days: 10, warning_hours: 48,
    image_max_mib: 10, image_max_mp: 24, image_quality: 92, retain_originals: false,
    video_max_mib: 64, video_max_seconds: 600, video_max_height: 1080,
    video_providers: ['youtube', 'vimeo'], external_links: true, external_thumbnails: false, external_players: true,
    uploads_minute: 20, uploads_day: 250, upload_mib_day: 1024, storage_mib_user: 0,
    video_jobs: 2, reserve_mib: 5120, warn_percent: 80, stop_percent: 90,
    scan_uploads: false, security_alerts: true, audit_days: 90,
};
const video = {
    id: 'sample', kind: 'link', title: 'Sample', status: 'published', provider: 'youtube',
    url: 'https://www.youtube.com/watch?v=0123456789a',
    thumbnail_url: 'https://i.ytimg.com/vi/0123456789a/hqdefault.jpg',
    embed_url: 'https://www.youtube-nocookie.com/embed/0123456789a',
};
const problems = [];

async function open(browser, actor, mode = 'settings', item = video, initialSystem = {}) {
    const page = await browser.newPage({ serviceWorkers: 'block' });
    page.setDefaultTimeout(5000);
    page.on('pageerror', error => problems.push(error.message));
    const requests = [], posts = [], remote = [];
    const settings = actor.site_admin ? { ...defaults } : { roles };
    const system = { enabled: true, initialized: true, existing: true, can_enable: true, scanner: true, ffmpeg: true,
        free_mib: 8000, total_mib: 20000, recent_blocks: 4, ...initialSystem };
    const totals = { items: 1, bytes: 1048576, recycled_bytes: 0 };
    const event = { actor_name: 'Editor', actor_id: 2, action: 'Access denied', created_at: '2026-01-01T00:00:00Z' };
    const mocks = {
        '/settings': settings, '/system': system, '/tags': { tags: [] }, '/items': { items: [item], total: 1 },
        '/recovery': {}, '/albums': { albums: [] },
        '/usage': { totals, users: [{ ...totals, owner_id: 2, author: 'Editor' }],
            disk: { free_bytes: 1048576, total_bytes: 10485760, used_percent: 90, stopped: true } },
        '/activity': { events: [{ ...event, id: 2 }], more: true },
        '/activity?before=2': { events: [{ ...event, id: 1 }], more: false },
    };
    // Serve the page and all responses locally. Never pass a request through.
    await page.context().route('**/*', route => {
        const req = route.request(), url = new URL(req.url());
        if (url.origin !== origin) {
            remote.push(req.url());
            return route.fulfill({ contentType: 'text/html', body: '' });
        }
        if (url.pathname === '/') {
            // Serve the complete page again after a system change triggers a reload.
            const data = JSON.stringify(actor).replaceAll('&', '&amp;').replaceAll('"', '&quot;');
            return route.fulfill({ contentType: 'text/html', body: `<!doctype html><html class="dark-mode">
                <head><meta charset="utf-8"><link rel="stylesheet" href="/gallery.css"></head><body>
                <div id="ig-gallery" data-base="/" data-actor="${data}" data-mode="${mode}"></div>
                <script src="/gallery.js"></script></body></html>` });
        }
        if (url.pathname === '/gallery.js' || url.pathname === '/gallery.css') {
            return route.fulfill({ path: path.join(assets, url.pathname.slice(1)) });
        }
        const key = url.pathname + (url.pathname === '/activity' ? url.search : '');
        requests.push(key);
        if (!system.enabled && system.initialized && key !== '/system') {
            problems.push('Request while disabled: ' + key);
            return route.abort();
        }
        if (key === '/system' && req.method() === 'POST') {
            const payload = req.postDataJSON();
            posts.push(payload);
            system.enabled = payload.action === 'enable';
            system.initialized = system.existing = true;
        } else if (key === '/settings' && req.method() === 'POST') {
            const payload = req.postDataJSON();
            posts.push(payload);
            const { section, confirm_default_role, ...changes } = payload;
            Object.assign(settings, changes);
        } else if (key === '/items' && req.method() === 'POST') {
            return route.fulfill({ json: { item } });
        } else if (key === '/items/sample/decision' && req.method() === 'POST') {
            posts.push(req.postDataJSON());
            if (posts.length === 1) return route.fulfill({ status: 409, json: { error: 'Review unavailable.' } });
            return route.fulfill({ json: { item } });
        } else if (!mocks[key] || req.method() !== 'GET') {
            problems.push(req.method() + ' ' + key);
            return route.abort();
        }
        return route.fulfill({ json: mocks[key] });
    });
    await page.goto(origin + (actor.admin && !actor.site_admin ? '/#security' : '/'));
    return { page, posts, requests, remote };
}

async function systemControls(browser) {
    const actor = { admin: true, site_admin: true };
    const { page, posts, requests } = await open(browser, actor);
    await page.getByRole('checkbox', { name: 'Require independent approval' }).check();
    await page.getByRole('tab', { name: 'System & storage' }).click();
    const disable = page.getByRole('button', { name: 'Disable Gallery', exact: true });
    let prompt;
    page.once('dialog', dialog => {
        prompt = dialog.message();
        return dialog.dismiss();
    });
    await disable.click();
    assert.match(prompt, /Media, albums and settings will be kept/);
    assert.match(prompt, /unsaved changes/);
    assert.deepEqual(posts, []);
    requests.length = 0;
    page.once('dialog', dialog => dialog.accept());
    await Promise.all([page.waitForEvent('load'), disable.click()]);
    await page.getByText('Disabled', { exact: true }).waitFor();
    assert.deepEqual(posts, [{ action: 'disable' }]);
    assert.deepEqual(requests, ['/system', '/system']);
    assert.equal(new URL(page.url()).hash, '#system');
    requests.length = 0;
    await page.goto(origin + '/?direct#access');
    const enable = page.getByRole('button', { name: 'Re-enable Gallery' });
    await enable.waitFor();
    assert.equal(new URL(page.url()).hash, '#system');
    assert.deepEqual(requests, ['/system']);
    assert.deepEqual(await page.getByRole('tab').allTextContents(), ['System & storage']);
    assert.equal(await page.locator('#ig-panel-access, .ig-settings-form, #ig-gallery a').count(), 0);
    requests.length = 0;
    await Promise.all([page.waitForEvent('load'), enable.click()]);
    await page.getByRole('heading', { name: 'Access & roles' }).waitFor();
    assert.deepEqual(posts, [{ action: 'disable' }, { action: 'enable' }]);
    assert.deepEqual(requests, ['/system', '/system', '/settings']);
    assert.equal(new URL(page.url()).hash, '#access');
    await page.close();

    const fresh = await open(browser, actor, 'settings', video, { enabled: false, initialized: false, existing: false });
    await fresh.page.getByText('Setup required').waitFor();
    assert.equal(await fresh.page.getByRole('button', { name: 'Enable gallery', exact: true }).isEnabled(), true);
    assert.equal(await fresh.page.getByRole('tab', { name: 'Access & roles' }).count(), 1);
    assert.deepEqual(fresh.requests, ['/system', '/settings']);
    await fresh.page.close();
}

async function admin(browser) {
    const { page, posts, requests } = await open(browser, { admin: true, site_admin: true });
    const save = async (section, fields) => {
        await page.locator('#ig-tab-' + section).click();
        const panel = page.locator('#ig-panel-' + section);
        for (const [key, value] of Object.entries(fields)) {
            const input = panel.locator('input[name="' + key + '"]');
            if (typeof value === 'number') await input.fill(String(value));
            if (typeof value === 'boolean') await input.setChecked(value);
        }
        await panel.getByRole('button', { name: 'Save changes' }).click();
        await panel.getByText('Changes saved.').waitFor();
        assert.deepEqual(posts.shift(), { section, ...fields });
    };
    await page.getByRole('checkbox', { name: 'Editors — Gallery manager' }).check();
    assert.equal(await page.getByRole('checkbox', { name: 'Require independent approval' }).isChecked(), false);
    await save('access', { member: [2], publish: [], manager: [], gallery_admin: [2], independent_approval: true });
    await save('images', { image_max_mib: 15, image_max_mp: 32, image_quality: 86, retain_originals: true });
    await save('videos', { video_max_mib: 75, video_max_seconds: 300, video_max_height: 720 });
    await page.locator('#ig-tab-external').click();
    await page.getByRole('checkbox', { name: 'Vimeo', exact: true }).uncheck();
    await save('external', { external_links: false, external_players: false, external_thumbnails: true, video_providers: ['youtube'] });
    const alert = page.getByRole('link', { name: /4 blocked actions/ });
    await alert.waitFor();
    await save('security', { scan_uploads: true, security_alerts: false, audit_days: 30 });
    assert.equal(await alert.count(), 0);
    await page.setViewportSize({ width: 375, height: 760 });
    await save('limits', { uploads_minute: 5, uploads_day: 100, upload_mib_day: 200, storage_mib_user: 1048576,
        video_jobs: 3, reserve_mib: 2048, warn_percent: 70, stop_percent: 85 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    assert(!requests.some(key => key === '/usage' || key === '/activity'));
    await page.locator('#ig-tab-usage').click();
    await page.getByText(/Uploads blocked by disk limits/).waitFor();
    await page.locator('#ig-tab-activity').click();
    await page.getByRole('button', { name: 'Show older entries' }).click();
    await page.getByText(/Repeated denials/).waitFor();
    assert.equal(await page.locator('.ig-activity li').count(), 2);
    await page.close();
}

async function delegated(browser) {
    const { page, requests } = await open(browser, { admin: true, site_admin: false });
    await page.getByRole('heading', { name: 'Create a tag' }).waitFor();
    assert.deepEqual(await page.getByRole('tab').allTextContents(), ['Tags & categories']);
    assert.equal(await page.locator('.ig-settings-form').count(), 0);
    assert.equal(await page.locator('[name="independent_approval"]').count(), 0);
    assert.deepEqual(requests.sort(), ['/settings', '/system', '/tags']);
    await page.close();
}

async function permissions(browser) {
    const { page, requests, posts } = await open(browser, { admin: true, site_admin: true });
    const access = page.locator('#ig-panel-access');
    await access.getByText(/settings-manage.*automatically a site admin/).waitFor();
    assert.equal(await access.getByText('Effective permissions by user').count(), 0);
    assert.equal(await access.getByRole('searchbox').count(), 0);
    assert.equal(await access.getByRole('button', { name: 'Check access' }).count(), 0);
    const operator = access.getByRole('row').filter({ hasText: 'Site operators' });
    await operator.getByText('Site admin', { exact: true }).waitFor();
    assert.equal(await operator.getByRole('checkbox').count(), 1);
    assert.equal(await operator.getByRole('checkbox', { name: 'Site operators — Publish' }).isChecked(), false);
    assert(!requests.some(key => key.startsWith('/permissions')));
    await page.setViewportSize({ width: 375, height: 760 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);

    const dialogs = [];
    let accept = false;
    page.on('dialog', async dialog => {
        dialogs.push(dialog.message());
        await (accept ? dialog.accept() : dialog.dismiss());
    });
    const save = async panel => {
        await panel.getByRole('button', { name: 'Save changes' }).click();
        await panel.getByText('Changes saved.').waitFor();
        return posts.shift();
    };
    const member = access.getByRole('checkbox', { name: 'Readers — Member' });
    const warning = access.locator('.ig-system-alert');
    await member.check();
    assert.equal(await warning.isVisible(), false);
    assert.deepEqual((await save(access)).member, [2, 3]);
    await member.uncheck();
    await save(access);
    assert.deepEqual(dialogs, []);
    await page.locator('#ig-tab-albums').click();
    const albums = page.locator('#ig-panel-albums');
    await albums.getByRole('checkbox', { name: 'Readers — Top level' }).check();
    await albums.locator('.ig-system-alert').filter({ hasText: 'Create albums' }).waitFor();
    await albums.getByRole('button', { name: 'Save changes' }).click();
    assert.match(dialogs.shift(), /Readers.*Create albums/);
    assert.equal(posts.length, 0);
    accept = true;
    assert.deepEqual(await save(albums), { section: 'albums', create_album: [3], create_subalbum: [], delete_album: [], confirm_default_role: 3 });
    assert.equal(dialogs.length, 1);
    await page.locator('#ig-tab-access').click();
    await warning.waitFor();
    await member.check();
    assert.equal((await save(access)).confirm_default_role, 3);
    await access.getByRole('checkbox', { name: 'Readers — Gallery manager' }).check();
    await access.getByRole('checkbox', { name: 'Readers — Publish' }).check();
    assert.match(await warning.innerText(), /Publish, Gallery manager/);
    assert.equal((await save(access)).confirm_default_role, 3);
    assert.equal(dialogs.length, 3);
    await access.getByRole('checkbox', { name: 'Readers — Publish' }).uncheck();
    assert.equal((await save(access)).confirm_default_role, undefined);
    assert.equal(dialogs.length, 3);
    await page.close();
}

async function publisher(browser, canApprove) {
    const { page, posts } = await open(browser, { member: true, publish: true, independent_approval: true,
        external_links: true, video_providers: ['youtube'] }, 'gallery', { ...video, status: 'pending', can_approve: canApprove });
    await page.getByRole('button', { name: 'Upload' }).click();
    await page.getByText('Public submissions need another publisher’s approval.').waitFor();
    await page.getByLabel('Video links').fill(video.url);
    await page.locator('select[name="visibility"]').selectOption('public');
    await page.getByRole('button', { name: 'Submit media' }).click();
    await page.getByText('1 item submitted. 1 pending review.').waitFor();
    await page.getByRole('button', { name: 'Review Queue' }).click();
    await page.locator('.ig-card').click();
    const approve = page.getByRole('button', { name: 'Approve', exact: true });
    assert.equal(await approve.isEnabled(), canApprove);
    if (!canApprove) {
        await page.getByText(/Another publisher must approve/).waitFor();
        const reject = page.getByRole('button', { name: 'Reject', exact: true });
        await page.getByLabel(/Rejection reason/).fill('Incorrect video');
        await reject.click();
        await page.getByText('Review unavailable.').waitFor();
        assert.equal(await approve.isDisabled(), true);
        await reject.click();
        await page.getByText('Submission rejected.').waitFor();
        assert.deepEqual(posts[1], { action: 'reject', reason: 'Incorrect video', album: 'unsorted' });
    }
    await page.close();
}

async function privacy(browser, overrides, canEmbed) {
    const { video_providers, external_players, external_thumbnails } = defaults;
    const { page, remote } = await open(browser, { member: false, video_providers, external_players, external_thumbnails, ...overrides }, 'gallery');
    await page.locator('.ig-card').click();
    await page.getByRole('link', { name: 'Watch on YouTube' }).waitFor();
    assert.equal(await page.locator('.ig-card img, iframe').count(), 0);
    assert.deepEqual(remote, []);
    const load = page.getByRole('button', { name: 'Load YouTube player' });
    assert.equal(await load.count(), Number(canEmbed));
    if (canEmbed) {
        await Promise.all([page.waitForResponse(video.embed_url), load.click()]);
        assert.deepEqual(remote, [video.embed_url]);
        assert.doesNotMatch(await page.locator('iframe').getAttribute('allow'), /autoplay/);
    }
    await page.close();
}

(async () => {
    const browser = await chromium.launch({ headless: true, channel: process.env.PLAYWRIGHT_CHANNEL });
    try {
        await admin(browser);
        await systemControls(browser);
        await delegated(browser);
        await permissions(browser);
        await publisher(browser, false);
        await publisher(browser, true);
        await privacy(browser, {}, true);
        await privacy(browser, { external_players: false }, false);
        await privacy(browser, { video_providers: [], external_thumbnails: true }, false);
        assert.deepEqual(problems, []);
        console.log('Passed gallery admin saves, reports, delegated settings, role checks, independent review and external video privacy.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error, problems); process.exitCode = 1; });
