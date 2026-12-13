#!/usr/bin/env python3
"""Apply QATALYST custom inclusive dates fix to checkout f361880 (or matching source).
Dry run by default. Use --apply to write; refuses if expected source differs.
No database or network operations. Run from the root of the local Git checkout.
"""
import argparse
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--apply', action='store_true', help='Write the patched files after all checks pass')
parser.add_argument('--root', default='.', help='Path to QATALYST project')
args = parser.parse_args()
root = Path(args.root).resolve()
pages = ['programs.html', 'qatame.html', 'qms.html', 'sbm.html', 'sgc.html', 'sdopir.html', 'spir.html']
js, php, summary, test = 'js/programs.js', 'api/programs.php', 'js/program-summary.js', 'tests/program-dates.test.cjs'
paths = [js, php, summary, test, 'program-summary.html', *pages]
migration = 'migrations/add_workshop_inclusive_dates.sql'
original = {}
files = {}

def replace(path, old, new):
    count = files[path].count(old)
    if count != 1:
        raise ValueError(f'{path}: expected one match, found {count}: {old[:100]!r}. No project files have been changed.')
    files[path] = files[path].replace(old, new, 1)

def regex(path, pattern, new, count=1):
    files[path], n = re.subn(pattern, lambda m: new(m) if callable(new) else new, files[path])
    if n != count:
        raise ValueError(f'{path}: expected {count} matches, got {n}: {pattern}')

