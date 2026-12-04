const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

test('School Submissions forwards a permit application once and opens the saved indorsement editor', async () => {
    const pending = 'Pending Review';
    const forwarded = 'For Endorsement';
    const returned = 'Returned for Correction';
    const permitMeta = {
        permit_batch_id: 'permit-batch',
        checklist: { board_resolution: true, stmt_philosophy: false },
        not_applicable_records: { tct: 'Transfer Certificate of Title' },
    };
    const records = [
        { id: 1, type: 'calendar', status: returned },
        { id: 2, type: 'permit', status: pending, file_name: 'resolution.pdf', history: [{ gpr3_submission: { ...permitMeta, file_label: 'Board Resolution' } }] },
        { id: 3, type: 'permit', status: pending, file_name: 'support.pdf', history: [{ gpr3_submission: { ...permitMeta, file_label: 'Supporting Document' } }] },
        { id: 4, type: 'tuition', status: forwarded },
    ];
    const actions = [];
    const editors = [];
    const saved = { ind_number: 2, type: 'school_permit', letter_date: '2026-11-22', body_text: 'Saved body' };
    const button = { hidden: true };
    const list = { replaceChildren(...rows) { this.rows = rows; } };
    const dialog = { open: false, showModal() { this.open = true; }, close() { this.open = false; } };
    const elements = {
        adsBody: { dataset: {}, addEventListener() {} },
        adsDetailOverlay: { classList: { add() {}, remove() {} } },
        adsDetailTitle: {},
        adsDetailBody: { querySelector: () => ({ isConnected: true }) },
        adsSavedIndorsementBtn: button,
        adsSavedIndorsementsList: list,
        adsSavedIndorsementsDialog: dialog,
        adsDetailMsg: {},
        adsCorrectionMsg: {},
        adsReturnBtn: {},
        adsAdvanceBtn: { dataset: {} },
        adsDetailFooter: {},
    };
    const context = vm.createContext({
        CONFIG: { API_URL: '/api' },
        document: {
            body: { style: {} },
            visibilityState: 'visible',
            addEventListener() {},
            getElementById: id => elements[id] || null,
            createElement: () => ({
                addEventListener(event, handler) { this[event] = handler; },
                append(child) { this.child = child; },
            }),
        },
        window: {
            location: { search: '', href: 'https://example.test/documents-submitted-all.html' },
            setInterval() {},
        },
        localStorage: { removeItem() {} },
        URL,
        URLSearchParams,
        _indOrdinal: number => number + 'nd',
        openIndorsementModal: prefill => editors.push(prefill),
        async fetch(url, options) {
            let payload = { success: true, records: records.map(record => ({ ...record })) };
            if (url.endsWith('/main-settings.php')) payload = { success: true, data: { id: 1 } };
            if (url.includes('action=list_supporting_uploads')) payload = { success: true, items: [] };
            if (options?.method === 'POST') {
                const body = JSON.parse(options.body);
                actions.push(body);
                if (body.action === 'update') {
                    for (const record of records.filter(record => record.type === 'permit')) {
                        record.status = forwarded;
                        record.indorsement_count = saved.ind_number;
                    }
                    payload = { success: true, indorsement_number: saved.ind_number };
                } else {
                    payload = { success: true, letters: [saved] };
                }
            }
            return { ok: true, json: async () => payload };
        },
    });
    const html = fs.readFileSync(path.join(__dirname, '../documents-submitted-all.html'), 'utf8');
    assert.match(html, /Download Saved Indorsement/);
    assert.doesNotMatch(html.match(/<div class="dsd-modal-head">[\s\S]*?<div class="dsd-body"/)[0], /Generate\s+Indorsement|Print \/ PDF/);

    vm.runInContext(fs.readFileSync(path.join(__dirname, '../js/documents-submitted-all.js'), 'utf8'), context);
    const { ADS } = context.window;
    await ADS.init();

    ADS.openDetailModal(1);
    assert.equal(button.hidden, true);
    assert.equal(elements.adsAdvanceBtn.hidden, true);
    ADS.openDetailModal(4);
    assert.equal(button.hidden, false);

    ADS.openDetailModal(2);
    assert.equal(button.hidden, true);
    assert.match(elements.adsDetailBody.innerHTML, /Board Resolution<\/strong>resolution\.pdf/);
    assert.match(elements.adsDetailBody.innerHTML, /Supporting Document<\/strong>support\.pdf/);
    assert.match(elements.adsDetailBody.innerHTML, /<strong>1\/2<\/strong> ready/);
    assert.match(elements.adsDetailBody.innerHTML, /Stmt Philosophy<\/span>\s*<span[^>]*>Missing/);
    assert.match(elements.adsDetailBody.innerHTML, /Transfer Certificate of Title<\/span>\s*<span[^>]*>Not applicable/);
    await ADS.advanceDetailStatus();
    assert.deepEqual(actions, [{ action: 'update', id: 2, status: forwarded, expected_status: pending, baseline_verified: false }]);
    assert.equal(button.hidden, false);
    assert.match(elements.adsDetailMsg.textContent, /indorsement saved/);

    await ADS.openSavedIndorsements();
    assert.equal(dialog.open, true);
    assert.match(list.rows[0].innerHTML, /2nd Indorsement/);
    list.rows[0].child.click();
    assert.equal(dialog.open, false);
    assert.equal(editors[0].savedIndorsement, saved);
    await editors[0].onSave({ body_text: 'Edited body' });
    assert.deepEqual(actions.at(-1), { action: 'save_indorsement', id: 2, ind_number: 2, letter: { body_text: 'Edited body' } });
});

test('a previously saved record keeps its ordinal and restores legacy letter wording', () => {
    const source = fs.readFileSync(path.join(__dirname, '../js/indorsement-generator.js'), 'utf8');
    const context = vm.createContext({});
    vm.runInContext(source, context);
    assert.equal(context._indOrdinal(22), '22nd');
    assert.equal(context._indOrdinal(13), '13th');
    assert.equal(context._indLegacyBody({
        sig_name: 'TEST SIGNATORY',
        preview_text: 'Department of Education\n2nd Indorsement\n\nNovember 22, 2026\n\nFirst line.\nSecond line.\n\nTEST SIGNATORY\nSuperintendent',
    }), 'First line.\nSecond line.');
});
