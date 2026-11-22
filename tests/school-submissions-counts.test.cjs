const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

test('School Submissions badges count grouped permit applications', async () => {
    const returned = 'Returned for Correction';
    const pending = 'Pending Review';
    const permitHistory = [{ gpr3_submission: { permit_batch_id: 'permit-batch' } }];
    const records = [
        { id: 1, type: 'calendar', status: returned },
        { id: 2, type: 'permit', status: returned, history: permitHistory },
        { id: 3, type: 'permit', status: returned, history: permitHistory },
        { id: 4, type: 'permit', status: pending },
        { id: 5, type: 'permit', status: pending },
        { id: 6, type: 'tuition', status: 'Approved' },
    ];
    const body = { dataset: {}, innerHTML: '', addEventListener() {} };
    const context = vm.createContext({
        CONFIG: { API_URL: '/api' },
        document: {
            addEventListener() {},
            getElementById: id => id === 'adsBody' ? body : null,
        },
        window: { location: { search: '' }, setInterval() {} },
        localStorage: { removeItem() {} },
        URLSearchParams,
        fetch: async url => ({
            ok: true,
            json: async () => url.endsWith('/main-settings.php')
                ? { success: true, data: { id: 1 } }
                : { success: true, records },
        }),
    });
    vm.runInContext(fs.readFileSync(path.join(__dirname, '../js/documents-submitted-all.js'), 'utf8'), context);
    const { ADS } = context.window;
    await ADS.init();

    function badgeCount(tab) {
        const badge = body.innerHTML.match(new RegExp(`data-(?:tab|activity)="${tab}"[^>]*>[^<]*<span[^>]*>(\\d+)</span>`));
        assert.ok(badge, `Missing ${tab} badge`);
        return Number(badge[1]);
    }

    const workflow = body.innerHTML.match(/id="adsTabStrip"[^>]*>([\s\S]*?)<\/div>/)[1];
    assert.deepEqual([...workflow.matchAll(/data-tab="([^"]+)"/g)].map(match => match[1]), ['pending', 'endorsed', 'approved', 'released']);
    assert.match(body.innerHTML, /Review Activity/);

    ADS.toggleActivity('returned');
    assert.equal(badgeCount('returned'), 2);
    assert.equal((body.innerHTML.match(/data-action="open-card"/g) || []).length, 2);
    assert.match(body.innerHTML, /<td>2 files<\/td>/);
    assert.match(body.innerHTML, /Back to workflow/);
    assert.doesNotMatch(body.innerHTML, /id="adsTabStrip"/);

    ADS.returnToWorkflow();
    assert.match(body.innerHTML, /ads-status-tab--active"\s+aria-pressed="true"[^>]*\s+data-tab="pending"/);
    assert.equal(badgeCount('pending'), 2);
    assert.equal((body.innerHTML.match(/data-action="open-card"/g) || []).length, 2);
    assert.equal(badgeCount('approved'), 1);
    assert.equal(badgeCount('released'), 0);

    ADS.toggleActivity('history');
    assert.equal(badgeCount('history'), 5);
    assert.equal((body.innerHTML.match(/data-action="select-history-record"/g) || []).length, 5);
    assert.doesNotMatch(body.innerHTML, /data-action="open-card"/);

    ADS.returnToWorkflow();
    ADS.switchTab('approved');
    ADS.toggleActivity('edit-requested');
    assert.match(body.innerHTML, /<h2[^>]*>Edit Requested<\/h2>/);
    assert.match(body.innerHTML, /No submissions/);
    ADS.returnToWorkflow();
    assert.match(body.innerHTML, /ads-status-tab--active"\s+aria-pressed="true"[^>]*\s+data-tab="approved"/);
});
