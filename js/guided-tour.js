// ═══════════════════════════════════════════════════════════════════════════════
// guided-tour.js  —  QATALYST Excel Importer Interactive Guided Tour  v4
// Fixes: auto-detect mode on launch, skip upload step if file already loaded,
//        fileBadge display:'flex' detection, mode auto-selection from app state.
// ═══════════════════════════════════════════════════════════════════════════════

(function () {

const CSS = `
#gtBackdrop, #gtClickCatcher {
    position: fixed;
    inset: 0;
    z-index: 10000;
    pointer-events: none;
    visibility: hidden;
}
#gtBackdrop.gt-visible, #gtClickCatcher.gt-catchable { visibility: visible; }
#gtBackdropSvg { display: block; width: 100%; height: 100%; }
#gtClickCatcher { z-index: 10001; }
#gtClickCatcher.gt-catchable { pointer-events: auto; }

#gtRing {
    position: fixed;
    z-index: 10003;
    border: 2px solid var(--blue);
    border-radius: var(--radius);
    pointer-events: none;
    visibility: hidden;
}
#gtRing.gt-visible { visibility: visible; }

#gtTooltip {
    position: fixed;
    z-index: 10005;
    display: flex;
    flex-direction: column;
    max-height: calc(100dvh - 24px);
    background: var(--white);
    color: var(--ink);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
    visibility: hidden;
}
#gtTooltip.gt-visible { visibility: visible; }
.gt-tip-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 14px 10px 20px;
    background: var(--navy);
    color: var(--white);
    border-bottom: 3px solid #f5d800;
}
.gt-tip-title { font-size: 17px; font-weight: 700; line-height: 1.3; }
.gt-close-btn {
    display: grid;
    place-items: center;
    flex: none;
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: inherit;
    cursor: pointer;
    font: 24px/1 var(--body);
}
.gt-close-btn:hover { background: rgba(255, 255, 255, .14); }
.gt-tip-body {
    padding: 16px 20px;
    overflow-y: auto;
    overscroll-behavior: contain;
    font-size: 14px;
    line-height: 1.5;
}
.gt-tip-body p + p { margin-top: 8px; }
.gt-upload-hint, .gt-missing-warn { color: var(--ink-2); }
.gt-mode-switch {
    display: grid;
    gap: 8px;
    margin-top: 12px;
}
.gt-mode-btn {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--brand);
    font: inherit;
    text-align: left;
    cursor: pointer;
}
.gt-mode-btn:hover { background: var(--brand-faint); border-color: var(--brand-light); }
.gt-mode-btn strong, .gt-mode-btn small { display: block; }
.gt-mode-btn small { margin-top: 2px; color: var(--ink-2); font-size: 13px; }
.gt-mode-btn > i { flex: none; font-size: 13px; }

.gt-tip-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 20px;
    border-top: 1px solid var(--border);
}
.gt-progress { font-size: 13px; color: var(--ink-2); font-variant-numeric: tabular-nums; }
.gt-nav { display: flex; gap: 6px; margin-inline-start: auto; }
.gt-nav-btn {
    min-height: 44px;
    padding: 0 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    background: var(--white);
    color: var(--ink);
    font: 600 13px var(--body);
    cursor: pointer;
}
.gt-nav-btn:hover:not(:disabled) { background: var(--surface); }
.gt-nav-btn.primary { background: var(--blue); color: var(--white); border-color: transparent; }
.gt-nav-btn.primary:hover:not(:disabled) { background: var(--blue-d); }
.gt-nav-btn:disabled { background: var(--surface); color: var(--ink-3); cursor: default; }
#gtTooltip button:focus-visible { outline: 2px solid var(--blue); outline-offset: 2px; }
#gtTooltip .gt-close-btn:focus-visible { outline-color: #f5d800; outline-offset: -2px; }
.gt-trigger-highlight {
    outline: 2px solid var(--blue) !important;
    outline-offset: 3px;
    position: relative;
    z-index: 9999;
}
`;

// ── Step definitions ──────────────────────────────────────────────────────────

const STEPS_SHARED_INTRO = [
    {
        id: 'welcome',
        target: null,
        triggerTarget: null,
        section: null,
        title: 'Excel Importer tour',
        body: `Choose the guide that matches your file.`,
        showModeSwitcher: true,
    },
];

const STEPS_AUTO = [
    {
        id: 'a-upload',
        target: '.upload-drop-zone',
        triggerTarget: '.upload-drop-btn',
        section: 'columns',
        title: 'Upload your file',
        body: `Choose an .xlsx, .xls, or .csv file. The importer checks for a saved configuration that matches its columns.`,
        waitForUpload: true,
    },
    {
        id: 'a-results',
        target: '#resultsSection',
        triggerTarget: null,
        section: 'compute',
        title: 'Review the results',
        body: `Check the respondent count, overall average and response table. Yellow rows mark duplicate responses. Only the first response per email is counted.`,
        missingMsg: 'Results appear here after auto-computation. Upload a file first.',
    },
    {
        id: 'a-consolidated',
        target: '#consolidatedSection',
        triggerTarget: null,
        section: 'compute',
        title: 'Review the consolidated report',
        body: `Check category averages, rating labels and speaker ratings by day before saving.`,
        missingMsg: 'The consolidated report appears below the respondent table after computation.',
    },
    {
        id: 'a-save',
        target: '#saveBtn',
        triggerTarget: '#saveBtn',
        section: 'compute',
        title: 'Save to Database',
        body: `Open the save form to confirm the title and sequence number, enter the speaker names and link a workshop if applicable.`,
        missingMsg: 'This button appears after computation completes.',
    },
    {
        id: 'a-done',
        target: null,
        triggerTarget: null,
        section: null,
        title: 'Automatic import guide complete',
        body: `If a future file has a different column layout, use the Column Mapper to configure it.`,
    },
];

const STEPS_MANUAL = [
    {
        id: 'm-upload',
        target: '.upload-drop-zone',
        triggerTarget: '.upload-drop-btn',
        section: 'columns',
        title: 'Upload your file',
        body: `Choose an .xlsx, .xls, or .csv file. If its columns do not match a saved configuration, the Column Mapper opens.`,
        waitForUpload: true,
    },
    {
        id: 'm-sheets',
        target: '#sheetTabs',
        triggerTarget: '#sheetTabs',
        section: 'columns',
        title: 'Switch worksheets',
        body: `Select a worksheet tab to review its columns. The badge shows the number of score columns configured for that sheet.`,
        missingMsg: 'Sheet tabs appear after you import a file.',
    },
    {
        id: 'm-table',
        target: '#tableWrap',
        triggerTarget: '#tableWrap',
        section: 'columns',
        title: 'Open column settings',
        body: `Select a column header to review its detected type and open Configure Column.`,
        missingMsg: 'The column table appears after you import a file.',
    },
    {
        id: 'm-type',
        target: '.type-tgl',
        triggerTarget: '#ttScore',
        section: 'columns',
        title: 'Set the column type',
        body: `Use <strong>Score</strong> for ratings, <strong>Info</strong> for fields such as name or email, and <strong>Feedback</strong> for written responses.`,
        missingMsg: 'Open Configure Column panel by clicking a column header in the table.',
    },
    {
        id: 'm-category',
        target: '#epCat',
        triggerTarget: '#epCat',
        section: 'columns',
        title: 'Choose a category',
        body: `Assign each column to a category such as Program Management, Resource Speaker or Email. Use <strong>Add New Category</strong> if the category is missing.`,
        missingMsg: 'Open the Configure Column panel first.',
    },
    {
        id: 'm-save-ep',
        target: '.ep-actions',
        triggerTarget: '.ep-actions .btn-primary',
        section: 'columns',
        title: 'Save the column settings',
        body: `Select <strong>Save</strong> to apply the type and category to the selected column.`,
        missingMsg: 'The Save button appears at the bottom of the Configure Column panel.',
    },
    {
        id: 'm-range',
        target: '.range-row',
        triggerTarget: '.range-row .btn-primary',
        section: 'columns',
        title: 'Apply settings to a range',
        body: `Enter the first and last column letters, then select <strong>Apply Range</strong> to assign the same type and category to every column in between.`,
        missingMsg: 'The Apply Range row appears inside the Configure Column panel.',
    },
    {
        id: 'm-similar',
        target: '.ep-actions .btn[onclick*="applyToAllSame"]',
        triggerTarget: '.ep-actions .btn[onclick*="applyToAllSame"]',
        section: 'columns',
        title: 'Apply settings to matching columns',
        body: `Select <strong>Apply to All Similar</strong> to reuse the type and category for repeated criteria, such as ratings for several speakers.`,
        missingMsg: 'This button appears inside the Configure Column panel.',
    },
    {
        id: 'm-stats',
        target: '#statsToggleBtn',
        triggerTarget: '#statsToggleBtn',
        section: 'columns',
        title: 'Check for unmapped columns',
        body: `Open <strong>Column Stats</strong> to check how many columns are still unset before computing.`,
    },
    {
        id: 'm-filters',
        target: '#filterToggleBtn',
        triggerTarget: '#filterToggleBtn',
        section: 'columns',
        title: 'Filter columns by category',
        body: `Open <strong>Filters</strong> and select a category to review its mapped columns.`,
    },
    {
        id: 'm-rules',
        target: '#presetAgree',
        triggerTarget: '#presetAgree',
        section: 'settings',
        title: 'Convert text ratings',
        body: `In <strong>Find &amp; Replace</strong>, choose a preset if your file contains rating labels such as Strongly Agree.`,
    },
    {
        id: 'm-proceed',
        target: '#proceedBar',
        triggerTarget: '#proceedBtn',
        section: 'columns',
        title: 'Save settings and compute',
        body: `Check any remaining unset columns, then select <strong>Save Settings &amp; Compute</strong> to save the mapping.`,
        missingMsg: 'The proceed bar appears at the bottom of the mapper after you import a file.',
    },
    {
        id: 'm-compute',
        target: '#computeBtn',
        triggerTarget: '#computeBtn',
        section: 'compute',
        title: 'Compute the results',
        body: `Select <strong>Compute Results</strong> to calculate category averages and speaker ratings for the consolidated report.`,
    },
    {
        id: 'm-save-db',
        target: '#saveBtn',
        triggerTarget: '#saveBtn',
        section: 'compute',
        title: 'Save to Database',
        body: `Open the save form to confirm the title and sequence number, enter the speaker names and link a workshop if applicable.`,
        missingMsg: 'This button appears after you click ⚡ Compute Results.',
    },
    {
        id: 'm-done',
        target: null,
        triggerTarget: null,
        section: null,
        title: 'Manual import guide complete',
        body: `For another file with the same layout, the importer can reuse the saved column configuration.`,
    },
];

const TOURS = {
    choose: STEPS_SHARED_INTRO,
    auto:   [...STEPS_SHARED_INTRO, ...STEPS_AUTO],
    manual: [...STEPS_SHARED_INTRO, ...STEPS_MANUAL],
};

// ── State ─────────────────────────────────────────────────────────────────────
let tourMode    = 'choose';
let current     = 0;
let injected    = false;
let posRAF      = null;
let waitingForUpload = false;
let _lastHighlightedEl = null;
let _uploadObservers = [];

let backdrop, clickCatcher, ring, tooltip;
let returnFocus;

// ── Check whether a file is already loaded in the app ────────────────────────
function isFileAlreadyLoaded() {
    const badge = document.getElementById('fileBadge');
    const label = document.getElementById('fileNameLabel');
    const badgeVisible = badge && badge.style.display && badge.style.display !== 'none';
    const hasLabel     = label && label.textContent && label.textContent.trim() !== '';
    return badgeVisible && hasLabel;
}

// ── Check whether results have already been computed ─────────────────────────
function isResultsAlreadyComputed() {
    const resultsSection = document.getElementById('resultsSection');
    return resultsSection && !resultsSection.classList.contains('hidden');
}

// ── Auto-detect best tour mode based on current app state ────────────────────
// Returns: 'auto' | 'manual' | 'choose'
function detectTourMode() {
    const fileLoaded   = isFileAlreadyLoaded();
    const hasResults   = isResultsAlreadyComputed();

    // Results exist → clearly auto mode succeeded
    if (hasResults) return 'auto';

    // File is loaded but no results yet — check if mapper is showing (manual flow)
    if (fileLoaded) {
        const mapperContent = document.getElementById('mapperContent');
        const mapperVisible = mapperContent && mapperContent.style.display !== 'none';
        return mapperVisible ? 'manual' : 'auto';
    }

    // No file yet — show chooser
    return 'choose';
}

// ── Find the best starting step index given app state and mode ───────────────
function detectStartStep(mode) {
    const steps = TOURS[mode] || TOURS.choose;

    const fileLoaded = isFileAlreadyLoaded();
    const hasResults = isResultsAlreadyComputed();

    if (mode === 'auto') {
        if (hasResults) {
            // Skip welcome + upload steps — jump straight to results review
            const idx = steps.findIndex(s => s.id === 'a-results');
            return idx >= 0 ? idx : 0;
        }
        if (fileLoaded) {
            // File is loaded, waiting for compute tab
            const idx = steps.findIndex(s => s.id === 'a-results');
            return idx >= 0 ? idx : 0;
        }
        // Start from upload step (skip welcome)
        const idx = steps.findIndex(s => s.id === 'a-upload');
        return idx >= 0 ? idx : 0;
    }

    if (mode === 'manual') {
        if (fileLoaded) {
            // Skip upload step — go to sheet tabs
            const idx = steps.findIndex(s => s.id === 'm-sheets');
            return idx >= 0 ? idx : 0;
        }
        // Start from upload step (skip welcome)
        const idx = steps.findIndex(s => s.id === 'm-upload');
        return idx >= 0 ? idx : 0;
    }

    // 'choose' mode: always show welcome
    return 0;
}

// ── Inject DOM ────────────────────────────────────────────────────────────────
function inject() {
    if (injected) return;
    injected = true;

    const style = document.createElement('style');
    style.id = 'gtStyles';
    style.textContent = CSS;
    document.head.appendChild(style);

    backdrop = document.createElement('div');
    backdrop.id = 'gtBackdrop';
    backdrop.innerHTML = `<svg id="gtBackdropSvg" xmlns="http://www.w3.org/2000/svg">
        <defs>
            <mask id="gtMask">
                <rect width="100%" height="100%" fill="white"/>
                <rect id="gtCutout" rx="10" fill="black"/>
            </mask>
        </defs>
        <rect width="100%" height="100%" fill="rgba(10,31,61,0.52)" mask="url(#gtMask)"/>
    </svg>`;
    document.body.appendChild(backdrop);

    clickCatcher = document.createElement('div');
    clickCatcher.id = 'gtClickCatcher';
    document.body.appendChild(clickCatcher);

    ring = document.createElement('div'); ring.id = 'gtRing';
    document.body.appendChild(ring);

    tooltip = document.createElement('div');
    tooltip.id = 'gtTooltip';
    tooltip.setAttribute('role', 'dialog');
    tooltip.setAttribute('aria-labelledby', 'gtTitle');
    document.body.appendChild(tooltip);

}

// ── Watch for file import — detect display:'flex' correctly ──────────────────
function watchForFileImport() {
    // Disconnect any previous observers to avoid duplicates on re-start
    _uploadObservers.forEach(o => o.disconnect());
    _uploadObservers = [];

    const badge = document.getElementById('fileBadge');
    const label = document.getElementById('fileNameLabel');

    // Helper: fires when a file is detected post-upload
    const onFileDetected = () => {
        if (!waitingForUpload) return;
        // Give the app time to finish its post-upload work (auto-compute, etc.)
        setTimeout(() => {
            if (!waitingForUpload) return;
            stopWaitingForUpload();
            advanceTour();
        }, 900);
    };

    // Watch the badge's style attribute — display goes from 'none' → 'flex'
    if (badge) {
        const obs = new MutationObserver(() => {
            const d = badge.style.display;
            // Matches 'flex', 'block', 'inline-flex' — anything that isn't hidden/empty
            if (d && d !== 'none') onFileDetected();
        });
        obs.observe(badge, { attributes: true, attributeFilter: ['style'] });
        _uploadObservers.push(obs);
    }

    // Also watch the filename label text change as a secondary signal
    if (label) {
        const obsLabel = new MutationObserver(() => {
            if (label.textContent && label.textContent.trim()) onFileDetected();
        });
        obsLabel.observe(label, { childList: true, characterData: true, subtree: true });
        _uploadObservers.push(obsLabel);
    }
}

// ── Enter / exit "waiting for upload" mode ────────────────────────────────────
function startWaitingForUpload() {
    waitingForUpload = true;
    if (clickCatcher)   clickCatcher.classList.remove('gt-catchable');
}

function stopWaitingForUpload() {
    waitingForUpload = false;
}

// ── Key handler ───────────────────────────────────────────────────────────────
function onKey(e) {
    if (!backdrop?.classList.contains('gt-visible')) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        endTour();
        return;
    }
    if (waitingForUpload || e.target.closest?.('input, select, textarea, [contenteditable]')) return;
    if (e.key === 'ArrowRight' && !getSteps()[current].showModeSwitcher) advanceTour();
    if (e.key === 'ArrowLeft') goTo(current - 1);
}

// ── Section helpers ───────────────────────────────────────────────────────────
function getActiveSection() {
    const a = document.querySelector('.tab-btn.active');
    return a ? a.dataset.sec : null;
}
function switchToSection(sec) {
    const btn = document.querySelector(`.tab-btn[data-sec="${sec}"]`);
    if (btn && getActiveSection() !== sec) { btn.click(); return true; }
    return false;
}

function resolveEl(selector) {
    if (!selector) return null;
    for (const sel of selector.split(',').map(s => s.trim())) {
        try {
            const el = document.querySelector(sel);
            if (el?.getClientRects().length && getComputedStyle(el).visibility === 'visible') return el;
        } catch (_) {}
    }
    return null;
}

function clearTriggerHighlight() {
    if (_lastHighlightedEl) {
        _lastHighlightedEl.classList.remove('gt-trigger-highlight');
        _lastHighlightedEl = null;
    }
}
function applyTriggerHighlight(el) {
    clearTriggerHighlight();
    if (!el) return;
    el.classList.add('gt-trigger-highlight');
    _lastHighlightedEl = el;
}

function getSteps() { return TOURS[tourMode] || TOURS.choose; }

// ── Position all overlay elements ─────────────────────────────────────────────
function positionElements(step) {
    const margin = 12;
    const width = Math.min(step.showModeSwitcher ? 425 : 350, window.innerWidth - margin * 2);
    const target = resolveEl(step.target);
    const trigger = resolveEl(step.triggerTarget);
    const rect = target?.getBoundingClientRect();
    const anchor = (trigger || target)?.getBoundingClientRect();
    const cutout = document.getElementById('gtCutout');
    const inset = 5;
    const bounds = rect
        ? { x: rect.left - inset, y: rect.top - inset, width: rect.width + inset * 2, height: rect.height + inset * 2 }
        : { x: 0, y: 0, width: 0, height: 0 };

    for (const [key, value] of Object.entries(bounds)) cutout.setAttribute(key, value);
    Object.assign(ring.style, {
        left: `${bounds.x}px`,
        top: `${bounds.y}px`,
        width: `${bounds.width}px`,
        height: `${bounds.height}px`
    });
    ring.classList.toggle('gt-visible', Boolean(rect));
    tooltip.style.width = `${width}px`;
    const height = tooltip.offsetHeight;
    const viewportHeight = window.innerHeight;
    let left = (window.innerWidth - width) / 2;
    let top = (viewportHeight - height) / 2;

    if (anchor) {
        const below = anchor.bottom + margin;
        const above = anchor.top - height - margin;
        const right = anchor.right + margin;
        const leftOf = anchor.left - width - margin;
        if (right + width <= window.innerWidth - margin || leftOf >= margin) {
            left = right + width <= window.innerWidth - margin ? right : leftOf;
            top = anchor.top;
        } else {
            left = anchor.left + (anchor.width - width) / 2;
            top = below + height <= viewportHeight - margin ? below : above;
        }
    }
    tooltip.style.left = `${Math.max(margin, Math.min(left, window.innerWidth - width - margin))}px`;
    tooltip.style.top = `${Math.max(margin, Math.min(top, viewportHeight - height - margin))}px`;
    tooltip.classList.add('gt-visible');
    backdrop.classList.add('gt-visible');
    clickCatcher.classList.toggle('gt-catchable', !step.triggerTarget && !waitingForUpload);
}

function renderTooltip(step, idx) {
    const isLast = idx === getSteps().length - 1;
    const waiting = step.waitForUpload && !isFileAlreadyLoaded();
    const missing = !resolveEl(step.target) && step.target && step.missingMsg;
    const modeOptions = `
        <div class="gt-mode-switch">
            <button type="button" class="gt-mode-btn" onclick="gtSwitchMode('auto')">
                <span><strong>Automatic import</strong><small>Use a saved configuration for a familiar file.</small></span>
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
            <button type="button" class="gt-mode-btn" onclick="gtSwitchMode('manual')">
                <span><strong>Manual import</strong><small>Map the columns in a file with a new layout.</small></span>
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>`;
    const footer = `
        <div class="gt-tip-footer">
            <span class="gt-progress">${idx} of ${getSteps().length - 1}</span>
            <div class="gt-nav">
                <button type="button" class="gt-nav-btn" onclick="gtGoTo(${idx - 1})">Back</button>
                <button type="button" class="gt-nav-btn primary" ${waiting ? 'disabled' : ''}
                    onclick="${isLast ? 'endTour()' : `gtGoTo(${idx + 1})`}">
                    ${isLast ? 'Done' : 'Next'}
                </button>
            </div>
        </div>`;

    tooltip.innerHTML = `
        <div class="gt-tip-header">
            <h2 id="gtTitle" class="gt-tip-title" tabindex="-1">${step.title}</h2>
            <button type="button" class="gt-close-btn" onclick="endTour()" aria-label="Close tour">&times;</button>
        </div>
        <div class="gt-tip-body">
            <p>${step.body}</p>
            ${missing ? `<p class="gt-missing-warn">${step.missingMsg}</p>` : ''}
            ${waiting ? '<p class="gt-upload-hint">The guide continues after your file loads.</p>' : ''}
            ${step.showModeSwitcher ? modeOptions : ''}
        </div>
        ${step.showModeSwitcher ? '' : footer}`;
}

// ── Show a step ───────────────────────────────────────────────────────────────
function showStep(idx) {
    const steps = getSteps();
    if (idx < 0 || idx >= steps.length) return;
    current = idx;
    const step = steps[idx];

    // Handle waitForUpload — if file is already there, don't pause
    if (step.waitForUpload) {
        if (!isFileAlreadyLoaded()) {
            startWaitingForUpload();
        } else {
            // File already loaded — skip upload step entirely, go to next
            stopWaitingForUpload();
            goTo(idx + 1);
            return;
        }
    } else {
        stopWaitingForUpload();
    }

    if (step.section && getActiveSection() !== step.section) switchToSection(step.section);
    renderTooltip(step, idx);
    const target = resolveEl(step.triggerTarget) || resolveEl(step.target);
    target?.scrollIntoView({ behavior: 'instant', block: 'nearest' });
    applyTriggerHighlight(resolveEl(step.triggerTarget));
    positionElements(step);
    tooltip.querySelector('#gtTitle').focus({ preventScroll: true });
}

// ── Navigation ────────────────────────────────────────────────────────────────
function advanceTour() {
    const steps = getSteps();
    if (current < steps.length - 1) goTo(current + 1);
    else endTour();
}

function goTo(idx) {
    const steps = getSteps();
    if (idx < 0 || idx >= steps.length) return;
    clearTriggerHighlight();
    stopWaitingForUpload();
    tooltip.classList.remove('gt-visible');
    showStep(idx);
}

// ── Mode switching ────────────────────────────────────────────────────────────
function switchMode(mode) {
    if (mode !== 'auto' && mode !== 'manual') return;
    tourMode = mode;
    showStep(detectStartStep(mode));
}

// ── End tour ──────────────────────────────────────────────────────────────────
function endTour() {
    clearTriggerHighlight();
    stopWaitingForUpload();
    _uploadObservers.forEach(o => o.disconnect());
    _uploadObservers = [];
    if (clickCatcher) clickCatcher.classList.remove('gt-catchable');
    [backdrop, ring, tooltip].forEach(el => el?.classList.remove('gt-visible'));
    cancelAnimationFrame(posRAF);
    document.removeEventListener('keydown', onKey);
    returnFocus?.focus({ preventScroll: true });
}

// ── Reposition on scroll/resize ───────────────────────────────────────────────
function onScroll() {
    if (!backdrop || !backdrop.classList.contains('gt-visible')) return;
    cancelAnimationFrame(posRAF);
    posRAF = requestAnimationFrame(() => positionElements(getSteps()[current]));
}
window.addEventListener('scroll', onScroll, true);
window.addEventListener('resize', onScroll);

// ── Public API ────────────────────────────────────────────────────────────────
/**
 * startGuidedTour(startIdx?, mode?)
 *
 * If mode is not provided, it is auto-detected from the current app state:
 *   - Results already computed  → 'auto' tour, starting at results review step
 *   - File loaded, mapper open  → 'manual' tour, starting at sheet tabs step
 *   - File loaded, no mapper    → 'auto' tour, starting at results step
 *   - No file loaded            → 'choose' mode (welcome + mode picker)
 *
 * Passing mode explicitly overrides auto-detection.
 */
window.startGuidedTour = function (startIdx, mode) {
    returnFocus = document.activeElement;
    inject();

    // Re-register key handler (may have been removed by endTour)
    document.removeEventListener('keydown', onKey);
    document.addEventListener('keydown', onKey);

    // Re-attach upload observers (disconnected on endTour)
    watchForFileImport();

    // Auto-detect mode if not explicitly provided
    if (mode === 'auto' || mode === 'manual') {
        tourMode = mode;
    } else {
        tourMode = detectTourMode();
    }

    // Auto-detect start step if not explicitly provided
    const start = (typeof startIdx === 'number') ? startIdx : detectStartStep(tourMode);

    showStep(start);
};

window.gtSwitchMode = switchMode;
window.endTour      = endTour;
window.gtGoTo       = goTo;

})();
