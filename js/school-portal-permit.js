console.log('[school-portal-permit.js] build v6 — dynamic checklist from backend loaded');

const API_BASE    = CONFIG.API_URL;
const PERMIT_API  = `${API_BASE}/school-portal-permit.php`;
const userId      = localStorage.getItem('edu_user_id');
const userEmail   = localStorage.getItem('edu_email');
const fullName    = localStorage.getItem('edu_full_name');
const role        = localStorage.getItem('edu_role')         || 'teacher';
const accountType = localStorage.getItem('edu_account_type') || 'portal_user';

let allApplications   = [];
let appsSearchTerm     = '';
let appsStatusFilter   = 'all';
const permitDraftFields = ['w-school-name', 'w-school-address', 'w-course', 'w-curriculum-year', 'w-app-type', 'w-school-year', 'w-gov-authority'];
let permitDrafts = [];
let localPermitDraft = null;
let activePermitDraft = null;
let permitDraftBusy = false;
let permitSubmitting = false;
let permitDraftDatabase;

// ── Avatar / init helpers (shared boilerplate) ──────────────────────────────────
function setPortalAvatars(profilePicture, fullNameValue) {
    const fallback = getInitials(fullNameValue);
    ['sidebarAvatar'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.innerHTML = profilePicture ? `<img src="${profilePicture}" alt="Profile photo">` : '';
        if (!profilePicture) el.textContent = fallback;
    });
}

function getInitials(name) {
    return (name || '?').split(' ').map(w => w[0]).join('').substring(0, 2).toUpperCase();
}

function formatDate(d) {
    if (!d) return '—';
    return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
}

function buildSchoolAddress(street, barangay, city) {
    return [street, barangay, city].filter(part => part && String(part).trim() !== '').join(', ');
}

function escHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
}

function initUI() {
    const _fullName     = localStorage.getItem('edu_full_name')      || fullName  || '—';
    const _userEmail    = localStorage.getItem('edu_email')           || userEmail || '—';
    const _role         = localStorage.getItem('edu_role')            || role      || '—';
    const _schoolName   = (localStorage.getItem('edu_school_name')   || '').trim() || '—';
    const _schoolAddress = (localStorage.getItem('edu_school_address') || '').trim();
    const _districtName = (localStorage.getItem('edu_district_name') || '').trim() || '—';
    const _sidebarLine   = _schoolAddress || _districtName;
    const _photo        = localStorage.getItem('edu_profile_picture') || '';

    setPortalAvatars(_photo, _fullName);

    const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
    set('sidebarName',       _fullName || _userEmail);
    set('sidebarRole',       _role);
    set('sidebarSchoolName', _schoolName);
    set('sidebarDistrict',   _sidebarLine);
}

async function loadDashboard() {
    try {
        const res  = await fetch(`${API_BASE}/school-portal-dashboard.php`, { credentials: 'include' });
        const data = await res.json();

        if (!data.success) {
            if (res.status === 401) { window.location.href = 'school-portal.html'; return; }
            throw new Error(data.message);
        }

        const d = data.data;
        if (d.user?.account_type === 'sdo_personnel') { window.location.href = 'school-portal.html'; return; }

        const prevSchoolName   = (localStorage.getItem('edu_school_name')   || '').trim();
        const prevDistrictName = (localStorage.getItem('edu_district_name') || '').trim();
        const prevSchoolAddress = (localStorage.getItem('edu_school_address') || '').trim();

        const nextSchoolName   = String(d.school?.name     || '').trim() || prevSchoolName;
        const nextDistrictName = String(d.school?.district || '').trim() || prevDistrictName;
        const nextSchoolAddress = buildSchoolAddress(d.school?.street_address, d.school?.barangay, d.school?.city) || prevSchoolAddress;

        localStorage.setItem('edu_user_id',         d.user.id);
        localStorage.setItem('edu_email',           d.user.email);
        localStorage.setItem('edu_full_name',       d.user.full_name);
        localStorage.setItem('edu_role',            d.user.role            || 'teacher');
        localStorage.setItem('edu_account_type',    d.user.account_type    || 'portal_user');
        localStorage.setItem('edu_school_approved', d.user?.school_approved ? '1' : '0');
        localStorage.setItem('edu_profile_picture', d.user.profile_picture || '');
        localStorage.setItem('edu_school_name',     nextSchoolName);
        localStorage.setItem('edu_district_name',   nextDistrictName);
        localStorage.setItem('edu_school_address',  nextSchoolAddress);

        initUI();
        if (typeof initPortalPermissions === 'function') initPortalPermissions();
        return d;
    } catch (err) {
        console.error('loadDashboard error:', err);
    }
}

// ── Level label helpers (used to auto-fill course / curriculum year) ───────────
const LEVEL_LABELS = {
    pre:  'Pre-Elementary',
    elem: 'Elementary',
    jhs:  'Junior High School',
    shs:  'Senior High School',
};
const LEVEL_CURRICULUM = {
    pre:  'Nursery – Kindergarten',
    elem: 'Grade 1 – Grade 6',
    jhs:  'Grade 7 – Grade 10',
    shs:  'Grade 11 – Grade 12',
};
function parseLevels(raw) {
    try {
        const arr = typeof raw === 'string' ? JSON.parse(raw) : (Array.isArray(raw) ? raw : []);
        return arr.filter(Boolean);
    } catch { return []; }
}

function populateSchoolYears(selectId = 'w-school-year', selectedValue = null) {
    const select = document.getElementById(selectId);
    if (!select) return;
    const normalizedSelected = permitYearKey(selectedValue);
    const currentYear = currentPermitSchoolYearStart();
    select.innerHTML = '<option value="">Choose school year</option>';
    for (let y = currentYear; y <= currentYear + 2; y++) {
        const value = `${y}-${y + 1}`;
        const opt   = document.createElement('option');
        opt.value = value;
        opt.textContent = `S.Y. ${y}–${y + 1}`;
        select.appendChild(opt);
    }
    if (normalizedSelected && !Array.from(select.options).some(o => o.value === normalizedSelected)) {
        const opt = document.createElement('option');
        opt.value = normalizedSelected;
        opt.textContent = 'S.Y. ' + normalizedSelected.replace('-', '–');
        const next = [...select.options].find(option => option.value && option.value > normalizedSelected);
        select.insertBefore(opt, next ?? null);
    }
    const current = `${currentYear}-${currentYear + 1}`;
    select.value = selectedValue === null && !permitYearTaken(current) ? current : normalizedSelected;
}

function currentPermitSchoolYearStart() {
    const parts = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', year: 'numeric', month: 'numeric' }).formatToParts();
    const year = Number(parts.find(part => part.type === 'year').value);
    const month = Number(parts.find(part => part.type === 'month').value);
    return year - (month < 6 ? 1 : 0);
}

function permitYearKey(year) {
    return String(year ?? '').trim().replace(/\s*[-–—]\s*/g, '-');
}

function permitYearTaken(year) {
    return !!year && allApplications.some(app => permitYearKey(app.school_year) === permitYearKey(year));
}

function updatePermitYearNotice() {
    const year = document.getElementById('w-school-year');
    const taken = permitYearTaken(year.value);
    const past = year.value && Number(year.value.slice(0, 4)) < currentPermitSchoolYearStart();
    document.getElementById('permitYearNotice').textContent = past
        ? 'Choose the current school year or a future school year.'
        : taken
        ? 'Your school already submitted a permit for this school year. Choose another school year.'
        : 'Each school can submit one permit application per school year.';
    year.setAttribute('aria-invalid', String(!!(taken || past)));
    return taken || past;
}

async function accessPermitDraft(mode, operation) {
    if (!userId) throw new Error('School account unavailable.');
    permitDraftDatabase ??= new Promise((resolve, reject) => {
        const request = indexedDB.open('qatalyst-school-permit-drafts', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('drafts');
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('Draft storage is unavailable.'));
    });
    let database;
    try {
        database = await permitDraftDatabase;
    } catch (error) {
        permitDraftDatabase = undefined;
        throw error;
    }
    return new Promise((resolve, reject) => {
        const transaction = database.transaction('drafts', mode);
        const request = operation(transaction.objectStore('drafts'), userId);
        transaction.oncomplete = () => resolve(request.result);
        transaction.onabort = () => reject(transaction.error);
    });
}

