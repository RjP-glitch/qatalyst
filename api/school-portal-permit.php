<?php
/**
 * /api/school-portal-permit.php
 *
 * Dedicated School Permit (DECS Form No. GPR-3) submission endpoint.
 *
 * A single permit "application" can be made up of MULTIPLE files (e.g. one
 * PDF per requirement) OR a single combined file (the whole package merged
 * into one PDF/Word document). Every uploaded file is stored as its own row
 * in `school_submissions` (type = 'permit'), and all files that belong to
 * the same application share a `permit_batch_id` recorded in history_json so
 * they can be grouped back together as one "submission" in the UI.
 *
 * Routing:
 *   GET  (no action)         — list this user's permit applications, grouped by batch
 *   POST ?action=upload      — upload one application (1+ files) as a new batch
 *   POST ?action=edit        — edit application details, and/or add/replace files in a batch
 *
 * All actions require an authenticated portal_user session.
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

if (ob_get_level()) ob_end_clean();
ob_start();

require_once dirname(__DIR__) . '/config/security.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/config/auth_middleware.php';
require_once dirname(__DIR__) . '/config/audit_log.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
setCorsHeaders();
setSecurityHeaders();
handlePreflight();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ---- Helpers -----------------------------------------------------------------

function jsonSuccess($data = [], $msg = 'Success', $code = 200): void {
    ob_end_clean();
    http_response_code($code);
    echo json_encode(['success' => true, 'message' => $msg, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError($msg, $code = 400): void {
    ob_end_clean();
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $msg], JSON_UNESCAPED_SLASHES);
    exit;
}

function normalizePermitStatus(?string $status): string {
    $value = strtolower(str_replace(['_', '-'], ' ', trim((string)$status)));
    $map = [
        'pending review'          => 'pending',
        'under review'            => 'review',
        'rejected'                => 'returned',
        'returned for correction' => 'returned',
        'returned for revision'   => 'returned',
    ];
    return $map[$value] ?? $value;
}

const MAX_FILES_PER_BATCH = 20;
const MAX_FILE_BYTES      = 10 * 1024 * 1024; // 10MB per file
// Documents (Board Resolution, statements, TCT, etc.) plus images — some GPR-3
// requirements (e.g. "Pictures of classrooms, labs, library...") are photos,
// not documents, so both families need to be accepted here.
const ALLOWED_EXTENSIONS  = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];

// ---- Auth (shared by all actions) -------------------------------------------

try {
    $user = authenticate('portal_user');
    if ($user) requireSchoolApproval($user);
    if (!$user) jsonError('Unauthorized. Please sign in.', 401);

    $accountType = $user['account_type'] ?? 'portal_user';
    if ($accountType === 'sdo_personnel') {
        jsonError('Access denied. SDO personnel accounts use the main system dashboard.', 403);
    }
    if ($accountType !== 'portal_user') {
        jsonError('Access denied. This endpoint is only for school portal users.', 403);
    }

    $userId = (int)$user['id'];
    $method = $_SERVER['REQUEST_METHOD'];
    $action = strtolower(trim($_GET['action'] ?? ''));

    // ---- Route ---------------------------------------------------------------

    if ($method === 'GET' && $action === '') {
        handlePermitList($user, $userId);
    } elseif ($method === 'GET' && $action === 'draft_file') {
        handlePermitDraftFile(getDB(), $userId);
    } elseif ($method === 'POST' && $action === 'save_draft') {
        handlePermitDraftSave(getDB(), $userId);
    } elseif ($method === 'POST' && $action === 'delete_draft') {
        handlePermitDraftDelete(getDB(), $userId);
    } elseif ($method === 'POST' && $action === 'upload') {
        handlePermitUpload($user, $userId);
    } elseif ($method === 'POST' && $action === 'edit') {
        handlePermitEdit($user, $userId);
    } elseif ($method === 'POST' && in_array($action, ['delete', 'delete_file'], true)) {
        jsonError('Submitted permit applications and files cannot be deleted by the school.', 403);
    } else {
        jsonError('Method or action not allowed.', 405);
    }

} catch (Throwable $e) {
    error_log(sprintf('school-portal-permit.php [line %d]: %s', $e->getLine(), $e->getMessage()));
    jsonError('Server error. Please try again.', 500);
}

// ---- Shared: GPR-3 checklist definition ---------------------------------------
//
// The checklist requirements now live in the `permit_checklist_items` table
// (see migrations/permit_checklist_items.sql) so SDO admins can add, edit,
// reorder, or retire requirements without a code deploy. gpr3ChecklistDefinition()
// reads from that table; gpr3ChecklistDefinitionFallback() is the old hardcoded
// copy, kept only as a safety net in case the table is missing/empty (e.g. the
// migration hasn't been run yet) so the checklist step never breaks.

function gpr3ChecklistDefinition(PDO $db): array {
    try {
        $stmt = $db->query("
            SELECT section_name, section_order, always_required, app_types,
                   item_key, label, item_order
            FROM permit_checklist_items
            WHERE is_active = 1
            ORDER BY section_order ASC, item_order ASC, id ASC
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('gpr3ChecklistDefinition: falling back to hardcoded checklist — ' . $e->getMessage());
        $rows = [];
    }

    if (!$rows) {
        return gpr3ChecklistDefinitionFallback();
    }

    $sections = [];
    foreach ($rows as $row) {
        $sectionName = (string)$row['section_name'];
        if (!isset($sections[$sectionName])) {
            $always = (bool)$row['always_required'];
            $appTypes = array_values(array_filter(array_map('trim', explode(',', (string)($row['app_types'] ?? '')))));
            $sections[$sectionName] = [
                'section' => $sectionName,
                'order'   => (int)$row['section_order'],
                'always'  => $always,
                'requiresRecordReview' => strcasecmp(trim($sectionName), 'For New Schools or Schools with Recent Changes') === 0,
                'items'   => [],
            ];
            if (!$always) $sections[$sectionName]['appTypes'] = $appTypes;
        }
        $sections[$sectionName]['items'][] = [
            'id'    => $row['item_key'],
            'label' => $row['label'],
        ];
    }

    $result = array_values($sections);
    usort($result, fn($a, $b) => $a['order'] <=> $b['order']);
    foreach ($result as &$section) unset($section['order']);
    return $result;
}

function gpr3ChecklistDefinitionFallback(): array {
    return [
        [
            'section' => 'For All Applicants',
            'always'  => true,
            'items'   => [
                ['id' => 'board_resolution',      'label' => 'Board Resolution — certified by the Corporate Secretary'],
                ['id' => 'stmt_philosophy',       'label' => 'Statement of Philosophy and Goals of the course'],
                ['id' => 'stmt_demand',           'label' => 'Statement on demand for graduates'],
                ['id' => 'stmt_students',         'label' => 'Statement on prospective students'],
                ['id' => 'stmt_existing_schools', 'label' => 'Statement on existing schools offering the same course within the province/city'],
                ['id' => 'admin_list',            'label' => 'List of school administrators — educationally qualified, full-time, salaries per standard'],
                ['id' => 'non_teaching_list',     'label' => 'List of academic non-teaching personnel — qualified with valid contracts'],
                ['id' => 'athletics_list',        'label' => 'List of athletic facilities, equipment, supplies and materials'],
                ['id' => 'school_bond',           'label' => 'School Bond documents properly submitted'],
                ['id' => 'proposed_budget',       'label' => 'Proposed budget for the succeeding school year — approved by Board'],
            ],
        ],
        [
            'section'  => 'For New Schools or Schools with Recent Changes',
            'always'   => false,
            'appTypes' => ['new_school', 'recognition'],
            'requiresRecordReview' => true,
            'items'    => [
                ['id' => 'articles_of_inc',   'label' => "Articles of Incorporation & By-Laws — in school's name, SEC-registered"],
                ['id' => 'tct',                'label' => "Transfer Certificate of Title (TCT) — in school's name, total area adequate"],
                ['id' => 'lease_or_affidavit', 'label' => 'Contract of Lease or Affidavit of Ownership'],
                ['id' => 'location_desc',      'label' => 'Location description — far from noise, unpleasant odor, and dust'],
                ['id' => 'campus_plan',        'label' => 'Campus development & landscaping plans'],
                ['id' => 'building_ownership', 'label' => "Document(s) of Ownership of school building(s)"],
                ['id' => 'cert_occupancy',     'label' => 'Certificate of Occupancy — signed by proper city/municipal authorities'],
                ['id' => 'school_pictures',    'label' => 'Pictures of classrooms, labs, library, medical/dental, canteen'],
            ],
        ],
        [
            'section'  => 'For New Courses / Programs',
            'always'   => false,
            'appTypes' => ['new_course'],
            'items'    => [
                ['id' => 'retirement_plan',     'label' => 'Copy of Retirement Plan — registered with the SEC'],
                ['id' => 'financial_statement', 'label' => 'Latest Financial Statement — certified by independent CPA'],
                ['id' => 'proposed_curriculum', 'label' => 'Proposed Curriculum — per DepEd standards, approved by DepEd'],
                ['id' => 'tuition_fees',        'label' => 'Proposed tuition and other school fees — approved per DepEd guidelines'],
                ['id' => 'new_teaching_staff',  'label' => 'List of new teaching/academic staff — qualified, valid contracts'],
                ['id' => 'lab_facilities',      'label' => 'List of laboratory facilities, equipment, furniture, supplies'],
                ['id' => 'library_holdings',    'label' => 'List of library holdings — certified by school head'],
                ['id' => 'inspection_fee',      'label' => 'Inspection and Application Fees paid'],
            ],
        ],
    ];
}

// ---- Action: LIST -------------------------------------------------------------

/**
 * GET /api/school-portal-permit.php
 *
 * Returns this user's permit applications. Each application is one or more
 * files that share a permit_batch_id, grouped into a single object so the
 * frontend can render "1 application = 1 card" even when it has many files.
 */
