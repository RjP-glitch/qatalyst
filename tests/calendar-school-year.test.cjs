const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const read = filename => fs.readFileSync(path.join(__dirname, '..', filename), 'utf8');

test('the Calendar Builder rolls over in Manila and derives the ending year', () => {
    const start = {
        tagName: 'SELECT',
        value: '',
        replaceChildren(...options) { this.options = options; },
    };
    const end = { value: '' };
    const opening = { value: '2032-06-07' };
    const closing = { value: '2033-04-30' };
    const fields = { f_sy1: start, f_sy2: end, f_opening: opening, f_closing: closing };
    const context = vm.createContext({
        CONFIG: { API_URL: '/api' },
        document: { getElementById: id => fields[id], addEventListener() {} },
        localStorage: { getItem: () => null },
        Option: class { constructor(label, value) { this.value = value; } },
        Date: class extends Date {
            constructor(...args) { super(...(args.length ? args : ['2032-05-31T16:00:00Z'])); }
        },
    });
    context.window = context;
    vm.runInContext(read('js/school-year.js'), context);
    vm.runInContext(read('js/school-portal-calendar.js'), context);

    assert.equal(vm.runInContext("currentSchoolYearStart(new Date('2032-05-31T15:59:59Z'))", context), 2031);
    context.setCalendarSchoolYear();
    assert.deepEqual(Array.from(start.options, option => option.value), ['2031', '2032', '2033', '2034', '2035']);
    assert.equal(start.value, '2032');
    assert.equal(end.value, '2033');

    context.liveUpdate = context.refreshAcadMonths;
    start.value = '2034';
    context.changeCalendarSchoolYear();
    assert.equal(end.value, '2035');
    assert.equal(opening.min, '2034-06-01');
    assert.equal(closing.max, '2035-04-30');
    assert.equal(context.getPickerDateBounds().start, null);
    assert.equal(vm.runInContext("TERM_MAP['2034-5']", context), 'QUARTER 1');
    assert.equal(vm.runInContext("TERM_MAP['2035-3']", context), 'QUARTER 4');

    context.setCalendarSchoolYear(context.calendarSchoolYearStart({ f_sy1: '2017', f_sy2: '2018' }));
    assert.equal(start.options[0].value, '2017');
    assert.equal(start.value, '2017');
    assert.equal(end.value, '2018');

    const hydratedYears = [];
    context.syncCalendarCopyTargetControl = () => {};
    context.hydrateSingleCalendarFromPayload = ({ form }) => hydratedYears.push(form.f_sy1);
    context.hydrateCalendarFromPayload({
        calendar_package_version: 2,
        school_year: '2017-2018',
        calendars: { Elementary: { form: {} }, 'Junior High': { form: {} } },
    });
    assert.equal(context.setCalendarPackageViewLevel('Junior High'), true);
    assert.deepEqual(hydratedYears, ['2017', '2017']);
});

test('legacy calendar previews recover the recorded school year before falling back to dates', () => {
    const context = vm.createContext({});
    vm.runInContext(read('js/school-year.js'), context);
    assert.equal(context.calendarSchoolYearStart({ f_sy2: '2019' }), 2018);
    assert.equal(context.calendarSchoolYearStart({ f_closing: '2024-04-30' }, 'S.Y. 2020–2021'), 2020);
    assert.equal(context.calendarSchoolYearStart({ f_opening: '2029-07-01' }), 2029);
    assert.equal(context.calendarSchoolYearStart({ f_closing: '2024-04-30' }), 2023);
});