async function loadLocalPermitDraft() {
    try {
        const draft = await accessPermitDraft('readonly', (store, key) => store.get(key));
        if (draft) localPermitDraft = { ...draft, id: 'local' };
        renderApplications();
    } catch { /* Earlier drafts are optional when browser storage is unavailable. */ }
}

async function clearLocalPermitDraft() {
    const revision = localPermitDraft?.revision;
    await accessPermitDraft('readwrite', (store, key) => {
        const request = store.get(key);
        request.onsuccess = () => {
            if (request.result && request.result.revision === revision) store.delete(key);
        };
        return request;
    });
    localPermitDraft = null;
}

async function savePermitDraft() {
    if (permitDraftBusy || permitSubmitting) return;
    permitDraftBusy = true;
    const saveButton = document.getElementById('savePermitDraftBtn');
    saveButton.disabled = true;
    try {
        const active = activePermitDraft;
        const id = active?.id === 'local' || !active ? crypto.randomUUID() : active.id;
        const isSaved = !!active?.saved;
        const draft = {
            fields: Object.fromEntries(permitDraftFields.map(id => [id, document.getElementById(id).value])),
            step: Number(document.querySelector('.wizard-panel.active')?.id.split('-').pop()) || 1,
            revision: crypto.randomUUID(),
            recordChoice: document.querySelector('#permitRecordReview input[type="radio"]:checked')?.value,
            records: [...selectedPermitRecords],
            mode: submissionMode,
            combinedRequirements: [...combinedRequirements],
        };
        const files = submissionMode === 'single'
            ? (combinedFile ? [['combined', combinedFile]] : [])
            : [...requirementFiles];
        const form = new FormData();
        form.append('draft_id', id);
        if (isSaved) {
            form.append('existing', '1');
            form.append('previous_revision', active.revision);
        }
        form.append('draft', JSON.stringify(draft));
        form.append('file_keys', JSON.stringify(files.map(([key]) => key)));
        files.forEach(([, file]) => form.append('files[]', file));
        showWizardMsg('info', 'Saving draft…');
        const res = await fetch(`${PERMIT_API}?action=save_draft`, { method: 'POST', credentials: 'include', body: form });
        const data = await res.json();
        if (!data.success) throw new Error(data.message || 'The draft could not be saved.');
        activePermitDraft = { id, revision: draft.revision, saved: true };
        if (active?.id === 'local') await clearLocalPermitDraft().catch(() => {});
        await loadApplications();
        showWizardMsg('success', 'Draft saved.');
    } catch (error) {
        showWizardMsg('error', escHtml(error.message || 'The draft could not be saved. Please try again.'));
    } finally {
        saveButton.disabled = false;
        permitDraftBusy = false;
    }
}

async function deleteSavedPermitDraft(button) {
    const id = button.dataset.draftId;
    if (permitDraftBusy || !window.confirm('Delete this permit draft and its attachments?')) return;
    permitDraftBusy = true;
    try {
        if (id === 'local') await clearLocalPermitDraft();
        else {
            const res = await fetch(`${PERMIT_API}?action=delete_draft`, {
                method: 'POST', credentials: 'include',
                headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id }),
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.message);
        }
        await loadApplications();
    } catch {
        alert('The saved draft could not be discarded. Please try again.');
    } finally {
        permitDraftBusy = false;
    }
}

function restorePermitDraft(draft) {
    for (const id of permitDraftFields) {
        const field = document.getElementById(id);
        if (id === 'w-school-year') populateSchoolYears(id, draft.fields[id] ?? '');
        else field.value = draft.fields[id] ?? '';
    }
    draft.records.forEach(id => selectedPermitRecords.add(id));
    document.querySelectorAll('#permitRecordReview input[type="radio"]').forEach(input => {
        input.checked = input.value === draft.recordChoice;
    });
    draft.files.forEach(([id, file]) => requirementFiles.set(id, file));
    combinedFile = draft.combinedFile;
    draft.combinedRequirements.forEach(id => combinedRequirements.add(id));
    buildChecklist();
    setSubmissionMode(draft.mode);
    let step = updatePermitYearNotice() ? 1 : draft.step;
    if (step > 2 && getPermitRecordError()) step = 2;
    if (step > 3 && getPermitAttachmentError()) step = 3;
    if (step === 4) buildReviewSummary();
    wizardGoTo(step);
}

// ── GPR-3 checklist definition (section → items) ────────────────────────────────
// This used to be the ONLY copy of the checklist (hardcoded here, and duplicated
// again in school-portal-permit.php — the two would silently drift apart).
// Now the backend is the single source of truth: `GPR3_CHECKLIST` starts out
// pointing at this fallback list so the UI never breaks, but gets overwritten
// with whatever `checklist_definition` the API returns (see loadApplications()),
// which is generated from the `permit_checklist_items` database table. Admins
// can add/edit/remove requirements there without touching any code.
const GPR3_CHECKLIST_FALLBACK = [
    {
        section: 'For All Applicants',
        always: true,
        items: [
            { id: 'board_resolution',          label: 'Board Resolution — certified by the Corporate Secretary' },
            { id: 'stmt_philosophy',           label: 'Statement of Philosophy and Goals of the course' },
            { id: 'stmt_demand',               label: 'Statement on demand for graduates' },
            { id: 'stmt_students',             label: 'Statement on prospective students' },
            { id: 'stmt_existing_schools',     label: 'Statement on existing schools offering the same course within the province/city' },
            { id: 'admin_list',                label: 'List of school administrators (president, VP, deans, dept. heads) — educationally qualified, full-time, salaries per standard' },
            { id: 'non_teaching_list',         label: 'List of academic non-teaching personnel (registrar, librarian, guidance counselor, researcher) — qualified with valid contracts' },
            { id: 'athletics_list',            label: 'List of athletic facilities, equipment, supplies and materials (certified by school head)' },
            { id: 'school_bond',               label: 'School Bond documents properly submitted (Pre-Elem ₱200 / Elem ₱500)' },
            { id: 'proposed_budget',           label: 'Proposed budget for the succeeding school year — approved by Board of Trustees/Directors' },
        ],
    },
    {
        section: 'For New Schools or Schools with Recent Changes',
        always: false,
        appTypes: ['new_school', 'recognition'],
        requiresRecordReview: true,
        items: [
            { id: 'articles_of_inc',           label: 'Articles of Incorporation & By-Laws — in school\'s name, SEC-registered, stock/non-stock indicated' },
            { id: 'tct',                        label: 'Transfer Certificate of Title (TCT) — in school\'s name, total area adequate' },
            { id: 'lease_or_affidavit',         label: 'Contract of Lease or Affidavit of Ownership' },
            { id: 'location_desc',              label: 'Location description — far from noise, unpleasant odor, and dust' },
            { id: 'campus_plan',                label: 'Campus development & landscaping plans — sketch/plan, implementation status noted' },
            { id: 'building_ownership',         label: 'Document(s) of Ownership of school building(s) — in school\'s name, total floor area adequate, with Tax Declaration No.' },
            { id: 'cert_occupancy',             label: 'Certificate of Occupancy — signed by proper city/municipal authorities' },
            { id: 'school_pictures',            label: 'Pictures of classrooms, labs, library, medical/dental, canteen — adequate and clean' },
        ],
    },
    {
        section: 'For New Courses / Programs',
        always: false,
        appTypes: ['new_course'],
        items: [
            { id: 'retirement_plan',            label: 'Copy of Retirement Plan — registered with the Securities and Exchange Commission' },
            { id: 'financial_statement',        label: 'Latest Financial Statement — certified by independent CPA, complete' },
            { id: 'proposed_curriculum',        label: 'Proposed Curriculum — in accordance with DepEd standards (DO #31 / DO #32 s. 2012); approved by DepEd' },
            { id: 'tuition_fees',               label: 'Proposed tuition and other school fees — approved by DECS / DepEd guidelines' },
            { id: 'new_teaching_staff',         label: 'List of new teaching/academic staff — educationally qualified, subject assignments per qualifications, valid contracts, full-time/part-time ratio per DECS policy' },
            { id: 'lab_facilities',             label: 'List of laboratory facilities, equipment, furniture, supplies and materials — classified by subject area, certified by school head, compliant with standards' },
            { id: 'library_holdings',           label: 'List of library holdings — certified by school head, compliant by classification' },
            { id: 'inspection_fee',             label: 'Inspection and Application Fees paid — ₱2,020.00 (O.R. No., Place, and Date of Issuance on file)' },
        ],
    },
];