try:
    for path in paths:
        original[path] = (root / path).read_bytes()
        files[path] = original[path].decode('utf-8').replace('\r\n', '\n')
    if (root / migration).exists():
        raise ValueError(f'{migration} already exists; inspect your checkout before applying this patch.')
    replace(js, '''\t\tconst dates = document.getElementById('erDates');
\t\tdates.value = p.inclusive_dates || '';
\t\tdates.dataset.automatic = String(!dates.value.trim() ||
\t\t\tdates.value.trim() === ProgramDateUtils.range(detailSource.start_date, detailSource.end_date));
\t\tdates.oninput = () => { dates.dataset.automatic = 'false'; };''', '''\t\t// Overall workshop dates are distinct from dates on individual day imports.
\t\tconst dates = document.getElementById('erDates');
\t\tdates.value = String(detailSource.inclusive_dates || '').trim();
\t\tconst mode = document.getElementById('erDatesMode');
\t\tmode.value = dates.value ? 'custom' : 'automatic';
\t\tmode.onchange = syncRecordInclusiveDates;''')
    replace(js, '''\t\t\t\t}
\t\t\t} catch (_) { /* non-fatal — fall back to import's own data */ }
\t\t}

\t\t// Populate Unit''', '''\t\t\t\t} else {
\t\t\t\t\tshowAlert('error', containerJson.message || 'Failed to load program details');
\t\t\t\t\treturn;
\t\t\t\t}
\t\t\t} catch (_) {
\t\t\t\tshowAlert('error', 'Failed to load program details');
\t\t\t\treturn;
\t\t\t}
\t\t}

\t\t// Populate Unit''')
    replace(js, '''\tif (input.dataset.automatic === 'true' || !input.value.trim()) {
\t\tinput.value = ProgramDateUtils.range(
\t\t\tdocument.getElementById('erStartDate')?.value,
\t\t\tdocument.getElementById('erEndDate')?.value
\t\t);
\t\tinput.dataset.automatic = 'true';
\t}
\tconst hint = document.getElementById('erDatesHint');
\tif (hint) hint.textContent = 'Edit the dates for this Excel record, or clear this field and save to use Start Date and End Date.';''', '''\tconst custom = document.getElementById('erDatesMode')?.value === 'custom';
\tinput.readOnly = !custom;
\tif (!custom) {
\t\tinput.value = ProgramDateUtils.range(
\t\t\tdocument.getElementById('erStartDate')?.value,
\t\t\tdocument.getElementById('erEndDate')?.value
\t\t);
\t}
\tconst hint = document.getElementById('erDatesHint');
\tif (hint) hint.textContent = custom
\t\t? 'Enter the exact dates to display, including non-consecutive dates.'
\t\t: 'Automatically displays the Start Date and End Date as a range.';''')
    replace(js, '''\tsyncRecordInclusiveDates();

\tconst detailPayload = {''', '''\tsyncRecordInclusiveDates();
\tconst customDates = document.getElementById('erDatesMode')?.value === 'custom';
\tconst inclusiveDates = document.getElementById('erDates')?.value.trim() || null;
\tif (customDates && !inclusiveDates) {
\t\tshowAlert('error', 'Enter custom dates or select Automatic Date Range.');
\t\treturn;
\t}

\tconst detailPayload = {''')
    replace(js, "inclusive_dates: document.getElementById('erDates')?.value.trim() || null,", 'inclusive_dates: customDates ? inclusiveDates : null,')
    replace(js, '''// standalone still needs total_participants on the record
\t\t...(containerWorkshopId ? { total_participants: detailPayload.total_participants, inclusive_dates: detailPayload.inclusive_dates } : {}),''', '''// Linked imports retain their own day dates; the container owns the overall dates.
\t\t...(containerWorkshopId ? { total_participants: detailPayload.total_participants } : {}),''')
    regex(js, r'<strong>Date Range:</strong>\s*\$\{formatDate\(p\.start_date\)\} – \$\{formatDate\(p\.end_date\)\}', '<strong>Inclusive Dates:</strong> <span id="viewInclusiveDates">${escapeHtml(ProgramDateUtils.display(p))}</span>', 2)
    replace(js, '''start_date: p.inclusive_dates,
\t\t\tend_date: null,''', '''start_date: p.start_date,
\t\t\tend_date: p.end_date,''')
    replace(js, "${escapeHtml(p.inclusive_dates || '—')}", '${escapeHtml(ProgramDateUtils.display(p))}')
    # Update currently open overview without losing the already loaded response/report data.
    replace(js, '''\t\t\t// FIX: Refresh State.workshopData so exports immediately reflect saved changes
\t\t\t// (e.g. updated inclusive_dates) without needing to close and reopen the modal.
\t\t\tconst _refreshId = State.containerWorkshopId || State.viewingId;
\t\t\tif (_refreshId) {
\t\t\t\tfetch(`${API_URL}/programs.php?id=${_refreshId}`, { credentials: 'include' })
\t\t\t\t\t.then(r => r.json())
\t\t\t\t\t.then(j => { if (j.success) State.workshopData = j.data; })
\t\t\t\t\t.catch(() => {});
\t\t\t}''', '''\t\t\tconst current = State.workshopData;
\t\t\tconst matchesView = current && (containerWorkshopId
\t\t\t\t? current.program_type === 'container' && Number(current.id) === containerWorkshopId
\t\t\t\t: current.source_type === 'standalone' && Number(current.id) === id);
\t\t\tif (matchesView) {
\t\t\t\tObject.assign(current, detailPayload, { venue: detailPayload.training_venue });
\t\t\t\tconst dateLabel = document.getElementById('viewInclusiveDates');
\t\t\t\tif (dateLabel) dateLabel.textContent = ProgramDateUtils.display(current);
\t\t\t}''')
    # Summary uses the same precedence as cards/table.
    replace(summary, '''        const start = parse(program?.start_date);
        const end = parse(program?.end_date);
        // A complete saved range takes precedence over stale manually entered text.
        if (start && end) return range(program.start_date, program.end_date);
        const legacy = String(program?.inclusive_dates || '').trim();
        return legacy || range(program?.start_date, program?.end_date)''', '''        return String(program?.inclusive_dates || '').trim() || range(program?.start_date, program?.end_date)''')
    replace(php, 'SELECT w.id, w.title, w.division_memo, w.venue, w.start_date, w.end_date,', 'SELECT w.id, w.title, w.division_memo, w.venue, w.start_date, w.end_date, w.inclusive_dates,')
    replace(php, '''                w.start_date,
                w.end_date,
                w.venue,''', '''                w.start_date,
                w.end_date,
                w.inclusive_dates,
                w.venue,''')
    replace(php, '''            $programId
        ]);

        $pdo->commit();

        echo json_encode(['success' => true, 'message' => 'Program updated successfully']);''', '''            $programId
        ]);

        // NULL means automatic range. Omitted fields preserve the current override.
        if (array_key_exists('inclusive_dates', $data)) {
            $inclusiveDates = trim((string)($data['inclusive_dates'] ?? ''));
            $pdo->prepare("UPDATE workshops SET inclusive_dates = ? WHERE id = ?")
                ->execute([$inclusiveDates !== '' ? $inclusiveDates : null, $programId]);
        }

        $pdo->commit();

        echo json_encode(['success' => true, 'message' => 'Program updated successfully']);''')
    for path in pages:
        replace(path, '<input type="text" id="erDates" placeholder="e.g. June 10–14, 2025" aria-describedby="erDatesHint">', '''<select id="erDatesMode" aria-label="Inclusive dates mode" style="margin-bottom:6px;">
                            <option value="automatic">Automatic Date Range</option>
                            <option value="custom">Custom Dates</option>
                        </select>
                        <input type="text" id="erDates" placeholder="e.g. December 7 and 9, 2026" aria-describedby="erDatesHint" readonly>''')
        regex(path, r'(<small id="erDatesHint"[^>]*>)[^<]*(</small>)', lambda m: m[1]+'Choose Custom Dates to enter non-consecutive dates.'+m[2])
        regex(path, r'js/programs\.js\?v\d+', 'js/programs.js?v23')
    replace('program-summary.html', 'js/program-summary.js?v9', 'js/program-summary.js?v10')
    replace(test, "[{ start_date: '2026-05-12', end_date: '2026-05-14', inclusive_dates: 'May 12, 2026' }, 'May 12–14, 2026'],", "[{ start_date: '2026-05-12', end_date: '2026-05-14', inclusive_dates: 'May 12 and 14, 2026' }, 'May 12 and 14, 2026'],")
    replace(test, "assert.equal(requests[0].body.inclusive_dates, 'May 12–17, 2026');", "assert.equal(requests[0].body.inclusive_dates, null);")
    replace(test, '''    assert.equal(element('erDates').value, 'May 12–17, 2026');

    requests.length = 0;
    element('erEndDate').value = '2026-05-11';''', '''    assert.equal(element('erDates').value, 'May 12–17, 2026');

    requests.length = 0;
    element('erDatesMode').value = 'custom';
    element('erDatesMode').onchange();
    assert.equal(element('erDates').readOnly, false);
    element('erDates').value = 'May 12 and 17, 2026';
    element('erEndDate').oninput();
    await edit.saveRecordEdit();
    assert.equal(requests[0].body.inclusive_dates, 'May 12 and 17, 2026');
    assert.ok(!('inclusive_dates' in requests[1].body));
    assert.equal(record.inclusive_dates, 'May 12, 2026');
    await edit.openEditRecordModal(4, 'Imported day');
    assert.equal(element('erDatesMode').value, 'custom');
    assert.equal(element('erDates').value, 'May 12 and 17, 2026');
    assert.equal(summary.formatDisplayDate(container), 'May 12 and 17, 2026');
    edit.displayPrograms([{ ...container, source: 'excel', program_type: 'container', status: 'completed' }]);
    assert.match(element('programCardGrid').innerHTML, /May 12 and 17, 2026/);
    assert.match(element('programsTableBody').innerHTML, /May 12 and 17, 2026/);

    requests.length = 0;
    element('erDates').value = '';
    await edit.saveRecordEdit();
    assert.equal(requests.length, 0);
    assert.match(alerts.at(-1)[1], /Enter custom dates/);
    element('erDatesMode').value = 'automatic';
    element('erDatesMode').onchange();
    await edit.saveRecordEdit();
    assert.equal(requests[0].body.inclusive_dates, null);
    await edit.openEditRecordModal(4, 'Imported day');
    assert.equal(element('erDatesMode').value, 'automatic');
    assert.equal(element('erDates').value, 'May 12–17, 2026');

    requests.length = 0;
    element('erEndDate').value = '2026-05-11';''')
    replace(test, '''    element('erStartDate').oninput();
    assert.equal(element('erDates').readOnly, true);
    assert.equal(element('erDates').value, 'May 12–15, 2026');''', '''    element('erStartDate').oninput();
    assert.equal(element('erDates').readOnly, false);
    assert.equal(element('erDates').value, 'May 12–14, 2026');
    element('erDatesMode').value = 'automatic';
    element('erDatesMode').onchange();
    assert.equal(element('erDates').readOnly, true);
    assert.equal(element('erDates').value, 'May 12–15, 2026');''')
    replace(test, "assert.equal(requests[0].body.inclusive_dates, 'May 12–15, 2026');", "assert.equal(requests[0].body.inclusive_dates, null);")
    replace(test, '''    assert.equal(element('erDates').value, '');
    assert.equal(element('erDates').readOnly, false);''', '''    assert.equal(element('erDates').value, '');
    assert.equal(element('erDates').readOnly, true);''')
    files[migration] = '''-- Run on the existing database before deploying the changed PHP code.
-- NULL = automatic range; text = custom dates. No data deleted or replaced.
SET @qatalyst_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'workshops'
          AND COLUMN_NAME = 'inclusive_dates'),
  'SELECT ''inclusive_dates already exists'' AS migration_status',
  'ALTER TABLE `workshops` ADD COLUMN `inclusive_dates` TEXT NULL AFTER `end_date`'
);
PREPARE qatalyst_migration FROM @qatalyst_sql;
EXECUTE qatalyst_migration;
DEALLOCATE PREPARE qatalyst_migration;
SHOW COLUMNS FROM `workshops` LIKE 'inclusive_dates';
'''
    # Test a temporary copy before touching project files. Node test has no dependencies.
    with tempfile.TemporaryDirectory(prefix='qatalyst-dates-') as temp:
        stage = Path(temp)
        for path, content in files.items():
            dest = stage / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(content.encode('utf-8'))
        if shutil.which('node'):
            for path in [js, summary]:
                subprocess.run(['node', '--check', str(stage / path)], check=True)
            subprocess.run(['node', str(stage / test)], check=True, cwd=stage)
        else:
            print('WARNING: Node.js missing; regression tests not run.')
        if shutil.which('php'):
            subprocess.run(['php', '-l', str(stage / php)], check=True)
        else:
            print('WARNING: PHP CLI missing; PHP lint not run.')
    print('Files to update:')
    for path in files:
        print('  ' + path)
    if args.apply:
        # Keep original CRLF/LF convention. Check files have not changed during validation.
        for path, data in original.items():
            if (root / path).read_bytes() != data:
                raise ValueError(f'{path} changed during validation; no files written.')
        for path, content in files.items():
            dest = root / path
            dest.parent.mkdir(parents=True, exist_ok=True)
            if b'\r\n' in original.get(path, b''):
                content = content.replace('\n', '\r\n')
            dest.write_bytes(content.encode('utf-8'))
        print('APPLIED. Review git diff. Deploy only after the database migration is present.')
    else:
        print('DRY RUN PASS. No project files written. Run again with --apply to install.')
except (OSError, ValueError, subprocess.CalledProcessError) as exc:
    print(f'UPDATE STOPPED: {exc}', file=sys.stderr)
    sys.exit(1)