function handlePermitList(array $user, int $userId): void {
    $db = getDB();

    $schoolType      = strtolower(trim((string)($user['school_type'] ?? '')));
    $isPrivate       = str_contains($schoolType, 'private');
    $privateSchoolId = ((int)($user['private_school_id'] ?? 0) ?: null);
    $publicSchoolId  = ((int)($user['school_id'] ?? 0) ?: null);

    if (!$privateSchoolId && !$publicSchoolId) {
        jsonError('No school linked to your account. Please contact your administrator.', 403);
    }

    $schoolScopeSQL    = '';
    $schoolScopeParams = [];
    if ($isPrivate && $privateSchoolId) {
        $schoolScopeSQL = 'private_school_id = :private_school_id';
        $schoolScopeParams[':private_school_id'] = $privateSchoolId;
    } elseif (!$isPrivate && $publicSchoolId) {
        $schoolScopeSQL = 'school_id = :school_id';
        $schoolScopeParams[':school_id'] = $publicSchoolId;
    } elseif ($privateSchoolId && $publicSchoolId) {
        $schoolScopeSQL = '(private_school_id = :private_school_id OR school_id = :school_id)';
        $schoolScopeParams[':private_school_id'] = $privateSchoolId;
        $schoolScopeParams[':school_id'] = $publicSchoolId;
    } elseif ($privateSchoolId) {
        $schoolScopeSQL = 'private_school_id = :private_school_id';
        $schoolScopeParams[':private_school_id'] = $privateSchoolId;
    } else {
        $schoolScopeSQL = 'school_id = :school_id';
        $schoolScopeParams[':school_id'] = $publicSchoolId;
    }

    $search = trim($_GET['search'] ?? '');
    $where  = ["type = 'permit'", $schoolScopeSQL];
    $params = $schoolScopeParams;

    if ($search !== '') {
        $where[]           = '(title LIKE :search OR file_name LIKE :search)';
        $params[':search'] = '%' . $search . '%';
    }

    $whereSQL = implode(' AND ', $where);

    $stmt = $db->prepare("
        SELECT id, user_id, title, file_name, file_path, file_size, status, remarks,
               indorsement_count, submitted_at, updated_at, school_year,
               document_type, history_json
        FROM school_submissions
        WHERE {$whereSQL}
        ORDER BY submitted_at DESC
        LIMIT 500
    ");
    foreach ($params as $key => $val) { $stmt->bindValue($key, $val); }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group rows by permit_batch_id (fall back to a per-row pseudo-batch for
    // legacy rows uploaded before batching existed, so nothing is lost).
    $batches = [];
    foreach ($rows as $row) {
        $meta = [];
        if (!empty($row['history_json'])) {
            $decoded = json_decode((string)$row['history_json'], true);
            $meta = extractGpr3Meta($decoded);
        }
        $batchId = trim((string)($meta['permit_batch_id'] ?? ''));
        if ($batchId === '') $batchId = 'legacy-' . $row['id'];

        if (!isset($batches[$batchId])) {
            $batches[$batchId] = [
                'batch_id'        => $batchId,
                'school_name'     => $meta['school_name']     ?? '',
                'address'         => $meta['address']         ?? '',
                'course'          => $meta['course']          ?? '',
                'curriculum_year' => $meta['curriculum_year'] ?? '',
                'app_type'        => $meta['app_type']         ?? '',
                'app_type_label'  => $meta['app_type_label']   ?? ($row['document_type'] ?? ''),
                'gov_authority'   => $meta['gov_authority']    ?? '',
                'school_year'     => $row['school_year']       ?: ($meta['school_year'] ?? ''),
                'checklist'       => is_array($meta['checklist'] ?? null) ? $meta['checklist'] : [],
                'conditional_requirement_ids' => $meta['conditional_requirement_ids'] ?? null,
                'submission_mode' => $meta['submission_mode']  ?? (count($rows) > 1 ? 'multiple' : 'single'),
                'status'          => normalizePermitStatus($row['status'] ?? ''),
                'remarks'         => $row['remarks'] ?? '',
                'submitted_at'    => $row['submitted_at'],
                'updated_at'      => $row['updated_at'],
                'can_correct'     => true,
                'files'           => [],
            ];
        }

        // A batch is only as "done" as its least-resolved file; surface the
        // most actionable status (returned/review > pending > approved).
        $rank = ['returned' => 3, 'rejected' => 3, 'review' => 2, 'pending' => 1, 'approved' => 0, 'endorsed' => 0];
        $curStatus = normalizePermitStatus($row['status'] ?? '');
        $batches[$batchId]['can_correct'] = $batches[$batchId]['can_correct']
            && $curStatus === 'returned' && (int)$row['user_id'] === $userId;
        $curRank   = $rank[$curStatus] ?? 1;
        $bestRank  = $rank[$batches[$batchId]['status']] ?? 1;
        if ($curRank > $bestRank) {
            $batches[$batchId]['status']  = $curStatus;
            $batches[$batchId]['remarks'] = $row['remarks'] ?? '';
        }
        if (strtotime((string)$row['submitted_at']) > strtotime((string)$batches[$batchId]['submitted_at'])) {
            $batches[$batchId]['submitted_at'] = $row['submitted_at'];
        }

        $batches[$batchId]['files'][] = [
            'id'                => (int)$row['id'],
            'file_name'         => $row['file_name'],
            'file_path'         => $row['file_path'],
            'file_size'         => (int)$row['file_size'],
            'status'            => $curStatus,
            'remarks'           => $row['remarks'] ?? '',
            'indorsement_count' => (int)$row['indorsement_count'],
            'submitted_at'      => $row['submitted_at'],
            'requirement_label' => $meta['file_label'] ?? '',
            'requirement_id'    => $meta['file_requirement_id'] ?? null,
            'is_combined'       => isPermitCombinedUpload($meta),
            'combined_requirements' => $meta['combined_requirements'] ?? null,
        ];
    }

    $applications = array_values($batches);
    usort($applications, fn($a, $b) => strtotime((string)$b['submitted_at']) <=> strtotime((string)$a['submitted_at']));

    jsonSuccess([
        'applications' => $applications,
        'drafts' => listPermitDrafts($db, $userId),
        'checklist_definition' => gpr3ChecklistDefinition($db),
    ]);
}

function ensurePermitDraftsTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_permit_drafts (
        id CHAR(36) NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        payload_json LONGTEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_permit_drafts_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function listPermitDrafts(PDO $pdo, int $userId): array {
    ensurePermitDraftsTable($pdo);
    $stmt = $pdo->prepare('SELECT id, payload_json, updated_at FROM school_permit_drafts WHERE user_id = ? ORDER BY updated_at DESC');
    $stmt->execute([$userId]);
    $drafts = [];
    foreach ($stmt as $row) {
        $draft = json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        foreach ($draft['attachments'] as &$file) unset($file['path']);
        unset($file);
        $drafts[] = ['id' => $row['id'], 'updated_at' => $row['updated_at']] + $draft;
    }
    return $drafts;
}

function getPermitDraft(PDO $pdo, int $userId, string $id, bool $forUpdate = false): ?array {
    $stmt = $pdo->prepare('SELECT payload_json FROM school_permit_drafts WHERE id = ? AND user_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $stmt->execute([$id, $userId]);
    $payload = $stmt->fetchColumn();
    return $payload === false ? null : json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
}

function handlePermitDraftSave(PDO $pdo, int $userId): void {
    ensurePermitDraftsTable($pdo);
    $id = trim((string)($_POST['draft_id'] ?? ''));
    $draft = json_decode((string)($_POST['draft'] ?? ''), true);
    $keys = json_decode((string)($_POST['file_keys'] ?? '[]'), true);
    $uploads = $_FILES['files'] ?? [];
    if (!preg_match('/^[a-f0-9-]{36}$/D', $id) || !is_array($draft)
        || !is_string($draft['revision'] ?? null) || strlen($draft['revision']) > 64
        || !is_array($draft['fields'] ?? null) || !is_array($draft['records'] ?? null)
        || !is_array($draft['combinedRequirements'] ?? null) || !in_array($draft['mode'] ?? '', ['single', 'multiple'], true)
        || !in_array($draft['step'] ?? 0, [1, 2, 3, 4], true) || !is_array($keys) || !array_is_list($keys)
        || !is_array($uploads['name'] ?? []) || count($keys) > MAX_FILES_PER_BATCH || count($keys) !== count($uploads['name'] ?? [])) {
        jsonError('Invalid draft details or attachment limit exceeded.', 422);
    }
    foreach ($draft['fields'] as $value) {
        if (!is_string($value)) jsonError('Invalid draft field.', 422);
    }
    foreach (array_merge($draft['records'], $draft['combinedRequirements']) as $value) {
        if (!is_string($value)) jsonError('Invalid draft requirement.', 422);
    }
    $draft = array_intersect_key($draft, array_flip(['fields', 'records', 'combinedRequirements', 'mode', 'step', 'revision', 'recordChoice']));
    $draft['recordChoice'] = in_array($draft['recordChoice'] ?? '', ['selected', 'none'], true) ? $draft['recordChoice'] : null;
    if ($draft['mode'] === 'single' && $keys !== [] && $keys !== ['combined']) {
        jsonError('Choose one combined file for this draft.', 422);
    }
    $names = $files = [];
    foreach ($keys as $index => $key) {
        if (!is_string($key) || $key === '' || isset($names[$key])) jsonError('Invalid attachment assignment.', 422);
        $file = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $field) $file[$field] = $uploads[$field][$index];
        $files[$key] = $file;
        $names[$key] = validatePermitFile($file);
    }
    $draft['attachments'] = [];
    $newPaths = [];
    $pdo->beginTransaction();
    try {
        $previous = getPermitDraft($pdo, $userId, $id, true);
        if (!empty($_POST['existing']) && !$previous) throw new RuntimeException('This draft is no longer available.', 409);
        if ($previous && $previous['revision'] !== ($_POST['previous_revision'] ?? '') && $previous['revision'] !== $draft['revision']) {
            throw new RuntimeException('This draft was updated elsewhere. Reopen it before saving.', 409);
        }
        foreach ($files as $key => $file) {
            $stored = storePermitFile($file, $names[$key], $userId, true);
            $newPaths[] = $stored['relative_path'];
            $draft['attachments'][] = ['key' => (string)$key, 'name' => $names[$key], 'path' => $stored['relative_path']];
        }
        $payload = json_encode($draft, JSON_THROW_ON_ERROR);
        if ($previous) {
            $stmt = $pdo->prepare('UPDATE school_permit_drafts SET payload_json = ? WHERE id = ? AND user_id = ?');
        } else {
            $stmt = $pdo->prepare('INSERT INTO school_permit_drafts (payload_json, id, user_id) VALUES (?, ?, ?)');
        }
        $stmt->execute([$payload, $id, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        foreach ($newPaths as $path) removeManagedPermitFile($path, $userId);
        if ($e->getCode() === 409) jsonError($e->getMessage(), 409);
        throw $e;
    }
    foreach ($previous['attachments'] ?? [] as $file) removeManagedPermitFile($file['path'], $userId);
    jsonSuccess(['id' => $id], 'Draft saved.');
}

function handlePermitDraftDelete(PDO $pdo, int $userId): void {
    ensurePermitDraftsTable($pdo);
    $body = json_decode(file_get_contents('php://input'), true);
    $id = (string)($body['id'] ?? '');
    $pdo->beginTransaction();
    try {
        $draft = deletePermitDraft($pdo, $userId, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if (!$draft) jsonError('Draft not found.', 404);
    foreach ($draft['attachments'] as $file) removeManagedPermitFile($file['path'], $userId);
    jsonSuccess([], 'Draft deleted.');
}

function deletePermitDraft(PDO $pdo, int $userId, string $id): ?array {
    $draft = getPermitDraft($pdo, $userId, $id, true);
    if ($draft) $pdo->prepare('DELETE FROM school_permit_drafts WHERE id = ? AND user_id = ?')->execute([$id, $userId]);
    return $draft;
}

function handlePermitDraftFile(PDO $pdo, int $userId): void {
    ensurePermitDraftsTable($pdo);
    $draft = getPermitDraft($pdo, $userId, (string)($_GET['id'] ?? ''));
    if ($draft && $draft['revision'] !== ($_GET['revision'] ?? '')) jsonError('This draft was updated. Reopen it to load its attachments.', 409);
    foreach ($draft['attachments'] ?? [] as $file) {
        if ($file['key'] !== ($_GET['key'] ?? '')) continue;
        $path = dirname(__DIR__) . '/' . $file['path'];
        $stream = @fopen($path, 'rb');
        if (!$stream) break;
        ob_end_clean();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment');
        header('Cache-Control: private, no-store');
        fpassthru($stream);
        fclose($stream);
        exit;
    }
    jsonError('Draft attachment not found.', 404);
}

// ---- Shared upload validation ------------------------------------------------

function validatePermitFile(array $file): string {
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'A file exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE  => 'A file exceeds the form size limit.',
            UPLOAD_ERR_PARTIAL    => 'A file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No file uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary upload folder.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write an uploaded file.',
            UPLOAD_ERR_EXTENSION  => 'Upload blocked by server extension.',
        ];
        jsonError($uploadErrors[(int)$file['error']] ?? 'Upload failed.', 400);
    }

    $fileSize = (int)($file['size'] ?? 0);
    if ($fileSize <= 0)               jsonError("File \"{$file['name']}\" appears to be empty.", 400);
    if ($fileSize > MAX_FILE_BYTES)   jsonError("File \"{$file['name']}\" is too large. Maximum size is 10MB per file.", 413);

    $originalName = sanitizeFilename((string)($file['name'] ?? ''));
    if ($originalName === '') jsonError('Invalid filename.', 400);

    if (!isAllowedFileExtension($originalName, ALLOWED_EXTENSIONS)) {
        jsonError("File \"{$originalName}\" is not an allowed type. Only PDF, DOC, DOCX, JPG, and PNG are accepted.", 422);
    }
    if (!validateFileMimeType((string)$file['tmp_name'], $originalName)) {
        jsonError("File \"{$originalName}\" content does not match its extension.", 422);
    }

    return $originalName;
}

function storePermitFile(array $file, string $originalName, int $userId, bool $transactional = false): array {
    $basePath  = dirname(__DIR__);
    $uploadDir = $basePath . '/api/uploads/school_submissions/' . $userId;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        if ($transactional) throw new RuntimeException('Could not initialize upload directory.');
        jsonError('Could not initialize upload directory.', 500);
    }

    $ext        = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $storedName = sprintf('permit_%d_%s.%s', time(), bin2hex(random_bytes(8)), $ext);
    $absPath    = $uploadDir . '/' . $storedName;

    if (!move_uploaded_file((string)$file['tmp_name'], $absPath)) {
        if ($transactional) throw new RuntimeException('Failed to store permit file.');
        jsonError("Failed to store file \"{$originalName}\".", 500);
    }

    return [
        'relative_path' => 'api/uploads/school_submissions/' . $userId . '/' . $storedName,
        'size'          => (int)$file['size'],
    ];
}

// ---- Action: UPLOAD -----------------------------------------------------------

function getApplicablePermitRequirements(array $groups, string $appType, ?array $conditionalIds = null): array {
    $requirements = [];
    foreach ($groups as $group) {
        if ($conditionalIds !== null && !empty($group['requiresRecordReview'])) {
            foreach ($group['items'] as $item) {
                if ($appType === 'new_school' || (in_array($appType, ['recognition', 'new_course'], true) && in_array($item['id'], $conditionalIds, true))) {
                    $requirements[$item['id']] = $item['label'];
                }
            }
            continue;
        }
        if (!$group['always'] && !in_array($appType, $group['appTypes'] ?? [], true)) continue;
        foreach ($group['items'] as $item) $requirements[$item['id']] = $item['label'];
    }
    return $requirements;
}

function getNotApplicablePermitRecords(array $groups, string $appType, ?array $conditionalIds): array {
    if ($conditionalIds === null || !in_array($appType, ['recognition', 'new_course'], true)) return [];
    $excluded = [];
    foreach ($groups as $group) {
        if (empty($group['requiresRecordReview'])) continue;
        foreach ($group['items'] as $item) {
            if (!in_array($item['id'], $conditionalIds, true)) $excluded[$item['id']] = $item['label'];
        }
    }
    return $excluded;
}

function resolvePermitRequirementAttachments(array $groups, string $appType, string $mode, array $requirementIds, array $confirmed, int $fileCount, ?array $conditionalIds = null): array {
    $requirements = getApplicablePermitRequirements($groups, $appType, $conditionalIds);
    $checklist = array_fill_keys(array_keys($requirements), false);
    $labels = [];
    if ($mode === 'multiple') {
        if (!array_is_list($requirementIds) || count($requirementIds) !== $fileCount) {
            jsonError('Choose one requirement for each uploaded file.', 422);
        }
        foreach ($requirementIds as $id) {
            if (!is_string($id) || !array_key_exists($id, $checklist) || $checklist[$id]) {
                jsonError('Each file must have a different requirement for this application type.', 422);
            }
            $checklist[$id] = true;
            $labels[] = $requirements[$id];
        }
    } else {
        if ($fileCount !== 1 || $requirementIds) jsonError('Select one combined file.', 422);
        if ($conditionalIds !== null && array_diff_key(array_filter($confirmed), $checklist)) {
            jsonError('The combined file includes a requirement outside this checklist. Review your selections and try again.', 422);
        }
        foreach ($checklist as $id => $included) $checklist[$id] = ($confirmed[$id] ?? false) === true;
        if (!in_array(true, $checklist, true)) jsonError('Confirm at least one requirement included in the combined file.', 422);
    }
    return [$checklist, $labels];
}

/**
 * Creates one application batch from files[] or a single combined file.
 * New clients send an explicit submission_mode in permit_meta, and for
 * separate files, a file_requirement_ids array matching files[] order.
 * Legacy clients can still send file_labels and their saved checklist.
 */
function normalizePermitSchoolYear(string $year): string {
    if (!preg_match('/^([0-9]{4})\s*[-–—]\s*([0-9]{4})$/uD', trim($year), $parts)
        || (int)$parts[1] + 1 !== (int)$parts[2]) return '';
    return $parts[1] . '-' . $parts[2];
}

function currentPermitSchoolYearStart(): int {
    $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    return (int)$today->format('Y') - ((int)$today->format('n') < 6 ? 1 : 0);
}

function handlePermitUpload(array $user, int $userId): void {
    $submitterName = trim((string)($user['full_name'] ?? '')) ?: trim((string)($user['email'] ?? '')) ?: 'School';

    $files = [];
    $requestMode = 'single';
    if (!empty($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
        $requestMode = 'multiple';
        $count = count($_FILES['files']['name']);
        if ($count > MAX_FILES_PER_BATCH) {
            jsonError('Too many files. Maximum is ' . MAX_FILES_PER_BATCH . ' files per application.', 413);
        }
        for ($i = 0; $i < $count; $i++) {
            if ((int)$_FILES['files']['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            $files[] = [
                'name'     => $_FILES['files']['name'][$i],
                'type'     => $_FILES['files']['type'][$i],
                'tmp_name' => $_FILES['files']['tmp_name'][$i],
                'error'    => $_FILES['files']['error'][$i],
                'size'     => $_FILES['files']['size'][$i],
            ];
        }
    } elseif (!empty($_FILES['file']) && isset($_FILES['file']['error'])) {
        $files[] = $_FILES['file'];
    }

    if (empty($files)) jsonError('No file(s) uploaded.', 400);

    $permitMetaRaw = trim($_POST['permit_meta'] ?? '');
    if ($permitMetaRaw === '') jsonError('Application details are required.', 422);
    $permitMeta = json_decode($permitMetaRaw, true);
    if (!is_array($permitMeta)) jsonError('Invalid application details.', 422);

    $schoolName = trim((string)($permitMeta['school_name'] ?? ''));
    $appType    = trim((string)($permitMeta['app_type'] ?? ''));
    $schoolYear = normalizePermitSchoolYear((string)($_POST['school_year'] ?? ''));
    if ($schoolName === '') jsonError('School name is required.', 422);
    if ($appType === '')    jsonError('Application type is required.', 422);
    if ($schoolYear === '') jsonError('Select a valid school year.', 422);
    if ((int)substr($schoolYear, 0, 4) < currentPermitSchoolYearStart()) {
        jsonError('Choose the current school year or a future school year.', 422);
    }

    $fileLabelsRaw = trim($_POST['file_labels'] ?? '');
    $fileLabels    = [];
    if ($fileLabelsRaw !== '') {
        $decodedLabels = json_decode($fileLabelsRaw, true);
        if (is_array($decodedLabels)) $fileLabels = $decodedLabels;
    }

    $pdo = getDB();
    $mode = count($files) > 1 ? 'multiple' : 'single';
    $requirementIds = [];
    $conditionalIds = null;
    $notApplicableRecords = [];
    if (array_key_exists('submission_mode', $permitMeta)) {
        $mode = $permitMeta['submission_mode'];
        if ($mode !== $requestMode || (isset($_FILES['file']) && isset($_FILES['files']))) {
            jsonError('The selected upload mode does not match the files.', 422);
        }
        $requirementIds = json_decode($_POST['file_requirement_ids'] ?? '[]', true);
        if (!is_array($requirementIds)) jsonError('Invalid requirement assignments.', 422);
        $groups = gpr3ChecklistDefinition($pdo);
        if (array_key_exists('conditional_requirement_ids', $permitMeta)) {
            $conditionalIds = $permitMeta['conditional_requirement_ids'];
            $recordIds = [];
            foreach ($groups as $group) {
                if (!empty($group['requiresRecordReview'])) $recordIds = array_merge($recordIds, array_column($group['items'], 'id'));
            }
            if (!in_array($appType, ['new_school', 'recognition', 'new_course'], true)
                || !is_array($conditionalIds) || !array_is_list($conditionalIds)
                || count($conditionalIds) > count($recordIds)) {
                jsonError('Review the school records selected for this application.', 422);
            }
            $seenIds = [];
            foreach ($conditionalIds as $id) {
                if (!is_string($id) || !in_array($id, $recordIds, true) || isset($seenIds[$id])) {
                    jsonError('One or more selected school records do not apply.', 422);
                }
                $seenIds[$id] = true;
            }
            if ($appType === 'new_school') $conditionalIds = $recordIds;
        }
        [$permitMeta['checklist'], $fileLabels] = resolvePermitRequirementAttachments(
            $groups, $appType, $mode, $requirementIds,
            is_array($permitMeta['checklist'] ?? null) ? $permitMeta['checklist'] : [], count($files), $conditionalIds
        );
        $notApplicableRecords = getNotApplicablePermitRecords($groups, $appType, $conditionalIds);
    }

    // Validate every file BEFORE storing any of them (all-or-nothing).
    $originalNames = [];
    foreach ($files as $i => $f) {
        $originalNames[$i] = validatePermitFile($f);
    }

    $districtId      = !empty($user['district_id']) ? (int)$user['district_id'] : null;
    $schoolTypeRaw   = $user['school_type'] ?? null;
    $isPrivate       = str_contains(strtolower((string)($schoolTypeRaw ?? '')), 'private');
    $schoolId        = (int)($user['school_id'] ?? 0) ?: null;
    $privateSchoolId = (int)($user['private_school_id'] ?? 0) ?: null;
    if ($privateSchoolId && ($isPrivate || !$schoolId)) $schoolId = null;
    else $privateSchoolId = null;
    $linkedSchoolId = $privateSchoolId ?? $schoolId;
    if (!$linkedSchoolId) jsonError('No school linked to your account. Please contact your administrator.', 403);
    $schoolTable = $privateSchoolId ? 'private_schools' : 'public_schools';
    $schoolColumn = $privateSchoolId ? 'private_school_id' : 'school_id';

    $appLabel  = trim((string)($permitMeta['app_type_label'] ?? ''));
    $batchId   = bin2hex(random_bytes(12));
    $submittedAt = date('Y-m-d H:i:s');
    $title     = 'School Permit — ' . $schoolName . ($schoolYear ? ' (' . $schoolYear . ')' : '');
    $draftId = (string)($_POST['draft_id'] ?? '');
    if ($draftId !== '') ensurePermitDraftsTable($pdo);
    $pdo->beginTransaction();
    $insertedIds = [];
    $storedPaths = [];

    try {
        // Serialize uploads for the same school, including when no permit row exists yet.
        $schoolLock = $pdo->prepare("SELECT id FROM {$schoolTable} WHERE id = ? FOR UPDATE");
        $schoolLock->execute([$linkedSchoolId]);
        if (!$schoolLock->fetchColumn()) throw new RuntimeException('The linked school is unavailable.', 403);
        $schoolLock->closeCursor();
        $existing = $pdo->prepare("SELECT school_year, history_json FROM school_submissions WHERE type = 'permit' AND {$schoolColumn} = ?");
        $existing->execute([$linkedSchoolId]);
        foreach ($existing as $row) {
            $meta = extractGpr3Meta(json_decode((string)$row['history_json'], true));
            $existingYear = normalizePermitSchoolYear((string)$row['school_year'])
                ?: normalizePermitSchoolYear((string)($meta['school_year'] ?? ''));
            if ($existingYear === $schoolYear) {
                throw new RuntimeException('Your school already submitted a permit application for this school year.', 409);
            }
        }
        foreach ($files as $i => $f) {
            $stored = storePermitFile($f, $originalNames[$i], $userId, true);
            $storedPaths[] = $stored['relative_path'];

            $historyJson = buildGpr3HistoryJson([
                'submitted_at'     => $submittedAt,
                'permit_batch_id'  => $batchId,
                'submission_mode'  => $mode,
                'combined_upload'   => $mode === 'single' && is_array($conditionalIds),
                'file_label'       => trim((string)($fileLabels[$i] ?? '')),
                'file_requirement_id' => $requirementIds[$i] ?? null,
                'school_name'      => $schoolName,
                'address'          => $permitMeta['address']         ?? '',
                'course'           => $permitMeta['course']          ?? '',
                'curriculum_year'  => $permitMeta['curriculum_year'] ?? '',
                'app_type'         => $appType,
                'app_type_label'   => $appLabel,
                'gov_authority'    => $permitMeta['gov_authority']   ?? '',
                'school_year'      => $schoolYear,
                'checklist'        => $permitMeta['checklist']       ?? [],
                'conditional_requirement_ids' => $conditionalIds,
                'not_applicable_records' => $notApplicableRecords,
            ], $submittedAt, $submitterName);

            $stmt = $pdo->prepare("
                INSERT INTO school_submissions
                    (user_id, school_id, private_school_id, district_id, type, title, file_name, file_path, file_size,
                     document_type, school_year, history_json, status, submitted_at, submitted_by)
                VALUES
                    (:user_id, :school_id, :private_school_id, :district_id, 'permit', :title, :file_name, :file_path, :file_size,
                     :document_type, :school_year, :history_json, 'pending', :submitted_at, :submitted_by)
            ");
            $stmt->execute([
                ':user_id'           => $userId,
                ':school_id'         => $schoolId,
                ':private_school_id' => $privateSchoolId,
                ':district_id'       => $districtId,
                ':title'             => $title,
                ':file_name'         => $originalNames[$i],
                ':file_path'         => $stored['relative_path'],
                ':file_size'         => $stored['size'],
                ':document_type'     => $appLabel ?: null,
                ':school_year'       => $schoolYear,
                ':history_json'      => $historyJson,
                ':submitted_at'      => $submittedAt,
                ':submitted_by'      => $submitterName,
            ]);
            $insertedIds[] = (int)$pdo->lastInsertId();
        }

        $submittedDraft = null;
        if ($draftId !== '') {
            $draft = getPermitDraft($pdo, $userId, $draftId, true);
            if (!$draft || $draft['revision'] !== ($_POST['draft_revision'] ?? '')) {
                throw new RuntimeException('This draft changed. Reopen it before submitting.', 409);
            }
            $pdo->prepare('DELETE FROM school_permit_drafts WHERE id = ? AND user_id = ?')->execute([$draftId, $userId]);
            $submittedDraft = $draft;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        foreach ($storedPaths as $path) removeManagedPermitFile($path, $userId);
        if (in_array($e->getCode(), [403, 409], true)) jsonError($e->getMessage(), $e->getCode());
        error_log('school-portal-permit.php upload failed: ' . $e->getMessage());
        jsonError('Failed to save the application. Please try again.', 500);
    }
    foreach ($submittedDraft['attachments'] ?? [] as $file) removeManagedPermitFile($file['path'], $userId);

    auditLog([
        'pdo'           => $pdo,
        'user_id'       => $userId,
        'role'          => $user['role'] ?? $user['account_type'] ?? 'portal_user',
        'action'        => 'submission_upload',
        'module'        => 'school_submissions',
        'status'        => 'success',
        'description'   => "School Permit application submitted | batch={$batchId} | files=" . count($files) . ' | mode=' . $mode,
        'document_type' => 'School Permit',
        'file_name'     => implode(', ', $originalNames),
    ]);

    jsonSuccess([
        'batch_id'       => $batchId,
        'submission_ids' => $insertedIds,
        'file_count'     => count($files),
    ], 'School Permit application submitted successfully.');
}

// ---- Shared: history_json helpers ---------------------------------------------

/**
 * Reads the gpr3_submission metadata out of a decoded history_json value,
 * regardless of shape:
 *   - legacy shape:  {"gpr3_submission": {...}}                (plain object)
 *   - current shape: [{"event":"submitted","gpr3_submission":{...}}, ...]  (array)
 * Always returns an array (possibly empty).
 */
function extractGpr3Meta($decoded): array {
    if (!is_array($decoded)) return [];
    if (isset($decoded['gpr3_submission']) && is_array($decoded['gpr3_submission'])) {
        return $decoded['gpr3_submission'];
    }
    foreach ($decoded as $entry) {
        if (is_array($entry) && isset($entry['gpr3_submission']) && is_array($entry['gpr3_submission'])) {
            return $entry['gpr3_submission'];
        }
    }
    return [];
}

/**
 * Builds the history_json array for a brand-new permit submission row.
 * Always an array of event entries (never a bare object) — this is what
 * lets documents-submitted.php's actionUpdate() safely append status_update
 * entries later with `$history[] = [...]` without turning the JSON into a
 * mixed-key object (which the front-end's Array.isArray() check would then
 * silently treat as empty history).
 */
function buildGpr3HistoryJson(array $meta, string $submittedAt, string $by): string {
    $entries = [[
        'event'           => 'submitted',
        'created_at'      => $submittedAt,
        'by'              => $by,
        'gpr3_submission' => $meta,
    ]];
    return json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Updates the gpr3_submission metadata inside an existing history_json value
 * while preserving every other entry already in it (e.g. status_update events
 * appended later by an admin) and normalising legacy object-shaped history
 * into the array shape going forward.
 */
function updateGpr3HistoryJson(?string $existingHistoryJson, array $newMeta, string $fallbackSubmittedAt, string $fallbackBy): string {
    $existing = [];
    if ($existingHistoryJson) {
        $decoded = json_decode($existingHistoryJson, true);
        if (is_array($decoded)) $existing = $decoded;
    }

    // Normalise legacy object shape ({"gpr3_submission": {...}}) into an array first.
    if (isset($existing['gpr3_submission']) && is_array($existing['gpr3_submission'])) {
        $existing = [[
            'event'           => 'submitted',
            'created_at'      => $existing['gpr3_submission']['submitted_at'] ?? $fallbackSubmittedAt,
            'by'              => $fallbackBy,
            'gpr3_submission' => $existing['gpr3_submission'],
        ]];
    }

    // Guard against any other unexpected shape (e.g. malformed JSON) — start fresh.
    if (!is_array($existing) || array_keys($existing) !== range(0, count($existing) - 1)) {
        $existing = [];
    }

    $found = false;
    foreach ($existing as &$entry) {
        if (is_array($entry) && isset($entry['gpr3_submission'])) {
            $entry['gpr3_submission'] = $newMeta;
            $found = true;
            break;
        }
    }
    unset($entry);

    if (!$found) {
        array_unshift($existing, [
            'event'           => 'submitted',
            'created_at'      => $newMeta['submitted_at'] ?? $fallbackSubmittedAt,
            'by'              => $fallbackBy,
            'gpr3_submission' => $newMeta,
        ]);
    }

    return json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ---- Shared: fetch + ownership-check a batch ----------------------------------

function fetchPermitBatch(PDO $pdo, int $userId, string $batchId): array {
    $stmt = $pdo->prepare("SELECT * FROM school_submissions WHERE type = 'permit' AND user_id = :uid ORDER BY id");
    $stmt->execute([':uid' => $userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $matched = [];
    foreach ($rows as $row) {
        $meta = [];
        if (!empty($row['history_json'])) {
            $decoded = json_decode((string)$row['history_json'], true);
            $meta = extractGpr3Meta($decoded);
        }
        $rowBatch = trim((string)($meta['permit_batch_id'] ?? ''));
        if ($rowBatch === '') $rowBatch = 'legacy-' . $row['id'];
        if ($rowBatch === $batchId) $matched[] = $row;
    }
    return $matched;
}

// ---- Action: EDIT --------------------------------------------------------------

function removeManagedPermitFile($path, int $userId): void {
    if (!is_string($path) || !preg_match('#^api/uploads/school_submissions/' . $userId . '/permit_[a-zA-Z0-9_.-]+$#D', $path)) return;
    $absolutePath = dirname(__DIR__) . '/' . $path;
    if (is_file($absolutePath)) @unlink($absolutePath);
}

function prepareManagedPermitFiles(array $rows, array $requirements, array $permitMeta): array {
    $assignments = $permitMeta['existing_file_requirements'];
    $ids = json_decode($_POST['file_requirement_ids'] ?? '[]', true);
    $replacements = json_decode($_POST['replace_file_ids'] ?? '[]', true);
    $uploaded = $_FILES['files'] ?? [];
    $count = is_array($uploaded['name'] ?? null) ? count($uploaded['name']) : 0;
    if (!is_array($assignments) || !is_array($ids) || !is_array($replacements)
        || !array_is_list($ids) || !array_is_list($replacements) || count($ids) !== $count || count($replacements) !== $count
        || $count > MAX_FILES_PER_BATCH) {
        jsonError('Invalid permit file assignments.', 422);
    }
    $checklist = array_fill_keys(array_keys($requirements), false);
    $existing = [];
    $combined = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $meta = extractGpr3Meta(json_decode((string)$row['history_json'], true));
        if (isPermitCombinedUpload($meta)) {
            $combined[$id] = true;
            continue;
        }
        if (!array_key_exists($id, $assignments)) jsonError('The application files changed. Refresh and try again.', 409);
        $requirement = $assignments[$id];
        if ($requirement !== null && !is_string($requirement)) jsonError('Invalid permit file assignment.', 422);
        if ($requirement !== null && $requirement !== '') {
            if (!array_key_exists($requirement, $checklist) || $checklist[$requirement]) jsonError('Choose a different applicable requirement for each file.', 422);
            $checklist[$requirement] = true;
        }
        $existing[$id] = $requirement;
    }
    if (array_diff_key($assignments, $existing)) jsonError('The application files changed. Refresh and try again.', 409);

    $files = [];
    $replacementFiles = [];
    $additions = 0;
    for ($i = 0; $i < $count; $i++) {
        $requirement = $ids[$i];
        $replaceId = $replacements[$i];
        if (!is_string($requirement) || !is_int($replaceId) || $replaceId < 0) jsonError('Invalid permit file assignment.', 422);
        if ($replaceId) {
            if ((!array_key_exists($replaceId, $existing) && !isset($combined[$replaceId])) || isset($replacementFiles[$replaceId])
                || $requirement !== ($existing[$replaceId] ?? '')) jsonError('Invalid file replacement.', 422);
            $replacementFiles[$replaceId] = true;
        } else {
            if (!array_key_exists($requirement, $checklist) || $checklist[$requirement]) jsonError('Choose an unfilled requirement for each new file.', 422);
            $checklist[$requirement] = true;
            $additions++;
        }
        $file = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) $file[$key] = $uploaded[$key][$i];
        $files[$i] = ['name' => validatePermitFile($file), 'requirement' => $requirement, 'replace_id' => $replaceId];
    }
    if ($additions && count($rows) + $additions > MAX_FILES_PER_BATCH) jsonError('Too many files for this application.', 413);
    if ($combined) {
        $confirmed = $permitMeta['combined_requirements'] ?? [];
        if (!is_array($confirmed) || !array_is_list($confirmed)) jsonError('Invalid combined-file checklist.', 422);
        if (array_intersect_key($replacementFiles, $combined) && !$confirmed) jsonError('Confirm the requirements included in the replacement combined file.', 422);
        foreach ($confirmed as $id) {
            if (!is_string($id) || !array_key_exists($id, $checklist)) jsonError('Confirm only applicable requirements for the combined file.', 422);
            $checklist[$id] = true;
        }
    }
    return [$existing, $files, $checklist];
}

function isPermitCombinedUpload(array $meta): bool {
    return $meta['combined_upload'] ?? (is_array($meta['conditional_requirement_ids'] ?? null) && ($meta['submission_mode'] ?? '') === 'single');
}

/**
 * POST /api/school-portal-permit.php?action=edit
 *
 * Edits the shared application details (school info / checklist) across every
 * file in the batch, and optionally adds new files or replaces one existing
 * file (by submission id). Returned applications go back to pending review
 * after the corrections are saved.
 */
function handlePermitEdit(array $user, int $userId): void {
    $submitterName = trim((string)($user['full_name'] ?? '')) ?: trim((string)($user['email'] ?? '')) ?: 'School';

    $batchId = trim($_POST['batch_id'] ?? '');
    if ($batchId === '') jsonError('Missing application reference.', 400);

    $pdo  = getDB();
    $rows = fetchPermitBatch($pdo, $userId, $batchId);
    if (empty($rows)) jsonError('Application not found.', 404);

    foreach ($rows as $row) {
        if (normalizePermitStatus($row['status'] ?? '') !== 'returned') {
            jsonError('The SDO must return this application for correction before it can be edited.', 403);
        }
    }

    $permitMetaRaw = trim($_POST['permit_meta'] ?? '');
    $schoolYear    = trim($_POST['school_year'] ?? '');

    if ($permitMetaRaw === '') jsonError('Application details are required.', 422);
    $permitMeta = json_decode($permitMetaRaw, true);
    if (!is_array($permitMeta)) jsonError('Invalid application details.', 422);

    $schoolName = trim((string)($permitMeta['school_name'] ?? ''));
    $appType    = trim((string)($permitMeta['app_type'] ?? ''));
    if ($schoolName === '') jsonError('School name is required.', 422);
    if ($appType === '')    jsonError('Application type is required.', 422);
    $batchMeta = extractGpr3Meta(json_decode((string)($rows[0]['history_json'] ?? ''), true));
    $originalYear = trim((string)($rows[0]['school_year'] ?: ($batchMeta['school_year'] ?? '')));
    if ($schoolYear !== $originalYear) jsonError('The school year cannot be changed after submission.', 422);
    $appLabel = trim((string)($permitMeta['app_type_label'] ?? ''));
    $title = 'School Permit - ' . $schoolName . ($schoolYear ? ' (' . $schoolYear . ')' : '');
    $conditionalIds = $batchMeta['conditional_requirement_ids'] ?? null;
    $notApplicableRecords = is_array($batchMeta['not_applicable_records'] ?? null) ? $batchMeta['not_applicable_records'] : [];
    $managed = array_key_exists('existing_file_requirements', $permitMeta);
    $existingAssignments = $preparedFiles = $applicable = [];
    if (!empty($permitMeta['removed_file_ids'])) {
        jsonError('Submitted permit files cannot be removed. Use Replace to correct a file.', 403);
    }
    if ($managed) {
        $groups = gpr3ChecklistDefinition($pdo);
        $conditionalIds = $permitMeta['conditional_requirement_ids'] ?? null;
        $recordIds = [];
        foreach ($groups as $group) {
            if (!empty($group['requiresRecordReview'])) $recordIds = array_merge($recordIds, array_column($group['items'], 'id'));
        }
        if (!in_array($appType, ['new_school', 'recognition', 'new_course'], true) || !is_array($conditionalIds) || !array_is_list($conditionalIds)) {
            jsonError('Review the selected application type and school records.', 422);
        }
        foreach ($conditionalIds as $id) {
            if (!is_string($id) || !in_array($id, $recordIds, true)) jsonError('Review the school records selected for this application.', 422);
        }
        $conditionalIds = $appType === 'new_school' ? $recordIds : array_values(array_unique($conditionalIds));
        $applicable = getApplicablePermitRequirements($groups, $appType, $conditionalIds);
        $notApplicableRecords = getNotApplicablePermitRecords($groups, $appType, $conditionalIds);
        [$existingAssignments, $preparedFiles, $permitMeta['checklist']] = prepareManagedPermitFiles($rows, $applicable, $permitMeta);
    }
    if (!$managed && is_array($conditionalIds)) {
        $groups = gpr3ChecklistDefinition($pdo);
        $applicable = getApplicablePermitRequirements($groups, $appType, $conditionalIds);
        $checked = is_array($permitMeta['checklist'] ?? null) ? $permitMeta['checklist'] : [];
        $permitMeta['checklist'] = array_replace(array_fill_keys(array_keys($applicable), false), array_intersect_key($checked, $applicable));
        if (!isset($batchMeta['not_applicable_records']) || $appType !== ($batchMeta['app_type'] ?? '')) {
            $notApplicableRecords = getNotApplicablePermitRecords($groups, $appType, $conditionalIds);
        }
        $notApplicableRecords = array_diff_key($notApplicableRecords, $applicable);
    }

    $newPaths = $replacedPaths = [];
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status, history_json, file_path, updated_at FROM school_submissions WHERE id = ? AND user_id = ? FOR UPDATE');
        foreach ($rows as $row) {
            $lock->execute([(int)$row['id'], $userId]);
            $current = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$current || array_intersect_key($row, $current) != $current) {
                throw new RuntimeException('The application changed. Refresh and try again.', 409);
            }
        }
        if (array_column(fetchPermitBatch($pdo, $userId, $batchId), 'id') !== array_column($rows, 'id')) {
            throw new RuntimeException('The application files changed. Refresh and try again.', 409);
        }
        foreach ($rows as $row) {
            $rowId = (int)$row['id'];
            $existingMeta = extractGpr3Meta(json_decode((string)($row['history_json'] ?? ''), true));
            if ($managed) {
                $existingMeta['combined_upload'] = isPermitCombinedUpload($existingMeta);
                if ($existingMeta['combined_upload']) {
                    $existingMeta['combined_requirements'] = array_values(array_unique($permitMeta['combined_requirements'] ?? []));
                }
            }

            $existingMeta['school_name']     = $schoolName;
            $existingMeta['address']         = $permitMeta['address']         ?? '';
            $existingMeta['course']          = $permitMeta['course']          ?? '';
            $existingMeta['curriculum_year'] = $permitMeta['curriculum_year'] ?? '';
            $existingMeta['app_type']        = $appType;
            $existingMeta['app_type_label']  = $appLabel;
            $existingMeta['gov_authority']   = $permitMeta['gov_authority']   ?? '';
            $existingMeta['school_year']     = $schoolYear;
            $existingMeta['checklist']       = $permitMeta['checklist']       ?? [];
            $existingMeta['conditional_requirement_ids'] = $conditionalIds;
            $existingMeta['not_applicable_records'] = $notApplicableRecords;
            if ($managed && array_key_exists($rowId, $existingAssignments) && $existingAssignments[$rowId] !== null) {
                $requirement = $existingAssignments[$rowId];
                $existingMeta['file_requirement_id'] = $requirement ?: null;
                $existingMeta['file_label'] = $applicable[$requirement] ?? '';
            }

            $updatedHistoryJson = updateGpr3HistoryJson(
                $row['history_json'] ?? null,
                $existingMeta,
                $row['submitted_at'] ?? date('Y-m-d H:i:s'),
                $submitterName
            );

            $pdo->prepare("
                UPDATE school_submissions
                SET title = :title, document_type = :document_type, history_json = :history_json,
                    status = 'pending', remarks = NULL, updated_at = NOW()
                WHERE id = :id AND user_id = :uid
            ")->execute([
                ':title'         => $title,
                ':document_type' => $appLabel ?: null,
                ':history_json'  => $updatedHistoryJson,
                ':id'            => $row['id'],
                ':uid'           => $userId,
            ]);
        }

        // Add new files to this batch or replace files by submission ID.
        if (!empty($_FILES['files']) && is_array($_FILES['files']['name'] ?? null)) {
            $count = count($_FILES['files']['name']);
            $fileLabelsRaw = trim($_POST['file_labels'] ?? '');
            $fileLabels    = [];
            if ($fileLabelsRaw !== '') {
                $decodedLabels = json_decode($fileLabelsRaw, true);
                if (is_array($decodedLabels)) $fileLabels = $decodedLabels;
            }

            $districtId      = $rows[0]['district_id'];
            $schoolId        = $rows[0]['school_id'];
            $privateSchoolId = $rows[0]['private_school_id'];
            $submittedAt     = date('Y-m-d H:i:s');

            for ($i = 0; $i < $count; $i++) {
                if ((int)$_FILES['files']['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
                $f = [
                    'name'     => $_FILES['files']['name'][$i],
                    'type'     => $_FILES['files']['type'][$i],
                    'tmp_name' => $_FILES['files']['tmp_name'][$i],
                    'error'    => $_FILES['files']['error'][$i],
                    'size'     => $_FILES['files']['size'][$i],
                ];
                $originalName = $managed ? $preparedFiles[$i]['name'] : validatePermitFile($f);
                $stored = storePermitFile($f, $originalName, $userId, $managed);
                if ($managed) $newPaths[] = $stored['relative_path'];
                $replaceId = $preparedFiles[$i]['replace_id'] ?? 0;
                if ($replaceId) {
                    $target = $pdo->prepare('SELECT file_path FROM school_submissions WHERE id = ? AND user_id = ?');
                    $target->execute([$replaceId, $userId]);
                    $replacedPaths[] = $target->fetchColumn();
                    $pdo->prepare('UPDATE school_submissions SET file_name = ?, file_path = ?, file_size = ?, updated_at = NOW() WHERE id = ? AND user_id = ?')
                        ->execute([$originalName, $stored['relative_path'], $stored['size'], $replaceId, $userId]);
                    continue;
                }

                $historyJson = buildGpr3HistoryJson([
                    'submitted_at'    => $submittedAt,
                    'permit_batch_id' => $batchId,
                    'submission_mode' => 'multiple',
                    'combined_upload' => false,
                    'file_label'      => $managed ? $applicable[$preparedFiles[$i]['requirement']] : trim((string)($fileLabels[$i] ?? '')),
                    'file_requirement_id' => $preparedFiles[$i]['requirement'] ?? null,
                    'school_name'     => $schoolName,
                    'address'         => $permitMeta['address']         ?? '',
                    'course'          => $permitMeta['course']          ?? '',
                    'curriculum_year' => $permitMeta['curriculum_year'] ?? '',
                    'app_type'        => $appType,
                    'app_type_label'  => $appLabel,
                    'gov_authority'   => $permitMeta['gov_authority']   ?? '',
                    'school_year'     => $schoolYear,
                    'checklist'       => $permitMeta['checklist']       ?? [],
                    'conditional_requirement_ids' => $conditionalIds,
                    'not_applicable_records' => $notApplicableRecords,
                ], $submittedAt, $submitterName);

                $pdo->prepare("
                    INSERT INTO school_submissions
                        (user_id, school_id, private_school_id, district_id, type, title, file_name, file_path, file_size,
                         document_type, school_year, history_json, status, submitted_at, submitted_by)
                    VALUES
                        (:user_id, :school_id, :private_school_id, :district_id, 'permit', :title, :file_name, :file_path, :file_size,
                         :document_type, :school_year, :history_json, 'pending', :submitted_at, :submitted_by)
                ")->execute([
                    ':user_id'           => $userId,
                    ':school_id'         => $schoolId,
                    ':private_school_id' => $privateSchoolId,
                    ':district_id'       => $districtId,
                    ':title'             => $title,
                    ':file_name'         => $originalName,
                    ':file_path'         => $stored['relative_path'],
                    ':file_size'         => $stored['size'],
                    ':document_type'     => $appLabel ?: null,
                    ':school_year'       => $schoolYear,
                    ':history_json'      => $historyJson,
                    ':submitted_at'      => $submittedAt,
                    ':submitted_by'      => $submitterName,
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        foreach ($newPaths as $path) removeManagedPermitFile($path, $userId);
        if ($e->getCode() === 409) jsonError($e->getMessage(), 409);
        error_log('school-portal-permit.php edit failed: ' . $e->getMessage());
        jsonError('Failed to update the application. Please try again.', 500);
    }
    foreach ($replacedPaths as $path) removeManagedPermitFile($path, $userId);

    auditLog([
        'pdo'           => $pdo,
        'user_id'       => $userId,
        'role'          => $user['role'] ?? $user['account_type'] ?? 'portal_user',
        'action'        => 'submission_edit',
        'module'        => 'school_submissions',
        'status'        => 'success',
        'description'   => "School Permit application updated | batch={$batchId}",
        'document_type' => 'School Permit',
        'file_name'     => $title,
    ]);

    jsonSuccess(['batch_id' => $batchId], 'Application updated successfully.');
}