// Live checklist definition — defaults to the fallback above, replaced with the
// server-driven definition as soon as loadApplications() resolves.
let GPR3_CHECKLIST = GPR3_CHECKLIST_FALLBACK;

const selectedPermitRecords = new Set();

function getPermitChecklistGroups(type, conditionalIds = null) {
    return GPR3_CHECKLIST.flatMap(group => {
        if (conditionalIds !== null && group.requiresRecordReview) {
            if (type === 'new_school') return [group];
            if (type !== 'recognition' && type !== 'new_course') return [];
            const items = group.items.filter(item => conditionalIds.includes(item.id));
            return items.length ? [{ ...group, items }] : [];
        }
        return group.always || group.appTypes?.includes(type) ? [group] : [];
    });
}

function getPermitRecordChoices() {
    const type = document.getElementById('w-app-type').value;
    if (type !== 'recognition' && type !== 'new_course') return [];
    return GPR3_CHECKLIST.filter(group => group.requiresRecordReview).flatMap(group => group.items);
}

function getConditionalRequirementIds() {
    if (!document.querySelector('#permitRecordReview input[value="selected"]:checked')) return [];
    return getPermitRecordChoices().filter(item => selectedPermitRecords.has(item.id)).map(item => item.id);
}

function getPermitRequirementGroups() {
    return getPermitChecklistGroups(document.getElementById('w-app-type').value, getConditionalRequirementIds());
}

function renderPermitRequirementGroups(renderItem, groups = getPermitRequirementGroups()) {
    return groups.map(group =>
        '<section class="checklist-group"><h3 class="checklist-group-title">' + escHtml(group.section) + '</h3>'
        + group.items.map(renderItem).join('') + '</section>'
    ).join('');
}

function buildChecklist() {
    const appType = document.getElementById('w-app-type');
    document.getElementById('permitChecklistAppType').textContent = appType.value ? appType.selectedOptions[0]?.textContent.trim() || '' : '';
    const records = getPermitRecordChoices();
    document.getElementById('gpr3-checklist').innerHTML = renderPermitRequirementGroups(item =>
        '<p class="checklist-item">' + escHtml(item.label) + '</p>', getPermitChecklistGroups(appType.value, [])
    );
    document.getElementById('permitRecordReview').classList.toggle('hidden', records.length === 0);
    document.getElementById('permitRecordChoices').innerHTML = records.map(item => `
        <label class="checklist-item">
            <input type="checkbox" value="${escHtml(item.id)}" ${selectedPermitRecords.has(item.id) ? 'checked' : ''}>
            <span>${escHtml(item.label)}</span>
        </label>
    `).join('');
    updatePermitRecordReview();
}

function updatePermitRecordReview(event) {
    const input = event?.target;
    if (input?.type === 'checkbox') {
        if (input.checked) selectedPermitRecords.add(input.value);
        else selectedPermitRecords.delete(input.value);
    }
    const showChoices = document.querySelector('#permitRecordReview input[value="selected"]:checked');
    document.getElementById('permitRecordChoices').classList.toggle('hidden', !showChoices);
    renderSelectedFiles();
}

function getPermitRecordError() {
    if (!getPermitRecordChoices().length) return '';
    const choice = document.querySelector('#permitRecordReview input[type="radio"]:checked');
    if (!choice) return 'Tell us whether any school records apply to this application.';
    if (choice.value === 'selected' && !getConditionalRequirementIds().length) return 'Select the school records that apply.';
    return '';
}

let submissionMode = 'multiple';
const requirementFiles = new Map();
let combinedFile = null;
const combinedRequirements = new Set();

function getPermitRequirements() {
    return getPermitRequirementGroups().flatMap(group => group.items);
}

function getChecklistData() {
    return Object.fromEntries(getPermitRequirements().map(({ id }) => [
        id, submissionMode === 'multiple' ? requirementFiles.has(id) : !!combinedFile && combinedRequirements.has(id),
    ]));
}

function setSubmissionMode(mode) {
    submissionMode = mode;
    for (const [id, active] of [['modeMultipleBtn', mode === 'multiple'], ['modeSingleBtn', mode === 'single']]) {
        const button = document.getElementById(id);
        button.classList.toggle('mode-active', active);
        button.setAttribute('aria-pressed', String(active));
    }
    document.getElementById('multiFileZone').classList.toggle('hidden', mode !== 'multiple');
    document.getElementById('singleFileZone').classList.toggle('hidden', mode !== 'single');
    renderSelectedFiles();
}

function getPermitFileError(file) {
    if (!/.(pdf|docx?|jpe?g|png)$/i.test(file.name)) return 'Choose a PDF, DOC, DOCX, JPG or PNG file.';
    if (file.size > 10 * 1024 * 1024) return 'Maximum size is 10 MB per file.';
    return '';
}

function handleSingleFileSelect(input) {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const error = getPermitFileError(file);
    if (error) { showWizardMsg('error', error); return; }
    combinedFile = file;
    combinedRequirements.clear();
    renderSelectedFiles();
}

function confirmCombinedRequirement(event) {
    const checkbox = event.target;
    if (!combinedFile || !getPermitRequirements().some(item => item.id === checkbox.value)) return;
    if (checkbox.checked) combinedRequirements.add(checkbox.value);
    else combinedRequirements.delete(checkbox.value);
}

