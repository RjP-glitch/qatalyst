function currentSchoolYearStart(date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila', year: 'numeric', month: 'numeric',
    }).formatToParts(date);
    const year = Number(parts.find(part => part.type === 'year').value);
    const month = Number(parts.find(part => part.type === 'month').value);
    return year - (month < 6 ? 1 : 0);
}

function calendarSchoolYearStart(form, schoolYear = '') {
    const start = String(form.f_sy1 ?? '').trim();
    const end = String(form.f_sy2 ?? '').trim();
    if (/^\d{4}$/.test(start)) return Number(start);
    if (/^\d{4}$/.test(end)) return Number(end) - 1;

    const range = String(schoolYear ?? '').trim().match(/^(?:S\.?Y\.?\s*)?(\d{4})\s*[-–—]\s*(\d{4})$/i);
    if (range && Number(range[2]) === Number(range[1]) + 1) return Number(range[1]);

    const opening = String(form.f_opening ?? '').match(/^(\d{4})-(\d{2})-\d{2}$/);
    if (opening) return Number(opening[1]) - (Number(opening[2]) < 6 ? 1 : 0);
    const closing = String(form.f_closing ?? '').match(/^(\d{4})-(\d{2})-\d{2}$/);
    if (closing) return Number(closing[1]) - (Number(closing[2]) < 6 ? 1 : 0);
    return currentSchoolYearStart();
}
