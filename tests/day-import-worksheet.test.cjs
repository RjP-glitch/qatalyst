const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const importer = fs.readFileSync(path.join(__dirname, '../js/import-excell.js'), 'utf8');

function setup(query, names, worksheetChoice) {
    const elements = new Map();
    const requests = [];
    let reading;
    let choices;
    function element(id) {
        if (!elements.has(id)) {
            elements.set(id, { style: {}, classList: { add() {} }, replaceChildren(...options) { this.options = options; } });
        }
        return elements.get(id);
    }
    element('linkedWorksheetDialog').showModal = function () {
        const select = element('linkedWorksheetSelect');
        choices = select.options.map(option => option.value).filter(Boolean);
        select.value = worksheetChoice;
        this.returnValue = worksheetChoice ? 'import' : 'cancel';
        this.onclose();
    };
    const context = vm.createContext({
        window: { location: new URL(`http://localhost/import-excell.html${query}`), addEventListener() {} },
        document: { getElementById: element, addEventListener() {} },
        URL, URLSearchParams, FormData,
        Option: function (label, value) { this.value = value; },
        FileReader: class { readAsArrayBuffer() { reading = this.onload({ target: { result: new ArrayBuffer(0) } }); } },
        XLSX: {
            read: () => ({ SheetNames: names, Sheets: {} }),
            utils: { sheet_to_json: () => [['Score'], [4]] },
        },
        captureCompute: form => requests.push({
            labels: JSON.parse(form.get('sheet_labels')),
            activeSheet: form.get('active_sheet'),
        }),
    });
    vm.runInContext(importer, context);
    vm.runInContext(`
        showToast = renderSkipSheets = autoPopulateRespondentFields = closeEP =
            renderCatLegend = renderAll = renderSheetTabs = updateComputeBtn = () => {};
        detectImportMappingDrift = () => ({ needsReview: false });
        doComputeAutoMode = () => captureCompute(buildComputeRequest());
    `, context);

    return async () => {
        await context.handleFileUpload({ target: { files: [{ name: 'Responses.xlsx' }] } });
        await reading;
        return { choices, requests };
    };
}

test('Add Day Import asks which worksheet belongs to the selected day', async () => {
    const upload = setup('?workshop_id=7&day_label=Day+2', ['First', 'Second', 'Summary'], 'Second');
    assert.deepEqual(await upload(), {
        choices: ['First', 'Second'],
        requests: [{ labels: { Second: 'Day 2' }, activeSheet: 'Second' }],
    });
});

test('Replace cancels worksheet selection without starting a computation', async () => {
    const upload = setup('?workshop_id=7&day_label=Day+2&replace_import_id=8', ['First', 'Second']);
    assert.deepEqual(await upload(), { choices: ['First', 'Second'], requests: [] });
});

test('Replace sends only the chosen worksheet for an older custom day label', async () => {
    const upload = setup('?workshop_id=7&day_label=Session+2&replace_import_id=8', ['First', 'Second'], 'Second');
    assert.deepEqual(await upload(), {
        choices: ['First', 'Second'],
        requests: [{ labels: { Second: 'Day 2' }, activeSheet: 'Second' }],
    });
});

test('a linked workbook with one eligible worksheet uses the selected program day directly', async () => {
    const upload = setup('?workshop_id=7&day_label=Day+12', ['Responses', 'Summary']);
    assert.deepEqual(await upload(), {
        choices: undefined,
        requests: [{ labels: { Responses: 'Day 12' }, activeSheet: 'Responses' }],
    });
});

test('standalone Excel imports still send all eligible worksheets in order', async () => {
    const upload = setup('', ['First', 'Summary', 'Second']);
    assert.deepEqual(await upload(), {
        choices: undefined,
        requests: [{ labels: { First: 'Day 1', Second: 'Day 2' }, activeSheet: 'First' }],
    });
});