function openPermitFile(file) {
    if (!file) return;
    const extension = file.name.split('.').pop().toLowerCase();
    const previewTypes = { pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg' };
    const mime = previewTypes[extension];
    const url = URL.createObjectURL(file.slice(0, file.size, mime || 'application/octet-stream'));
    const link = document.createElement('a');
    link.href = url;
    link.target = '_blank';
    link.rel = 'noopener';
    if (!mime) link.download = file.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
}

function handleRequirementUploadClick(event) {
    const button = event.target.closest('button[data-file-action]');
    if (!button) return;
    const row = button.closest('[data-requirement]');
    const id = row.dataset.requirement;
    if (button.dataset.fileAction === 'select') row.querySelector('input[type="file"]').click();
    if (button.dataset.fileAction === 'preview') openPermitFile(requirementFiles.get(id));
    if (button.dataset.fileAction === 'remove') {
        requirementFiles.delete(id);
        renderSelectedFiles();
    }
}

function handleRequirementUploadChange(event) {
    const control = event.target;
    const id = control.closest('[data-requirement]')?.dataset.requirement;
    const requirements = getPermitRequirements();
    if (!requirements.some(item => item.id === id)) return;
    if (control.type === 'file') {
        const file = control.files?.[0];
        control.value = '';
        if (!file) return;
        const error = getPermitFileError(file);
        if (error) { showWizardMsg('error', error); return; }
        if (!requirementFiles.has(id) && requirements.filter(item => requirementFiles.has(item.id)).length >= 20) {
            showWizardMsg('error', 'You can attach up to 20 separate files. Use One Combined File if you need to include more documents.');
            return;
        }
        requirementFiles.set(id, file);
    } else {
        const destination = control.value;
        if (!requirements.some(item => item.id === destination) || requirementFiles.has(destination) || !requirementFiles.has(id)) return;
        requirementFiles.set(destination, requirementFiles.get(id));
        requirementFiles.delete(id);
    }
    renderSelectedFiles();
}

function renderSelectedFiles() {
    const requirements = getPermitRequirements();
    const destinations = requirements.filter(item => !requirementFiles.has(item.id)).map(item =>
        '<option value="' + escHtml(item.id) + '">' + escHtml(item.label) + '</option>'
    ).join('');
    document.getElementById('permitRequirementUploads').innerHTML = renderPermitRequirementGroups(item => {
        const file = requirementFiles.get(item.id);
        const label = escHtml(item.label);
        const fileName = file ? escHtml(file.name) : '';
        return '<div class="permit-requirement-upload" data-requirement="' + escHtml(item.id) + '">'
            + '<div class="permit-requirement-details"><strong>' + label + '</strong>'
            + '<span class="' + (file ? 'permit-file-attached' : 'permit-file-missing') + '">' + (fileName || 'Missing') + '</span></div>'
            + '<div class="permit-requirement-actions"><input type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" hidden>'
            + '<button type="button" class="btn btn-outline" data-file-action="select" aria-label="' + (file ? 'Replace ' : 'Upload ') + label + '">' + (file ? 'Replace' : 'Upload') + '</button>'
            + (file ? '<button type="button" class="btn btn-outline" data-file-action="preview" aria-label="Open ' + fileName + '">' + (/.docx?$/i.test(file.name) ? 'Download' : 'Preview') + '</button>'
                + '<button type="button" class="btn btn-outline" data-file-action="remove" aria-label="Remove ' + fileName + '">Remove</button>'
                + (destinations ? '<select aria-label="Move ' + fileName + ' to another requirement"><option value="">Move to…</option>' + destinations + '</select>' : '') : '')
            + '</div></div>';
    });
    const showCombined = submissionMode === 'single' && !!combinedFile;
    const files = document.getElementById('selected-files-list');
    files.classList.toggle('hidden', !showCombined);
    files.innerHTML = showCombined
        ? '<div class="selected-file-row"><span class="selected-file-name">' + escHtml(combinedFile.name) + '</span>'
            + '<button type="button" class="btn btn-outline" onclick="openPermitFile(combinedFile)">Open file</button>'
            + '<button type="button" class="btn btn-outline" onclick="removeCombinedFile()">Remove</button></div>' : '';
    const checklist = document.getElementById('permitCombinedChecklist');
    checklist.classList.toggle('hidden', !showCombined);
    checklist.innerHTML = showCombined
        ? '<p class="checklist-intro">Confirm the requirements included in this file.</p>' + renderPermitRequirementGroups(item =>
            '<label class="checklist-item"><input type="checkbox" value="' + escHtml(item.id) + '"'
            + (combinedRequirements.has(item.id) ? ' checked' : '') + '> <span>' + escHtml(item.label) + '</span></label>'
        ) : '';
}

function removeCombinedFile() {
    combinedFile = null;
    combinedRequirements.clear();
    renderSelectedFiles();
}

function wizardGoTo(step) {
    [1,2,3,4].forEach(n => {
        document.getElementById(`wpanel-${n}`)?.classList.toggle('active', n === step);
        const s = document.getElementById(`wstep-${n}`);
        if (s) {
            s.classList.toggle('done', n < step);
            s.classList.toggle('active', n === step);
            if (n === step) s.setAttribute('aria-current', 'step');
            else s.removeAttribute('aria-current');
        }
    });
    const msgEl = document.getElementById('wizardMsg');
    if (msgEl) msgEl.style.display = 'none';
    const form = document.getElementById('permitFormPanel');
    if (form) form.scrollTop = 0;
    const wizard = document.getElementById('wizardView');
    if (wizard?.classList.contains('active')) wizard.scrollIntoView({ block: 'start' });
}

function wizardNext(fromStep) {
    if (fromStep === 1) {
        const required = [
            ['w-school-name',     'School name is required.'],
            ['w-school-address',  'School address is required.'],
            ['w-course',          'Course / program is required.'],
            ['w-curriculum-year', 'Curriculum year is required.'],
            ['w-app-type',        'Please select an application type.'],
            ['w-school-year',     'Please select a school year.'],
        ];
        for (const [id, msg] of required) {
            const el = document.getElementById(id);
            if (!el?.value.trim()) { showWizardMsg('error', msg); return; }
        }
        if (updatePermitYearNotice()) return;
        buildChecklist();
        wizardGoTo(2);
    } else if (fromStep === 2) {
        const error = getPermitRecordError();
        if (error) { showWizardMsg('error', error); return; }
        renderSelectedFiles();
        wizardGoTo(3);
    } else if (fromStep === 3) {
        const error = getPermitAttachmentError();
        if (error) { showWizardMsg('error', error); return; }
        buildReviewSummary();
        wizardGoTo(4);
    }
}

function wizardBack(fromStep) { wizardGoTo(fromStep - 1); }

function getPermitAttachmentError() {
    if (submissionMode === 'single' && !combinedFile) return 'Select your combined file first.';
    if (Object.values(getChecklistData()).some(Boolean)) return '';
    return submissionMode === 'single' ? 'Confirm at least one requirement included in the file.' : 'Attach a file to at least one requirement.';
}

function showWizardMsg(type, html) {
    const el = document.getElementById('wizardMsg');
    if (!el) return;
    el.className     = type;
    el.innerHTML     = html;
    el.style.display = 'block';
    el.scrollIntoView({ block: 'nearest' });
    if (type === 'success') setTimeout(() => { el.style.display = 'none'; }, 6000);
}

// ── Review summary ──────────────────────────────────────────────────────────────
function buildReviewSummary() {
    const schoolName  = document.getElementById('w-school-name')?.value   || '—';
    const address     = document.getElementById('w-school-address')?.value || '—';
    const course      = document.getElementById('w-course')?.value          || '—';
    const currYear    = document.getElementById('w-curriculum-year')?.value || '—';
    const appTypeEl   = document.getElementById('w-app-type');
    const appType     = appTypeEl?.options[appTypeEl.selectedIndex]?.text   || '—';
    const schoolYear  = document.getElementById('w-school-year')?.value     || '—';
    const govAuth     = document.getElementById('w-gov-authority')?.value   || '—';
    const checkData   = getChecklistData();
    const total       = Object.keys(checkData).length;
    const ready       = Object.values(checkData).filter(Boolean).length;
    const missing     = total - ready;

    const container = document.getElementById('review-summary');
    if (!container) return;

    const filesList = getPermitRequirements().map(item => {
        const fileName = checkData[item.id] && (submissionMode === 'single' ? combinedFile.name : requirementFiles.get(item.id).name);
        return `<div class="review-file-row permit-requirement-review">
            <span>${escHtml(item.label)}</span>
            <span class="${fileName ? 'permit-file-attached' : 'permit-file-missing'}">${fileName ? escHtml(fileName) : 'Missing'}</span>
        </div>`;
    }).join('') + getPermitRecordChoices().filter(item => !Object.hasOwn(checkData, item.id)).map(item => `
        <div class="review-file-row permit-requirement-review">
            <span>${escHtml(item.label)}</span><span>Not applicable</span>
        </div>`).join('');

    container.innerHTML = `
        <div class="review-row"><span class="review-key">School Name</span><span class="review-val">${escHtml(schoolName)}</span></div>
        <div class="review-row"><span class="review-key">Address</span><span class="review-val">${escHtml(address)}</span></div>
        <div class="review-row"><span class="review-key">Course / Program</span><span class="review-val">${escHtml(course)}</span></div>
        <div class="review-row"><span class="review-key">Curriculum Year(s)</span><span class="review-val">${escHtml(currYear)}</span></div>
        <div class="review-row"><span class="review-key">Application Type</span><span class="review-val">${escHtml(appType)}</span></div>
        <div class="review-row"><span class="review-key">School Year</span><span class="review-val">${escHtml(schoolYear)}</span></div>
        <div class="review-row"><span class="review-key">Gov. Authority Granted</span><span class="review-val">${escHtml(govAuth)}</span></div>
        <div class="review-row">
            <span class="review-key">Checklist</span>
            <span class="review-val">
                <span class="permit-file-attached">${ready} ${submissionMode === 'single' ? 'confirmed' : 'attached'}</span>
                ${missing > 0 ? `<span class="permit-file-missing"> · ${missing} missing</span>` : ''}
            </span>
        </div>
        <div class="review-row">
            <span class="review-key">Requirement files</span>
            <span class="review-val"><div class="review-files-list">${filesList}</div></span>
        </div>
    `;
}

// ── Final submit ─────────────────────────────────────────────────────────────────
async function submitPermitWizard() {
    if (permitDraftBusy || permitSubmitting) return;
    const recordError = getPermitRecordError();
    if (recordError) { wizardGoTo(2); showWizardMsg('error', recordError); return; }
    const attachmentError = getPermitAttachmentError();
    if (attachmentError) { wizardGoTo(3); showWizardMsg('error', attachmentError); return; }
    const schoolYear = document.getElementById('w-school-year')?.value || '';
    if (!schoolYear) { showWizardMsg('error', 'School year is missing.'); return; }
    if (updatePermitYearNotice()) { wizardGoTo(1); return; }

    permitSubmitting = true;
    const btn = document.getElementById('submitPermitBtn');
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting…'; }
    showWizardMsg('info', '<i class="fa-solid fa-spinner fa-spin"></i> Submitting your permit application…');

    const appTypeEl   = document.getElementById('w-app-type');
    const appTypeText = appTypeEl?.options[appTypeEl.selectedIndex]?.text || '';

    const metadata = {
        school_name:     document.getElementById('w-school-name')?.value   || '',
        address:         document.getElementById('w-school-address')?.value || '',
        course:          document.getElementById('w-course')?.value          || '',
        curriculum_year: document.getElementById('w-curriculum-year')?.value || '',
        app_type:        appTypeEl?.value || '',
        app_type_label:  appTypeText,
        gov_authority:   document.getElementById('w-gov-authority')?.value  || '',
        submission_mode: submissionMode,
        conditional_requirement_ids: getConditionalRequirementIds(),
        checklist:       getChecklistData(),
    };

    const fd = new FormData();
    if (submissionMode === 'single') {
        fd.append('file', combinedFile);
    } else {
        const attached = getPermitRequirements().filter(item => requirementFiles.has(item.id));
        attached.forEach(item => fd.append('files[]', requirementFiles.get(item.id)));
        fd.append('file_requirement_ids', JSON.stringify(attached.map(item => item.id)));
        fd.append('file_labels', JSON.stringify(attached.map(item => item.label)));
    }
    fd.append('school_year', schoolYear);
    fd.append('permit_meta', JSON.stringify(metadata));
    const submittedDraft = activePermitDraft;
    if (submittedDraft?.saved) {
        fd.append('draft_id', submittedDraft.id);
        fd.append('draft_revision', submittedDraft.revision);
    }

    try {
        const res  = await fetch(`${PERMIT_API}?action=upload`, {
            method: 'POST', credentials: 'include', body: fd,
        });
        const data = await res.json();

        if (!data.success) {
            showWizardMsg('error', escHtml(data.message || 'Submission failed. Please try again.'));
            if (res.status === 409) await loadApplications();
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit to SDO'; }
            return;
        }

        if (submittedDraft?.id === 'local') await clearLocalPermitDraft().catch(() => {});
        if (appsStatusFilter === 'draft') {
            appsStatusFilter = 'all';
            document.getElementById('permitAppsStatusFilter').value = 'all';
        }
        showWizardMsg('success', '<i class="fa-solid fa-check-circle"></i> School Permit application submitted successfully!');
        await loadApplications();
        showAppsView();
        resetWizard();

    } catch {
        showWizardMsg('error', 'Connection error. Please check your internet and try again.');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit to SDO'; }
    } finally {
        permitSubmitting = false;
    }
}

function resetWizard() {
    activePermitDraft = null;
    requirementFiles.clear();
    selectedPermitRecords.clear();
    document.querySelectorAll('#permitRecordReview input').forEach(input => { input.checked = false; });
    combinedFile = null;
    combinedRequirements.clear();
    ['w-school-name','w-school-address','w-course','w-curriculum-year','w-gov-authority'].forEach(id => {
        const el = document.getElementById(id); if (el) el.value = '';
    });
    const appTypeEl = document.getElementById('w-app-type');
    if (appTypeEl) appTypeEl.value = '';
    setSubmissionMode('multiple');
    wizardGoTo(1);
    const submitBtn = document.getElementById('submitPermitBtn');
    if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit to SDO';
    }
}

// ── View switching: applications list ↔ wizard ──────────────────────────────────
function setPermitBuilderOpen(isOpen) {
    document.getElementById('permitPageHeader')?.classList.toggle('hidden', isOpen);
    document.getElementById('appsView')?.classList.toggle('active', !isOpen);
    document.getElementById('wizardView')?.classList.toggle('active', isOpen);
}

function showAppsView() {
    setPermitBuilderOpen(false);
}

function closePermitWizard() {
    if (permitDraftBusy || permitSubmitting) return;
    showAppsView();
    resetWizard();
}

async function showWizardView(draftId = '') {
    if (permitDraftBusy || permitSubmitting) return;
    permitDraftBusy = true;
    try {
        let draft = null;
        if (draftId === 'local') draft = localPermitDraft;
        else if (draftId) {
            const saved = permitDrafts.find(item => item.id === draftId);
            if (!saved) throw new Error('This draft is no longer available.');
            const attachments = await Promise.all(saved.attachments.map(async attachment => {
                const query = new URLSearchParams({ action: 'draft_file', id: draftId, key: attachment.key, revision: saved.revision });
                const res = await fetch(`${PERMIT_API}?${query}`, { credentials: 'include', cache: 'no-store' });
                if (!res.ok || res.headers.get('Content-Type')?.split(';')[0] !== 'application/octet-stream') {
                    throw new Error('A saved attachment could not be opened. Refresh the list and try again.');
                }
                return [attachment.key, new File([await res.blob()], attachment.name)];
            }));
            const combined = saved.mode === 'single' ? attachments[0]?.[1] ?? null : null;
            draft = { ...saved, saved: true, combinedFile: combined, files: saved.mode === 'multiple' ? attachments : [] };
        }
        if (draftId && !draft) throw new Error('This draft is no longer available.');
        resetWizard();
        populateSchoolYears('w-school-year');
        if (draft) {
            activePermitDraft = { id: draft.id, revision: draft.revision, saved: draft.saved };
            restorePermitDraft(draft);
        }
        else await autoFillFromDashboard();
        updatePermitYearNotice();
        setPermitBuilderOpen(true);
        wizardGoTo(Number(document.querySelector('.wizard-panel.active')?.id.split('-').pop()) || 1);
    } catch (error) {
        const message = document.getElementById('permitAppsNotice');
        message.textContent = error.message || 'The draft could not be opened.';
        message.hidden = false;
    } finally {
        permitDraftBusy = false;
    }
}

async function autoFillFromDashboard() {
    try {
        const res  = await fetch(`${API_BASE}/school-portal-dashboard.php`, { credentials: 'include' });
        const data = await res.json();
        if (data.success && data.data) {
            const school = data.data.school || {};
            const nameEl = document.getElementById('w-school-name');
            if (nameEl && school.name) nameEl.value = school.name;

            const addrEl    = document.getElementById('w-school-address');
            const addrParts = [school.street_address, school.barangay, school.city].filter(p => p && String(p).trim());
            if (addrEl && addrParts.length) addrEl.value = addrParts.join(', ');

            const courseEl = document.getElementById('w-course');
            const levels   = parseLevels(school.levels || school.grade);
            if (courseEl && levels.length) courseEl.value = levels.map(l => LEVEL_LABELS[l] || l).join(', ');

            const currEl = document.getElementById('w-curriculum-year');
            if (currEl && levels.length) currEl.value = levels.map(l => LEVEL_CURRICULUM[l] || l).join('; ');

        }
    } catch { /* Non-fatal — user can fill manually */ }
}

// ── My Permit Applications: load + render ───────────────────────────────────────
async function loadApplications() {
    const content = document.getElementById('appsContent');
    if (content) content.innerHTML = `<div class="saved-docs-empty"><i class="fa-solid fa-spinner fa-spin"></i><p>Loading your applications…</p></div>`;
    try {
        const res  = await fetch(PERMIT_API, { credentials: 'include' });
        const data = await res.json();
        if (!data.success) {
            if (res.status === 401) { window.location.href = 'school-portal.html'; return; }
            throw new Error(data.message || 'Failed to load applications.');
        }
        allApplications = Array.isArray(data.data?.applications) ? data.data.applications : [];
        permitDrafts = Array.isArray(data.data?.drafts) ? data.data.drafts : [];
        document.getElementById('permitAppsNotice').hidden = true;
        const remoteChecklist = data.data?.checklist_definition;
        if (Array.isArray(remoteChecklist) && remoteChecklist.length) {
            GPR3_CHECKLIST = remoteChecklist;
            if (document.getElementById('wizardView')?.classList.contains('active')) {
                buildChecklist();
                if (document.getElementById('wpanel-4')?.classList.contains('active')) buildReviewSummary();
            }
        }
        renderApplications();
        updatePermitYearNotice();
    } catch (err) {
        if (content) content.innerHTML = `<div class="saved-docs-empty"><i class="fa-solid fa-triangle-exclamation"></i><p>${escHtml(err.message || 'Could not load applications.')}</p></div>`;
    } finally {
        const overlay = document.getElementById('loadingOverlay');
        if (overlay) overlay.style.display = 'none';
    }
}

function handleAppsSearch(value) {
    appsSearchTerm = (value || '').toLowerCase().trim();
    renderApplications();
}

function filterApps(status) {
    appsStatusFilter = status;
    const statusFilter = document.getElementById('permitAppsStatusFilter');
    if (statusFilter && statusFilter.value !== status) statusFilter.value = status;
    renderApplications();
}

function appStatusMeta(status) {
    switch (status) {
        case 'approved':  return { css: 'sdc-status-approved',  label: '<i class="fa-solid fa-circle-check"></i> Approved' };
        case 'endorsed':  return { css: 'sdc-status-endorsed',  label: '<i class="fa-solid fa-share"></i> Endorsed' };
        case 'review':    return { css: 'sdc-status-review',    label: '<i class="fa-solid fa-hourglass-half"></i> Under Review' };
        case 'rejected':  return { css: 'sdc-status-rejected',  label: '<i class="fa-solid fa-circle-xmark"></i> Rejected' };
        case 'returned':  return { css: 'sdc-status-returned',  label: '<i class="fa-solid fa-rotate-left"></i> Returned' };
        default:          return { css: 'sdc-status-pending',   label: '<i class="fa-solid fa-clock"></i> Pending' };
    }
}

function renderPermitDraftCard(draft) {
    const { fields } = draft;
    const title = fields['w-course'] || 'School Permit Application';
    const year = fields['w-school-year'];
    const count = draft.attachments?.length ?? (draft.mode === 'single' ? Number(!!draft.combinedFile) : draft.files.length);
    return `
        <div class="saved-doc-card">
            <div class="sdc-header">
                <div class="sdc-icon-wrap"><i class="fa-solid fa-file-shield" aria-hidden="true"></i></div>
                <div class="sdc-title-block">
                    <div class="sdc-card-focus">${escHtml(title)}</div>
                    <div class="sdc-card-context">
                        <span class="sdc-status-badge sdc-draft-status">Draft</span>
                        ${year ? `<span class="sdc-year-tag">S.Y. ${escHtml(year)}</span>` : ''}
                    </div>
                </div>
                <button type="button" class="btn btn-outline permit-draft-delete" data-draft-id="${escHtml(draft.id)}"
                    onclick="deleteSavedPermitDraft(this)" title="Delete draft" aria-label="Delete draft">
                    <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                </button>
            </div>
            <div class="sdc-meta">${draft.updated_at ? `Last updated ${formatDate(draft.updated_at)} · ` : 'Saved in this browser · '}${count} attachment${count === 1 ? '' : 's'}</div>
            <div class="sdc-actions">
                <button type="button" class="btn sdc-open-btn" data-draft-id="${escHtml(draft.id)}" onclick="showWizardView(this.dataset.draftId)">
                    <i class="fa-solid fa-pen" aria-hidden="true"></i> Open Builder
                </button>
            </div>
        </div>`;
}

function renderApplications() {
    const content = document.getElementById('appsContent');
    if (!content) return;

    let apps = allApplications;
    let drafts = localPermitDraft ? [localPermitDraft, ...permitDrafts] : permitDrafts;
    if (!['all', 'draft'].includes(appsStatusFilter)) drafts = [];
    if (appsSearchTerm) drafts = drafts.filter(draft =>
        ['School Permit Application', 'Draft', ...Object.values(draft.fields)].some(value => value.toLowerCase().includes(appsSearchTerm))
    );
    if (appsStatusFilter !== 'all') apps = apps.filter(a => a.status === appsStatusFilter);
    if (appsSearchTerm) {
        apps = apps.filter(a =>
            (a.school_name || '').toLowerCase().includes(appsSearchTerm) ||
            (a.app_type_label || '').toLowerCase().includes(appsSearchTerm) ||
            (a.school_year || '').toLowerCase().includes(appsSearchTerm)
        );
    }

    if (apps.length === 0 && drafts.length === 0) {
        const hasAny = allApplications.length || permitDrafts.length || localPermitDraft;
        content.innerHTML = `<div class="saved-docs-empty">
            <i class="fa-solid ${hasAny ? 'fa-magnifying-glass' : 'fa-file-shield'}" aria-hidden="true"></i>
            <p>${hasAny ? 'No applications match your filters.' : 'No permit applications yet. Click <strong>New Permit Application</strong> to get started.'}</p>
        </div>`;
        return;
    }

    content.innerHTML = `<div class="saved-docs-grid">${drafts.map(renderPermitDraftCard).join('')}${apps.map(app => {
        const meta = appStatusMeta(app.status);
        const canEdit = app.can_correct === true;
        const fileCount = app.files.length;
        const modeLabel = app.submission_mode === 'single' ? 'Combined file' : `${fileCount} file${fileCount !== 1 ? 's' : ''}`;
        const focusLabel = String(app.course || '').trim() || app.app_type_label || 'Permit Application';
        const contextParts = [app.app_type_label, modeLabel].filter(Boolean);

        return `
            <div class="saved-doc-card">
                <div class="sdc-header">
                    <div class="sdc-icon-wrap"><i class="fa-solid fa-file-shield"></i></div>
                    <div class="sdc-title-block">
                        <div class="sdc-card-focus">${escHtml(focusLabel)}</div>
                        <div class="sdc-card-context">
                            <span class="sdc-status-badge ${meta.css}">${meta.label}</span>
                            ${app.school_year ? `<span class="sdc-year-tag">S.Y. ${escHtml(app.school_year)}</span>` : ''}
                        </div>
                    </div>
                </div>

                <div class="sdc-meta">${escHtml(contextParts.join(' · '))}</div>
                <div class="sdc-meta"><i class="fa-regular fa-clock"></i> Submitted ${formatDate(app.submitted_at)}</div>

                <div class="permit-files-row">
                    ${app.files.map(f => `
                        <a class="permit-file-chip" href="${API_BASE}/school-portal-permit-view.php?id=${f.id}" target="_blank" rel="noopener" title="${escHtml(f.file_name)}">
                            <i class="fa-solid fa-file-lines"></i>
                            <span>${escHtml(f.requirement_label || f.file_name)}</span>
                        </a>
                    `).join('')}
                </div>

                ${app.remarks ? `<div class="permit-remarks"><i class="fa-solid fa-comment-dots"></i> ${escHtml(app.remarks)}</div>` : ''}

                <div class="sdc-actions">
                    ${canEdit ? `
                        <button class="btn sdc-open-btn" onclick="openManageModal('${app.batch_id}')">
                            <i class="fa-solid fa-pen"></i> Correct Application
                        </button>
                    ` : `
                        <span class="permit-readonly"><i class="fa-solid fa-lock" aria-hidden="true"></i> ${['pending', 'review'].includes(app.status) ? 'Read-only during SDO review' : 'Read-only application'}</span>
                    `}
                </div>
            </div>
        `;
    }).join('')}</div>`;
}

// ── Manage Application modal ────────────────────────────────────────────────────
let manageBatchId      = null;
let manageNewFiles = [];
let manageFileRequirements = {};
const manageRecordIds = new Set();
const manageConfirmed = new Set();

function getManageRequirements() {
    const type = document.getElementById('m-app-type').value;
    return getPermitChecklistGroups(type, [...manageRecordIds]).flatMap(group => group.items);
}

function isManageCombinedFile(file) {
    return file.is_combined === true;
}

function getManageChecklistData() {
    const app = allApplications.find(item => item.batch_id === manageBatchId);
    const attached = new Set([
        ...Object.values(manageFileRequirements),
        ...manageNewFiles.map(entry => entry.requirement),
    ]);
    return Object.fromEntries(getManageRequirements().map(({ id }) => [
        id, attached.has(id) || (!!app?.files.some(isManageCombinedFile) && manageConfirmed.has(id)),
    ]));
}

function manageRequirementOptions(selected, replaceId = 0) {
    const assigned = new Set(Object.entries(manageFileRequirements).filter(([id]) => Number(id) !== replaceId).map(([, requirement]) => requirement));
    manageNewFiles.forEach(entry => { if (!replaceId || entry.replaceId !== replaceId) assigned.add(entry.requirement); });
    return getManageRequirements().filter(item => !assigned.has(item.id) || item.id === selected).map(item =>
        '<option value="' + escHtml(item.id) + '"' + (item.id === selected ? ' selected' : '') + '>' + escHtml(item.label) + '</option>'
    ).join('');
}

function buildManageChecklist() {
    const app = allApplications.find(item => item.batch_id === manageBatchId);
    const hasCombined = app?.files.some(isManageCombinedFile);
    const checked = getManageChecklistData();
    const rows = getManageRequirements();
    document.getElementById('m-gpr3-checklist').innerHTML = rows.map(item => {
        const label = escHtml(item.label);
        if (hasCombined) {
            return '<label class="checklist-item"><input type="checkbox" value="' + escHtml(item.id) + '"'
                + (manageConfirmed.has(item.id) ? ' checked' : '') + '> <span>' + label + '</span></label>';
        }
        return '<p class="checklist-item"><span>' + label + '</span><strong class="'
            + (checked[item.id] ? 'permit-file-attached">Attached' : 'permit-file-missing">Missing') + '</strong></p>';
    }).join('');
    updateManageChecklistProgress(checked, hasCombined);
    document.getElementById('manageNewRequirement').innerHTML = '<option value="">Choose a requirement</option>' + manageRequirementOptions('');
}

function updateManageChecklistProgress(checklist, hasCombined) {
    const entries = Object.values(checklist);
    const ready = entries.filter(Boolean).length;
    document.getElementById('m-checklist-progress').textContent = ready + '/' + entries.length + (hasCombined ? ' reported ready' : ' attached');
}

function updateManageCombinedChecklist(event) {
    const input = event.target;
    if (input.type !== 'checkbox') return;
    if (input.checked) manageConfirmed.add(input.value);
    else manageConfirmed.delete(input.value);
    updateManageChecklistProgress(getManageChecklistData(), true);
}

function showManageRecordChoices() {
    const type = document.getElementById('m-app-type').value;
    const choices = type === 'new_school' || !type ? [] : GPR3_CHECKLIST.filter(group => group.requiresRecordReview).flatMap(group => group.items);
    document.getElementById('managePermitRecords').classList.toggle('hidden', choices.length === 0);
    document.getElementById('managePermitRecordChoices').innerHTML = choices.map(item =>
        '<label class="checklist-item"><input type="checkbox" value="' + escHtml(item.id) + '"' + (manageRecordIds.has(item.id) ? ' checked' : '') + '><span>'
        + escHtml(item.label) + '</span></label>'
    ).join('');
    updateManageRecordNotice();
    refreshManageAttachments();
}

function updateManageRecordNotice() {
    const records = document.getElementById('managePermitRecords');
    const confirmation = document.getElementById('managePermitRecordConfirmation');
    document.getElementById('manageRecordNotice').hidden = records.classList.contains('hidden')
        || confirmation.classList.contains('hidden') || document.getElementById('managePermitRecordsReviewed').checked;
}

function focusManageRecordReview() {
    const records = document.getElementById('managePermitRecords');
    records.scrollIntoView({ block: 'start' });
    records.querySelector('input').focus({ preventScroll: true });
}

function updateManageRecordChoices() {
    manageRecordIds.clear();
    document.querySelectorAll('#managePermitRecordChoices input:checked').forEach(input => manageRecordIds.add(input.value));
    refreshManageAttachments();
}

function refreshManageAttachments() {
    const app = allApplications.find(item => item.batch_id === manageBatchId);
    if (!app) return;
    buildManageChecklist();
    renderManageExistingFiles(app);
    renderManageNewFiles();
}

function renderManageExistingFiles(app) {
    document.getElementById('manageExistingFiles').innerHTML = app.files.map(file => {
        const id = Number(file.id);
        const assigned = manageFileRequirements[id] || '';
        const queued = manageNewFiles.find(entry => entry.replaceId === id);
        const combined = isManageCombinedFile(file);
        return '<div class="existing-file-row"><div class="manage-file-details">'
            + '<a href="' + API_BASE + '/school-portal-permit-view.php?id=' + id + '" target="_blank" rel="noopener">' + escHtml(file.file_name) + '</a>'
            + (manageFileRequirements[id] === null && file.requirement_label ? '<p>' + escHtml(file.requirement_label) + '</p>' : '')
            + (queued ? '<p>Replacement: ' + escHtml(queued.file.name) + '</p>' : '')
            + (combined ? '<p>Combined file</p>' : '<select aria-label="Requirement for ' + escHtml(file.file_name) + '" onchange="assignManageFile(' + id + ', this.value)">'
                + '<option value="">Unassigned</option>' + (assigned && !getManageRequirements().some(item => item.id === assigned)
                    ? '<option selected value="' + escHtml(assigned) + '">Requirement no longer applies</option>' : '')
                + manageRequirementOptions(assigned, id) + '</select>')
            + '</div><input type="file" id="manageReplacement' + id + '" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" onchange="handleManageReplacement(this, ' + id + ')" hidden>'
            + '<button type="button" class="btn btn-outline" onclick="document.getElementById(\'manageReplacement' + id + '\').click()">Replace</button>'
            + (queued ? '<button type="button" class="btn btn-outline" onclick="removeManageNewFile(' + manageNewFiles.indexOf(queued) + ')">Undo replacement</button>' : '')
            + '</div>';
    }).join('');
}

function assignManageFile(id, requirement) {
    manageFileRequirements[id] = requirement;
    const replacement = manageNewFiles.find(entry => entry.replaceId === id);
    if (replacement) replacement.requirement = requirement;
    refreshManageAttachments();
}

function renderManageNewFiles() {
    const container = document.getElementById('manageNewFilesList');
    const additions = manageNewFiles.filter(entry => !entry.replaceId);
    container.classList.toggle('hidden', additions.length === 0);
    container.innerHTML = additions.map(entry => {
        const requirement = getManageRequirements().find(item => item.id === entry.requirement);
        return '<div class="selected-file-row"><div class="selected-file-info">'
            + '<strong>' + escHtml(requirement?.label || 'Requirement no longer applies') + '</strong>'
            + '<div class="selected-file-name">' + escHtml(entry.file.name) + '</div></div>'
            + '<button type="button" class="btn btn-outline" onclick="openPermitFile(manageNewFiles[' + manageNewFiles.indexOf(entry) + '].file)">Open file</button>'
            + '<button type="button" class="btn btn-outline" onclick="removeManageNewFile(' + manageNewFiles.indexOf(entry) + ')">Remove</button></div>';
    }).join('');
}

function chooseManageNewFile() {
    if (!document.getElementById('manageNewRequirement').value) {
        showManageMsg('error', 'Choose a requirement for the file first.');
        return;
    }
    document.getElementById('manageAddFilesInput').click();
}

function handleManageAddFiles(input) {
    queueManageFile(input, document.getElementById('manageNewRequirement').value, 0);
}

function handleManageReplacement(input, id) {
    queueManageFile(input, manageFileRequirements[id] || '', id);
}

function queueManageFile(input, requirement, replaceId) {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    const error = getPermitFileError(file);
    if (error) { showManageMsg('error', error); return; }
    let previousConfirmations;
    if (allApplications.find(app => app.batch_id === manageBatchId)?.files.some(entry => entry.id === replaceId && isManageCombinedFile(entry))) {
        previousConfirmations = manageNewFiles.find(entry => entry.replaceId === replaceId)?.previousConfirmations ?? [...manageConfirmed];
        manageConfirmed.clear();
        document.querySelector('.manage-checklist-details').open = true;
    }
    manageNewFiles = manageNewFiles.filter(entry => !replaceId || entry.replaceId !== replaceId);
    manageNewFiles.push({ file, requirement, replaceId, previousConfirmations });
    refreshManageAttachments();
}

function removeManageNewFile(index) {
    const [removed] = manageNewFiles.splice(index, 1);
    if (removed?.previousConfirmations) {
        manageConfirmed.clear();
        removed.previousConfirmations.forEach(id => manageConfirmed.add(id));
    }
    refreshManageAttachments();
}

function showManageMsg(type, text) {
    const el = document.getElementById('manageMsg');
    const states = {
        error: ['Check your application', 'fa-circle-exclamation'],
        info: ['Saving application', 'fa-spinner fa-spin'],
        success: ['Application saved', 'fa-circle-check'],
    };
    const [title, icon] = states[type];
    el.dataset.state = type;
    document.getElementById('manageMsgTitle').textContent = title;
    document.getElementById('manageMsgText').textContent = text;
    document.getElementById('manageMsgIcon').className = 'fa-solid ' + icon;
    el.hidden = false;
    if (type === 'error') el.scrollIntoView({ block: 'nearest' });
}

function resetManageSaveButton(app) {
    const button = document.getElementById('manageSaveBtn');
    button.disabled = false;
    button.innerHTML = '<i class="fa-solid fa-floppy-disk"></i> ' + (app?.status === 'returned' ? 'Save and Resubmit' : 'Save Changes');
}

function openManageModal(batchId) {
    const app = allApplications.find(a => a.batch_id === batchId);
    if (!app?.can_correct) return;

    manageBatchId  = batchId;
    manageNewFiles = [];
    manageRecordIds.clear();
    manageConfirmed.clear();
    (app.conditional_requirement_ids || []).forEach(id => manageRecordIds.add(id));
    const combined = app.files.find(isManageCombinedFile);
    if (combined) {
        const confirmations = combined.combined_requirements ?? Object.keys(app.checklist || {}).filter(id => app.checklist[id]);
        confirmations.forEach(id => manageConfirmed.add(id));
    }
    const requirements = GPR3_CHECKLIST.flatMap(group => group.items);
    const assigned = new Set();
    manageFileRequirements = {};
    app.files.forEach(file => {
        if (isManageCombinedFile(file)) return;
        const id = file.requirement_id || requirements.find(item => item.label === file.requirement_label)?.id;
        manageFileRequirements[file.id] = id && !assigned.has(id) ? id : null;
        if (id) assigned.add(id);
    });

    const remarksBanner = document.getElementById('manageRemarksBanner');
    if (remarksBanner) {
        if (app.status === 'returned') {
            remarksBanner.classList.remove('hidden');
            remarksBanner.innerHTML = `
                <div class="permit-remarks" style="margin:0;">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <div>
                        <strong>Returned for correction</strong>${app.remarks ? ' · ' + escHtml(app.remarks) : ''}
                        <div style="font-size:11px;color:#92400e;margin-top:2px;">Make the needed changes below, then save to resubmit for review.</div>
                    </div>
                </div>
            `;
        } else {
            remarksBanner.classList.add('hidden');
            remarksBanner.innerHTML = '';
        }
    }

    document.getElementById('m-school-name').value     = app.school_name || '';
    document.getElementById('m-school-address').value  = app.address || '';
    document.getElementById('m-course').value           = app.course || '';
    document.getElementById('m-curriculum-year').value  = app.curriculum_year || '';
    document.getElementById('m-app-type').value         = app.app_type || '';
    document.getElementById('m-gov-authority').value    = app.gov_authority || '';
    document.getElementById('m-school-year').value = app.school_year || '';

    document.getElementById('m-app-type').onchange = showManageRecordChoices;
    document.getElementById('managePermitRecordsReviewed').checked = false;
    document.getElementById('managePermitRecordConfirmation').classList.toggle('hidden', Array.isArray(app.conditional_requirement_ids));
    document.getElementById('manageRecordInstructions').textContent = Array.isArray(app.conditional_requirement_ids)
        ? 'Select records that are new, changed, or still need to be filed.'
        : 'Select records that are new, changed, or still need to be filed. If none apply, leave the list empty and tick the confirmation below.';
    document.querySelector('.manage-checklist-details').open = false;
    showManageRecordChoices();

    document.getElementById('manageMsg').hidden = true;
    resetManageSaveButton(app);

    document.getElementById('manageModalOverlay')?.classList.add('open');
}

function closeManageModal(event) {
    if (event && event.target.id !== 'manageModalOverlay') return;
    document.getElementById('manageModalOverlay')?.classList.remove('open');
    manageBatchId  = null;
    manageNewFiles = [];
}

async function saveManageModal() {
    if (!manageBatchId) return;

    const schoolName = document.getElementById('m-school-name').value.trim();
    const address     = document.getElementById('m-school-address').value.trim();
    const course      = document.getElementById('m-course').value.trim();
    const currYear    = document.getElementById('m-curriculum-year').value.trim();
    const appTypeEl   = document.getElementById('m-app-type');
    const appType     = appTypeEl.value.trim();
    const appTypeLabel = appTypeEl.options[appTypeEl.selectedIndex]?.text || '';
    const schoolYear  = document.getElementById('m-school-year').value.trim();
    const govAuth     = document.getElementById('m-gov-authority').value.trim();

    if (!schoolName || !address || !course || !currYear || !appType) {
        showManageMsg('error', 'Please complete all required fields before saving.');
        return;
    }
    const app = allApplications.find(item => item.batch_id === manageBatchId);
    updateManageRecordNotice();
    if (!document.getElementById('manageRecordNotice').hidden) {
        document.getElementById('manageMsg').hidden = true;
        focusManageRecordReview();
        return;
    }
    const applicable = new Set(getManageRequirements().map(item => item.id));
    const existingAssignments = manageFileRequirements;
    if ([...Object.values(existingAssignments), ...manageNewFiles.map(entry => entry.requirement)].some(id => id && !applicable.has(id))) {
        showManageMsg('error', 'Reassign or unassign files linked to requirements that no longer apply.');
        return;
    }

    const saveBtn = document.getElementById('manageSaveBtn');
    if (saveBtn) { saveBtn.disabled = true; saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…'; }
    showManageMsg('info', 'Please wait while your changes are saved.');

    const metadata = {
        school_name: schoolName,
        address,
        course,
        curriculum_year: currYear,
        app_type: appType,
        app_type_label: appTypeLabel,
        gov_authority: govAuth,
        checklist: getManageChecklistData(),
        conditional_requirement_ids: appType === 'new_school' ? [] : [...manageRecordIds],
        existing_file_requirements: existingAssignments,
        combined_requirements: [...manageConfirmed].filter(id => applicable.has(id)),
    };

    const fd = new FormData();
    fd.append('batch_id', manageBatchId);
    fd.append('school_year', schoolYear);
    fd.append('permit_meta', JSON.stringify(metadata));
    if (manageNewFiles.length > 0) {
        manageNewFiles.forEach(entry => fd.append('files[]', entry.file));
        fd.append('file_requirement_ids', JSON.stringify(manageNewFiles.map(entry => entry.requirement)));
        fd.append('replace_file_ids', JSON.stringify(manageNewFiles.map(entry => entry.replaceId)));
    }

    try {
        const res  = await fetch(`${PERMIT_API}?action=edit`, { method: 'POST', credentials: 'include', body: fd });
        const data = await res.json();

        if (!data.success) {
            showManageMsg('error', data.message || 'Failed to save changes.');
            resetManageSaveButton(app);
            return;
        }

        showManageMsg('success', app?.status === 'returned' ? 'Your application is back in the review queue.' : 'Your changes were saved.');
        await loadApplications();
        setTimeout(() => { closeManageModal(); }, 900);

    } catch {
        showManageMsg('error', 'Connection error. Please try again.');
        resetManageSaveButton(app);
    }
}


// ── Logout / sidebar (shared boilerplate) ───────────────────────────────────────
async function handleLogout() {
    try { await fetch(`${API_BASE}/logout.php?portal=school`, { method: 'POST', credentials: 'include' }); } catch { }
    [
        'edu_user_id','edu_email','edu_full_name','edu_role','edu_school_approved','edu_account_type',
        'edu_school_name','edu_district_id','edu_school_id','edu_grade',
        'edu_school_id_no','edu_district_name','edu_school_address','edu_profile_picture',
    ].forEach(k => localStorage.removeItem(k));
    window.location.replace('school-portal.html');
}

function toggleSidebar() {
    document.getElementById('sidebar').classList.toggle('mobile-open');
    document.getElementById('sidebarBackdrop').classList.toggle('open');
}
function closeSidebar() {
    document.getElementById('sidebar')?.classList.remove('mobile-open');
    document.getElementById('sidebarBackdrop')?.classList.remove('open');
}

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const manage = document.getElementById('manageModalOverlay');
    if (manage && manage.classList.contains('open')) { closeManageModal(); return; }
});

// ── Init ──────────────────────────────────────────────────────────────────────────
initUI();
Promise.all([loadDashboard(), loadApplications(), loadLocalPermitDraft()]);

window.addEventListener('pageshow', (e) => {
    if (e.persisted) {
        fetch(`${API_BASE}/school-portal-dashboard.php`, { credentials: 'include' })
            .then(r => { if (r.status === 401) window.location.href = 'school-portal.html'; })
            .catch(() => {});
    }
});

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        fetch(`${API_BASE}/school-portal-dashboard.php`, { credentials: 'include' })
            .then(r => { if (r.status === 401) window.location.href = 'school-portal.html'; })
            .catch(() => {});
    }
});
