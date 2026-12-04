<?php
/**
 * Run: php tests/school-portal-integration.php
 * Copies schema only into a random temporary database. All HTTP requests use
 * copied endpoints, a test-only database connector, and a fake email sender.
 * No real accounts, schools, sessions, or email deliveries are changed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/config/database.php';
ini_set('display_errors', '1');

$root = dirname(__DIR__);
$adminDb = getDB();
$testName = 'qatalyst_portal_test_' . bin2hex(random_bytes(6));
$runtime = __DIR__ . '/.runtime/' . $testName;
$process = null;
$testDb = null;
$created = false;
$passed = 0;

function check(bool $ok, string $label): void {
    global $passed;
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $passed++;
    echo 'PASS: ' . $label . PHP_EOL;
}
function request(string $path, string $method = 'GET', ?array $body = null, string $cookies = '', array $extraHeaders = [], ?string $rawBody = null, bool $rawResponse = false): array {
    global $base;
    $headers = ['Cookie: ' . $cookies, ...$extraHeaders];
    if (!preg_grep('/^Content-Type:/i', $extraHeaders)) $headers[] = 'Content-Type: application/json';
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $rawBody ?? ($body === null ? '' : json_encode($body)), 'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $raw = file_get_contents($base . '/api/' . $path, false, $context);
    $responseHeaders = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s/', $responseHeaders[0] ?? '', $match);
    $json = json_decode($raw ?: '', true);
    if (!$rawResponse && !is_array($json)) throw new RuntimeException('Invalid response from ' . $path . ': ' . substr($raw ?: '', 0, 600));
    return ['status' => (int)($match[1] ?? 0), 'json' => $json, 'headers' => $responseHeaders, 'raw' => $raw];
}
function expectStatus(array $response, int $status, string $label): void {
    check($response['status'] === $status, $label . ' (HTTP ' . $response['status'] . ': ' . ($response['json']['message'] ?? '') . ')');
}
function approvalItems(array $response): array {
    return array_column(array_filter($response['json']['data']['recent'],
        fn($item) => $item['notification_type'] === 'school_approval'), null, 'id');
}
function schoolCookie(array $response): string {
    foreach ($response['headers'] as $header) {
        if (preg_match('/^Set-Cookie: (school_session_token=[^;]+)/i', $header, $match)) return $match[1];
    }
    throw new RuntimeException('School cookie missing.');
}
function scalar(string $sql, array $params = []) {
    global $testDb;
    $stmt = $testDb->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}
function removeRuntime(string $path, string $expectedRoot): void {
    $real = realpath($path);
    $parent = realpath($expectedRoot);
    if (!$real || !$parent || !str_starts_with(strtolower($real), strtolower($parent) . DIRECTORY_SEPARATOR)) throw new RuntimeException('Unsafe test cleanup path.');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        if ($item->isDir()) rmdir($item->getPathname()); else unlink($item->getPathname());
    }
    rmdir($real);
}

try {
    $adminDb->exec("CREATE DATABASE `$testName` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    $created = true;
    $testDb = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $testName), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $testDb->exec("SET time_zone = '+08:00'");
    foreach (['users', 'public_schools', 'private_schools', 'districts', 'login_sessions', 'login_attempts', 'email_verification_codes', 'school_submissions', 'school_calendar_documents', 'user_roles', 'workshops', 'evaluation_programs', 'respondents', 'program_imports', 'workshop_dropdown_options', 'eval_settings', 'speaker_display_settings'] as $table) {
        $testDb->exec("CREATE TABLE `$table` LIKE `" . str_replace('`', '``', DB_NAME) . "`.`$table`");
    }
    $testDb->exec("CREATE TABLE password_reset_tokens LIKE `" . str_replace('`', '``', DB_NAME) . "`.password_reset_tokens");
    if (!$testDb->query("SHOW COLUMNS FROM password_reset_tokens LIKE 'attempts'")->fetch()) {
        $testDb->exec(file_get_contents($root . '/migrations/add_password_reset_attempts.sql'));
    }
    $testDb->exec(file_get_contents($root . '/migrations/create_password_reset_request_limits.sql'));
    foreach (['two_factor_codes', 'workshop_participants', 'evaluation_questions', 'evaluation_question_categories', 'respondent_scores', 'respondent_feedback', 'speaker_averages', 'speaker_criteria', 'category_averages', 'column_averages'] as $table) {
        $testDb->exec("CREATE TABLE `$table` LIKE `" . str_replace('`', '``', DB_NAME) . "`.`$table`");
    }
    $testDb->exec("INSERT INTO districts (id, name) VALUES (1, 'DISTRICT 1'), (2, 'DISTRICT 2')");
    $testDb->exec("INSERT INTO public_schools (id, name, position, school_name, school_id, district, district_id, active) VALUES (1, 'Old Head', 'Principal I', 'Public Test School', '123456', 'DISTRICT 1', 1, 1)");
    $testDb->exec("INSERT INTO private_schools (id, name, school_id_no, levels, active) VALUES (1, 'Private Test School', '654321', '[\"elem\"]', 1), (777, 'Unrelated Private School', '777777', '[\"elem\"]', 1)");
    $hash = password_hash('FixturePassword!42', PASSWORD_BCRYPT);
    $stmt = $testDb->prepare('INSERT INTO users (id, email, password, full_name, status, email_verified, role, account_type, permissions, school_type, school_id, private_school_id, district_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([1, 'sdo@example.test', $hash, 'SDO Fixture', 'active', 1, 'admin', 'sdo_personnel', '[]', null, null, null, null]);
    $stmt->execute([2, 'public@example.test', $hash, 'Public User', 'active', 1, 'teacher', 'portal_user', '["dashboard","school_profile_edit"]', 'public', 1, null, 1]);
    $stmt->execute([3, 'other@example.test', $hash, 'Other Public User', 'active', 1, 'teacher', 'portal_user', '["dashboard"]', 'public', 1, null, 1]);
    $stmt->execute([4, 'orphan@example.test', $hash, 'Orphan Fixture', 'active', 1, 'admin', 'portal_user', '["dashboard","school_profile_edit","directory","users"]', 'public', 777, null, 1]);
    foreach ([1 => 'sdo-fixture', 2 => 'public-fixture', 3 => 'pending-fixture', 4 => 'orphan-fixture'] as $id => $token) {
        $testDb->prepare('INSERT INTO login_sessions (user_id, session_token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')->execute([$id, $token]);
    }
    $testDb->exec("INSERT INTO school_submissions (id, user_id, school_id, district_id, type, title, file_name, file_path) VALUES (1, 2, 1, 1, 'calendar', 'Old Submission Title', 'fixture.pdf', 'fixture.pdf')");

    foreach (['api', 'config', 'helpers', 'models'] as $folder) mkdir($runtime . '/' . $folder, 0700, true);
    foreach (['config/security.php', 'config/auth_middleware.php', 'config/school_portal.php', 'config/audit_log.php', 'config/audit_operations.php', 'config/category_matching.php', 'config/report_averages.php', 'helpers/SchoolVerification.php', 'helpers/SchoolSubmissionFile.php', 'helpers/FileEncryption.php', 'models/User.php', 'api/Response.php'] as $file) copy($root . '/' . $file, $runtime . '/' . $file);
    foreach (glob($root . '/api/*.php') as $file) copy($file, $runtime . '/api/' . basename($file));
    copy($root . '/models/PasswordResetToken.php', $runtime . '/models/PasswordResetToken.php');
    file_put_contents($runtime . '/config/database.php', <<<'PHP'
<?php
date_default_timezone_set('Asia/Manila');
function getDB(): PDO {
    static $db;
    if (!$db) {
        $db = new PDO(getenv('QATALYST_TEST_DSN'), getenv('QATALYST_TEST_USER'), getenv('QATALYST_TEST_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
        $db->exec("SET time_zone = '+08:00'");
    }
    return $db;
}
PHP);
    file_put_contents($runtime . '/helpers/EmailHelper.php', <<<'PHP'
<?php
class EmailHelper {
    public function sendVerificationCode(...$args): bool { return true; }
    public function sendPasswordResetCode(...$args): bool { return true; }
}
PHP);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if (!$socket) throw new RuntimeException('Cannot reserve a test server port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://' . $address;
    $env = getenv();
    $env['QATALYST_TEST_DSN'] = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $testName);
    $env['QATALYST_TEST_USER'] = DB_USER;
    $env['QATALYST_TEST_PASSWORD'] = DB_PASS;
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', $runtime], [0 => ['pipe', 'r'], 1 => ['file', $runtime . '/server.log', 'a'], 2 => ['file', $runtime . '/server.log', 'a']], $pipes, $runtime, $env);
    if (!is_resource($process)) throw new RuntimeException('Cannot start the isolated HTTP test server.');
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @stream_socket_client('tcp://' . $address, $error, $errorMessage, 0.1);
        if ($connection) { fclose($connection); break; }
        usleep(100000);
    }
    $sdo = 'session_token=sdo-fixture';
    $public = 'school_session_token=public-fixture';
    $pending = 'school_session_token=pending-fixture';
    $orphan = 'school_session_token=orphan-fixture';
    // Every program page shares this API. Seed only synthetic container/import records.
    $programPages = ['qatame', 'qms', 'sbm', 'sgc', 'sdopir', 'spir'];
    foreach ($programPages as $page) {
        $testDb->prepare("INSERT INTO workshops (title, start_date, end_date, program_type, page, created_by) VALUES (?, '2026-10-08', '2026-10-08', 'container', ?, 1)")->execute(['Container ' . $page, $page]);
        $testDb->prepare('INSERT INTO evaluation_programs (title, page) VALUES (?, ?)')->execute(['Import ' . $page, $page]);
    }
    foreach ($programPages as $page) {
        $programs = request('programs.php?page=' . $page, 'GET', null, $sdo);
        expectStatus($programs, 200, 'SDO admin can load ' . $page . ' programs');
        $titles = array_column($programs['json']['data'], 'title');
        sort($titles);
        check($titles === ['Container ' . $page, 'Import ' . $page], $page . ' returns its container and import without mixing other pages');
    }

    $workshopId = (int)scalar("SELECT id FROM workshops WHERE page = 'qatame'");
    $otherWorkshopId = (int)scalar("SELECT id FROM workshops WHERE page = 'qms'");
    $dayPayload = static function (string $day, string $filename, string $name, ?int $targetWorkshopId = null) use ($workshopId): array {
        return [
            'meta' => ['title' => 'Same workshop title', 'page' => 'qatame'],
            'filename' => $filename,
            'workshop_id' => $targetWorkshopId ?? $workshopId,
            'day_label' => $day,
            'respondents' => [['day' => $day, 'fullname' => $name, 'average' => 4]],
            'consolidated' => ['days' => [['day' => $day]]],
        ];
    };
    $dayTwoPayload = $dayPayload('Day 2', 'responses.xlsx', 'Day Two Original');
    $multiDayPayload = $dayTwoPayload;
    $multiDayPayload['consolidated']['days'][] = ['day' => 'Day 3'];
    expectStatus(request('save.php', 'POST', $multiDayPayload, $sdo), 400, 'Add Day Import rejects two computed worksheets for one day');
    check((int)scalar('SELECT COUNT(*) FROM program_imports WHERE workshop_id = ?', [$workshopId]) === 0, 'Rejected multi-day import creates no day link');
    $dayTwo = request('save.php', 'POST', $dayTwoPayload, $sdo);
    expectStatus($dayTwo, 200, 'Excel saves Day 2 even when Day 1 is missing');
    check($dayTwo['json']['next_day_number'] === 1, 'Excel suggests the missing Day 1');
    $dayTwoProgram = $dayTwo['json']['program_id'];
    $dayTwoImport = $dayTwo['json']['import_id'];
    $testDb->prepare('UPDATE program_imports SET day_number = 1 WHERE id = ?')->execute([$dayTwoImport]);

    $dayOnePayload = $dayPayload('Day 1', 'responses.xlsx', 'Day One Original');
    $dayOne = request('save.php', 'POST', $dayOnePayload, $sdo);
    expectStatus($dayOne, 200, 'Add Day Import saves Day 1 alongside Day 2 with the same filename and title');
    $dayOneProgram = $dayOne['json']['program_id'];
    $links = request('programs.php?program_imports=1&workshop_id=' . $workshopId, 'GET', null, $sdo)['json']['data'];
    check(array_column($links, 'day_label') === ['Day 1', 'Day 2'] && $dayOne['json']['next_day_number'] === 3, 'Linked days are ordered and the next available day is suggested');
    expectStatus(request('save.php', 'POST', $dayTwoPayload, $sdo), 409, 'Add Day Import refuses to overwrite an occupied day');
    $otherDayOne = request('save.php', 'POST', $dayPayload('Day 1', 'responses.xlsx', 'Other Workshop Day One', $otherWorkshopId), $sdo);
    expectStatus($otherDayOne, 200, 'A different workshop can import a workbook with the same filename');
    $smallDayPayload = $dayPayload('Day 2', 'other.xlsx', 'Other Workshop Day Two', $otherWorkshopId);
    $smallDayPayload['consolidated']['days'] = [];
    $smallDayResult = request('save.php', 'POST', $smallDayPayload, $sdo);
    expectStatus($smallDayResult, 200, 'A linked day can save responses without a consolidated summary');
    check($smallDayResult['json']['stats']['days_saved'] === 1, 'A linked worksheet with a small group still counts as one saved day');
    check(scalar('SELECT respondent_name FROM respondents WHERE program_id = ?', [$otherDayOne['json']['program_id']]) === 'Other Workshop Day One', 'Adding Day 2 preserves Day 1 with a matching title');
    $standalone = $dayOnePayload;
    $standalone['workshop_id'] = null;
    $standalone['consolidated']['days'][] = ['day' => 'Day 2'];
    $standalone['respondents'][] = ['day' => 'Day 2', 'fullname' => 'Standalone Day Two', 'average' => 4];
    $standaloneResult = request('save.php', 'POST', $standalone, $sdo);
    expectStatus($standaloneResult, 200, 'Standalone multi-day import can use a linked day filename');
    check($standaloneResult['json']['stats']['days_saved'] === 2, 'Standalone import still saves multiple days');

    $wrongWorkshop = $dayPayload('Day 2', 'other.xlsx', 'Wrong replacement', $otherWorkshopId);
    $wrongWorkshop['replace_import_id'] = $dayTwoImport;
    expectStatus(request('save.php', 'POST', $wrongWorkshop, $sdo), 409, 'A day from another workshop cannot be replaced');
    $replaceDayTwo = $dayPayload('Day 2', 'replacement.xlsx', 'Day Two Replacement');
    $replaceDayTwo['replace_import_id'] = $dayTwoImport;
    $wrongDayReplacement = $replaceDayTwo;
    $wrongDayReplacement['respondents'][0]['day'] = 'Day 3';
    expectStatus(request('save.php', 'POST', $wrongDayReplacement, $sdo), 400, 'Replace rejects responses for a different day');
    check(scalar('SELECT respondent_name FROM respondents WHERE program_id = ?', [$dayTwoProgram]) === 'Day Two Original', 'Mismatched replacement leaves the previous responses intact');
    $invalidReplacement = $replaceDayTwo;
    $invalidReplacement['meta']['sequence_number'] = 'invalid';
    expectStatus(request('save.php', 'POST', $invalidReplacement, $sdo), 400, 'A failed replacement rolls back');
    check(scalar('SELECT respondent_name FROM respondents WHERE program_id = ?', [$dayTwoProgram]) === 'Day Two Original', 'Day 2 responses survive a failed replacement');
    $replacement = request('save.php', 'POST', $replaceDayTwo, $sdo);
    expectStatus($replacement, 200, 'Replace saves the selected day in one request');
    $links = request('programs.php?program_imports=1&workshop_id=' . $workshopId, 'GET', null, $sdo)['json']['data'];
    check(array_map('intval', array_column($links, 'program_id')) === [$dayOneProgram, $replacement['json']['program_id']], 'Replacing Day 2 preserves the Day 1 link');
    check(scalar('SELECT respondent_name FROM respondents WHERE program_id = ?', [$dayOneProgram]) === 'Day One Original', 'Day 1 responses survive imports and replacement');
    expectStatus(request('save.php', 'POST', $replaceDayTwo, $sdo), 409, 'A stale Replace request cannot replace the new import');

    expectStatus(request('programs.php?page=qatame', 'GET', null, $sdo . '; ' . $public), 200, 'Program pages use the SDO identity when both cookies exist');
    expectStatus(request('programs.php?page=qatame', 'GET', null, '', ['Authorization: Bearer sdo-fixture']), 200, 'Programs accept a valid SDO bearer token');
    expectStatus(request('programs.php?page=qatame'), 401, 'Anonymous users cannot read programs');
    expectStatus(request('programs.php?page=qatame', 'GET', null, $public), 401, 'School cookie cannot access SDO programs');
    expectStatus(request('programs.php?page=qatame', 'GET', null, 'session_token=orphan-fixture'), 401, 'School token cannot impersonate an SDO administrator');
    expectStatus(request('programs.php?page=qatame', 'GET', null, '', ['Authorization: Bearer orphan-fixture']), 401, 'Legacy school admin bearer token cannot read SDO programs');
    $testDb->exec("UPDATE users SET role = 'viewer', permissions = '[\"dashboard\"]' WHERE id = 1");
    expectStatus(request('programs.php?page=qatame', 'GET', null, $sdo), 403, 'SDO without programs permission remains denied');
    expectStatus(request('view-tables-api.php?action=tables', 'GET', null, $sdo), 403, 'SDO viewers cannot inspect the database schema');
    expectStatus(request('responses.php?workshop_day_id=1', 'GET', null, $sdo), 403, 'SDO without responses permission cannot read live evaluations');
    $testDb->exec("UPDATE users SET permissions = '[\"programs\"]' WHERE id = 1");
    expectStatus(request('programs.php?page=qatame', 'GET', null, $sdo), 200, 'Explicit programs permission grants SDO access');
    $testDb->exec("UPDATE users SET status = 'inactive' WHERE id = 1");
    expectStatus(request('programs.php?page=qatame', 'GET', null, $sdo), 401, 'Inactive SDO cannot access programs');
    $testDb->exec("UPDATE users SET role = 'admin', permissions = '[]', status = 'active' WHERE id = 1");
    expectStatus(request('view-tables-api.php?action=tables'), 401, 'Database schema requires authentication');
    expectStatus(request('view-tables-api.php?action=tables', 'GET', null, $sdo), 200, 'SDO administrators can inspect the database schema');
    $missingLiveResponses = request('responses.php?workshop_day_id=1', 'GET', null, $sdo);
    expectStatus($missingLiveResponses, 200, 'An import-only database can list unavailable live responses');
    check($missingLiveResponses['json']['data'] === [], 'The import-only database returns an empty live list');
    expectStatus(request('responses.php?submission_id=1', 'GET', null, $sdo), 404, 'An import-only database has no live response to view');
    expectStatus(request('responses.php?submission_id=1', 'DELETE', null, $sdo), 404, 'An import-only database has no live response to delete');

    // Some installations omit these tables. Create the live response fixture in the test database.
    $testDb->exec('CREATE TABLE workshop_days (id INT AUTO_INCREMENT PRIMARY KEY, workshop_id INT, day_number INT, day_date DATE, title VARCHAR(255))');
    $testDb->exec('CREATE TABLE evaluation_submissions (id INT AUTO_INCREMENT PRIMARY KEY, workshop_day_id INT, participant_id INT, submitted_at DATETIME DEFAULT CURRENT_TIMESTAMP, average_score DECIMAL(6, 2))');
    $testDb->exec('CREATE TABLE evaluation_answers (submission_id INT, question_id INT, rating_value DECIMAL(6, 2), text_value TEXT, select_value VARCHAR(255))');
    $testDb->exec('CREATE TABLE evaluation_speaker_answers (submission_id INT, resource_speaker_id INT, question_id INT, rating_value DECIMAL(6, 2))');
    $testDb->exec('CREATE TABLE resource_speakers (id INT PRIMARY KEY, name VARCHAR(255), speaker_number INT)');
    $liveWorkshop = (int)scalar('SELECT MIN(id) FROM workshops');
    $testDb->exec("INSERT INTO workshop_days (workshop_id, day_number, day_date, title) VALUES ($liveWorkshop, 1, '2026-10-08', 'Day 1')");
    $liveDay = (int)$testDb->lastInsertId();
    $testDb->exec("INSERT INTO workshop_participants (workshop_id, full_name, email, attendance_status) VALUES ($liveWorkshop, 'Live Fixture', 'live@example.test', 'attended')");
    $liveParticipant = (int)$testDb->lastInsertId();
    $testDb->exec("INSERT INTO evaluation_submissions (workshop_day_id, participant_id, average_score) VALUES ($liveDay, $liveParticipant, 3.5)");
    $liveSubmission = (int)$testDb->lastInsertId();
    $liveResponses = request('responses.php?workshop_day_id=' . $liveDay, 'GET', null, $sdo);
    expectStatus($liveResponses, 200, 'Live workshop responses return JSON');
    check((int)$liveResponses['json']['data'][0]['id'] === $liveSubmission, 'Live workshop responses return their submission ID');
    $liveDetail = request('responses.php?submission_id=' . $liveSubmission, 'GET', null, $sdo);
    expectStatus($liveDetail, 200, 'Live submission detail loads by submission ID');
    check((float)$liveDetail['json']['data']['average_rating'] === 3.5, 'The submission detail preserves its average rating');
    expectStatus(request('responses.php?submission_id=' . $liveSubmission, 'DELETE', null, $sdo), 200, 'SDO can delete the live submission');
    check((int)scalar('SELECT COUNT(*) FROM workshop_participants WHERE id = ?', [$liveParticipant]) === 1, 'Deleting a live submission keeps the participant');
    $registration = ['first_name' => 'Private', 'last_name' => 'Fixture', 'email' => 'new@example.test', 'password' => 'FixturePassword!42', 'role' => 'admin', 'school_type' => 'private', 'school_id' => 1, 'school' => 'Tampered Name', 'grade' => '["shs"]'];

    expectStatus(request('school-portal-register.php', 'POST', [...$registration, 'school_id' => null]), 422, 'Custom school registration is rejected');
    expectStatus(request('school-portal-register.php', 'POST', [...$registration, 'school_type' => 'public', 'district_id' => 2]), 422, 'Wrong district registration is rejected');
    expectStatus(request('school-portal-register.php', 'POST', [...$registration, 'email' => ['invalid']]), 422, 'Malformed registration returns validation error');
    $res = request('school-portal-register.php', 'POST', $registration);
    expectStatus($res, 200, 'Private registration succeeds');
    $newId = (int)$res['json']['data']['user_id'];
    check(scalar('SELECT role FROM users WHERE id = ?', [$newId]) === 'teacher', 'Requested admin role cannot grant admin privileges');
    check(scalar('SELECT permissions FROM users WHERE id = ?', [$newId]) === '["dashboard"]', 'New school accounts require SDO approval');
    check(scalar('SELECT levels FROM private_schools WHERE id = 1') === '["elem"]', 'Registration cannot overwrite school levels');
    $alerts = request('notifications.php', 'GET', null, $sdo);
    expectStatus($alerts, 200, 'SDO notifications load pending school approvals');
    $pendingAlerts = approvalItems($alerts);
    check(isset($pendingAlerts[3]) && $pendingAlerts[3]['school_name'] === 'Public Test School', 'Existing verified public account awaiting approval appears');
    check(!isset($pendingAlerts[$newId]) && !isset($pendingAlerts[2]) && !isset($pendingAlerts[4]), 'Unverified, approved, and orphaned accounts have no approval alerts');
    $testDb->prepare('UPDATE users SET created_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?')->execute([$newId]);
    $testDb->exec("UPDATE users SET last_notification_check = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = 1");
    $token = $res['json']['data']['verify_token'];
    $testDb->prepare('INSERT INTO login_sessions (user_id, session_token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')->execute([$newId, 'unverified-fixture']);
    expectStatus(request('school-portal-dashboard.php', 'GET', null, 'school_session_token=unverified-fixture'), 401, 'Old sessions cannot bypass email verification');
    expectStatus(request('user_management.php?action=approve_school&id=' . $newId, 'POST', ['approved' => true], $sdo), 422, 'SDO cannot approve an unverified account');

    $testDb->prepare('UPDATE users SET verify_token_expires = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?')->execute([$newId]);
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $token, 'action' => 'resend']), 410, 'Expired verification directs the user to sign in again');
    $res = request('school-login.php', 'POST', ['email' => 'new@example.test', 'password' => 'FixturePassword!42']);
    expectStatus($res, 200, 'Unverified login renews the verification challenge');
    check(!$res['json']['data']['email_verified'], 'Unverified login remains unverified');
    check((int)scalar('SELECT COUNT(*) FROM login_sessions WHERE user_id = ?', [$newId]) === 1, 'Unverified login does not create a full session');
    $token = $res['json']['data']['verify_token'];
    $code = scalar('SELECT code FROM email_verification_codes WHERE user_id = ? AND is_used = 0 ORDER BY id DESC LIMIT 1', [$newId]);
    $wrong = $code === '111111' ? '222222' : '111111';
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $token, 'code' => $wrong]), 401, 'Wrong verification code is rejected');
    check((int)scalar('SELECT attempts FROM email_verification_codes WHERE user_id = ? AND is_used = 0', [$newId]) === 1, 'Incorrect verification attempts are persisted');
    $res = request('school-portal-verify.php', 'POST', ['token' => $token, 'code' => $code], $sdo);
    expectStatus($res, 200, 'Correct verification succeeds');
    $private = schoolCookie($res);
    check(!array_filter($res['headers'], fn($header) => preg_match('/^Set-Cookie: session_token=/i', $header)), 'Verification does not overwrite the SDO cookie');
    check($res['json']['data']['school_name'] === 'Private Test School' && (int)$res['json']['data']['private_school_id'] === 1, 'Verification returns the correct private school');
    $alerts = request('notifications.php', 'GET', null, $sdo);
    $pendingAlerts = approvalItems($alerts);
    check(isset($pendingAlerts[$newId]) && $pendingAlerts[$newId]['is_new']
        && $pendingAlerts[$newId]['school_name'] === 'Private Test School', 'Email verification creates an unread private school approval alert, even after earlier registration');
    $approvalCount = count($pendingAlerts);
    check((int)scalar("SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'verify_email'", [$newId]) === 1, 'Successful email verification records one notification event');
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $token, 'code' => $code]), 410, 'Verification challenge cannot be reused');
    check(count(approvalItems(request('notifications.php', 'GET', null, $sdo))) === $approvalCount, 'Repeated verification cannot duplicate approval alerts');
    expectStatus(request('notifications.php', 'GET', null, $private), 401, 'School account cannot read SDO approval alerts');
    $testDb->exec("UPDATE users SET permissions = '[\"dashboard\"]', role = 'viewer' WHERE id = 1");
    check(approvalItems(request('notifications.php', 'GET', null, $sdo)) === [], 'SDO user without User Management permission cannot see approval alerts');
    $testDb->exec("UPDATE users SET permissions = '[]', role = 'admin' WHERE id = 1");
    expectStatus(request('notifications.php', 'POST', ['action' => 'mark_read'], $sdo), 200, 'SDO can mark approval alerts as read');
    $readAlerts = request('notifications.php', 'GET', null, $sdo);
    check($readAlerts['json']['data']['unread_count'] === 0 && !approvalItems($readAlerts)[$newId]['is_new'], 'Mark read clears unread badge without approving school access');
    $testDb->prepare("UPDATE users SET status = 'inactive' WHERE id = ?")->execute([$newId]);
    check(!isset(approvalItems(request('notifications.php', 'GET', null, $sdo))[$newId]), 'Deactivated accounts disappear from approval alerts');
    $testDb->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$newId]);
    $res = request('school-portal-dashboard.php', 'GET', null, $private);
    expectStatus($res, 200, 'Verified account can view its pending dashboard');
    check($res['json']['data']['user']['school_approved'] === false, 'Email verification does not approve school affiliation');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['name' => 'Unauthorized Rename'], $private), 403, 'Pending account cannot change shared school records');
    expectStatus(request('school-portal-submissions.php', 'GET', null, $private), 403, 'Pending account cannot view school submissions');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['school_id_no' => 'EMP-NEW'], $private), 200, 'Pending account can save its personal staff number');
    expectStatus(request('private_schools.php', 'GET', null, $private), 401, 'School cookie cannot authenticate to SDO directory');
    expectStatus(request('main-settings.php', 'GET', null, $private), 401, 'School cookie cannot authenticate to SDO settings');
    expectStatus(request('main-settings.php', 'GET', null, $sdo), 200, 'SDO settings accepts its own session');
    expectStatus(request('private_schools.php', 'GET', null, 'session_token=' . substr($private, strlen('school_session_token='))), 401, 'Renaming the school cookie cannot bypass account separation');
    expectStatus(request('public_schools.php', 'GET', null, $orphan, ['X-Portal: school']), 401, 'Spoofed portal hint and legacy admin role cannot access SDO');
    expectStatus(request('user_management.php?action=approve_school&id=' . $newId, 'POST', ['approved' => true], $private), 401, 'School user cannot approve their own affiliation');

    expectStatus(request('user_management.php?action=approve_school&id=' . $newId, 'POST', ['approved' => true], $sdo), 200, 'SDO can approve school affiliation');
    check(!isset(approvalItems(request('notifications.php', 'GET', null, $sdo))[$newId]), 'SDO approval removes the pending notification immediately');
    $res = request('school-portal-profile-update.php', 'POST', ['name' => 'Private Renamed', 'street_address' => 'Test Street', 'barangay' => 'Test Barangay', 'city' => 'Baliwag', 'levels' => ['elem', 'jhs'], 'elem_admin' => 'New Principal', 'elem_contact' => '09000000001', 'registrar_name' => 'Test Registrar', 'status' => ''], $private);
    expectStatus($res, 200, 'Approved private school settings save');
    $res = request('private_schools.php', 'GET', null, $sdo . '; ' . $private);
    expectStatus($res, 200, 'SDO remains accessible with both cookies present');
    $rows = array_column($res['json']['data'], null, 'id');
    check($rows[1]['name'] === 'Private Renamed' && $rows[1]['elem_admin'] === 'New Principal' && $rows[1]['street_address'] === 'Test Street', 'School changes reflect in the SDO private directory');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['position' => 'Wrong Table Field'], $private), 422, 'Wrong school-type fields are rejected rather than ignored');

    $beforeNumber = scalar('SELECT school_id_no FROM users WHERE id = ?', [$newId]);
    $testDb->exec("CREATE TRIGGER fixture_fail_school_save BEFORE UPDATE ON private_schools FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture save failure'");
    expectStatus(request('school-portal-profile-update.php', 'POST', ['school_id_no' => 'SHOULD-ROLL-BACK', 'name' => 'Failing Rename'], $private), 500, 'School write failure is reported');
    check(scalar('SELECT school_id_no FROM users WHERE id = ?', [$newId]) === $beforeNumber, 'School failure rolls back the personal update too');
    $testDb->exec('DROP TRIGGER fixture_fail_school_save');

    $res = request('school-portal-profile-update.php', 'POST', ['name' => 'New School Head', 'position' => 'Principal II', 'school_id' => '999999', 'school_name' => 'Public Renamed', 'district_id' => '2', 'email' => 'head@example.test', 'birthdate' => '1980-01-01', 'first_day_station' => '2020-06-01'], $public);
    expectStatus($res, 200, 'Approved public school settings and DepEd ID save');
    check(scalar('SELECT school_id FROM public_schools WHERE id = 1') === '999999', 'DepEd ID is independent of the internal school row ID');
    check((int)scalar('SELECT district_id FROM public_schools WHERE id = 1') === 2 && scalar('SELECT district FROM public_schools WHERE id = 1') === 'DISTRICT 2', 'School district text and ID change together');
    check((int)scalar('SELECT COUNT(*) FROM users WHERE school_id = 1 AND school_type = \'public\' AND district_id = 2') === 2, 'All linked public users receive the current district ID');
    check((int)scalar('SELECT district_id FROM school_submissions WHERE id = 1') === 1, 'Historical submission district snapshots are preserved');
    check(scalar('SELECT full_name FROM users WHERE id = 2') === 'Public User', 'School head details do not overwrite account identity');
    $res = request('school-portal-dashboard.php', 'GET', null, $public . '; ' . $sdo);
    check($res['json']['data']['school']['district'] === 'DISTRICT 2' && $res['json']['data']['school']['name'] === 'Public Renamed', 'Portal reload reflects the new public school and district');
    $res = request('get-public-schools.php?district_id=1');
    check($res['json']['data'] === [], 'Empty district list never falls back to unrelated schools');
    $res = request('documents-submitted.php?scope=all', 'GET', null, $sdo);
    expectStatus($res, 200, 'SDO submissions list loads');
    $records = $res['json']['records'];
    check(($records[0]['school_name'] ?? '') === 'Public Renamed', 'SDO submissions display the current public school name');
    $permitPath = 'api/uploads/school_submissions/2/permit-fixture.pdf';
    mkdir(dirname($runtime . '/' . $permitPath), 0700, true);
    file_put_contents($runtime . '/' . $permitPath, 'Synthetic permit fixture');
    $testDb->prepare("INSERT INTO school_submissions (user_id, school_id, district_id, type, title, file_name, file_path) VALUES (2, 1, 2, 'permit', 'Permit Fixture', 'permit.pdf', ?)")->execute([$permitPath]);
    $permitId = (int)$testDb->lastInsertId();
    $res = request('documents-submitted.php?scope=all&type=permit', 'GET', null, $sdo);
    check(($res['json']['records'][0]['submitted_by'] ?? null) === 'Public User', 'Older permits fall back to the linked submitter account');
    $permitHistory = [
        ['event' => 'submitted', 'by' => 'Original Submitter', 'gpr3_submission' => ['course' => 'Elementary, Junior High School']],
        ['event' => 'status_update', 'by' => 'SDO Fixture'],
    ];
    $testDb->prepare('UPDATE school_submissions SET history_json = ? WHERE id = ?')->execute([json_encode($permitHistory), $permitId]);
    $res = request('documents-submitted.php?scope=all&type=permit', 'GET', null, $sdo);
    $permitRecord = $res['json']['records'][0] ?? [];
    check(($permitRecord['submitted_by'] ?? null) === 'Original Submitter', 'Older permits display the original submitter recorded in the history');
    check(($permitRecord['history'][0]['gpr3_submission']['course'] ?? null) === 'Elementary, Junior High School', 'Permit list retains the submitted course or program');
    $portalDownload = 'school-portal-permit-view.php?id=' . $permitId . '&download=1';
    $staffDownload = 'documents-submitted.php?action=submission_file&id=' . $permitId;
    foreach ([$portalDownload => $public, $staffDownload => $sdo] as $download => $cookie) {
        $file = request($download, 'GET', null, $cookie, [], null, true);
        check($file['status'] === 200 && $file['raw'] === 'Synthetic permit fixture', 'Authorized permit download returns the fixture');
        expectStatus(request($download, 'GET', null, '', [], null, true), 401, 'Anonymous permit download is denied');
    }
    expectStatus(request($portalDownload, 'GET', null, $private, [], null, true), 404, 'Another school cannot download the permit');
    expectStatus(request($staffDownload, 'GET', null, $public), 401, 'School session cannot use the staff download route');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['email' => 'not-an-email'], $public), 422, 'Invalid directory contact email is rejected');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['birthdate' => '2026-02-31'], $public), 422, 'Impossible directory date is rejected');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['name' => 'Do Not Touch Private'], $orphan), 403, 'Missing public link cannot fall back to private school with the same ID');
    check(scalar('SELECT name FROM private_schools WHERE id = 777') === 'Unrelated Private School', 'Opposite school table remains unchanged');
    expectStatus(request('user_management.php?action=approve_school&id=4', 'POST', ['approved' => true], $sdo), 422, 'SDO cannot approve an orphaned school link');
    expectStatus(request('user_management.php?action=approve_school&id=' . $newId, 'POST', ['approved' => false], $sdo), 200, 'SDO can revoke school access');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['name' => 'Revoked Edit'], $private), 403, 'Revocation takes effect on the existing session');

    $res = request('logout.php?portal=school', 'POST', [], $sdo . '; ' . $private);
    expectStatus($res, 200, 'School logout succeeds');
    check((int)scalar("SELECT COUNT(*) FROM login_sessions WHERE session_token = 'sdo-fixture'") === 1, 'School logout preserves the SDO session');
    check((int)scalar('SELECT COUNT(*) FROM login_sessions WHERE session_token = ?', [substr($private, strlen('school_session_token='))]) === 0, 'School logout revokes the school session');
    check(!array_filter($res['headers'], fn($header) => preg_match('/^Set-Cookie: session_token=/i', $header)), 'School logout preserves the SDO cookie');

    expectStatus(request('private_schools.php?ref=school-portal-dashboard', 'GET', null, 'session_token=orphan-fixture'), 401, 'Query text cannot switch SDO account boundaries');
    expectStatus(request('private_schools.php', 'GET', null, '', ['Authorization: Bearer orphan-fixture']), 401, 'Legacy portal admin bearer token cannot access SDO');
    $res = request('school-login.php', 'POST', ['email' => 'public@example.test', 'password' => 'FixturePassword!42'], $sdo);
    expectStatus($res, 200, 'Verified public school login succeeds');
    check($res['json']['data']['email_verified'] === true && schoolCookie($res) !== '', 'Verified login issues only a school session');
    $res = request('school-portal-register.php', 'POST', [...$registration, 'email' => 'public-new@example.test', 'school_type' => 'public', 'district_id' => 2]);
    expectStatus($res, 200, 'Public registration validates the current district');
    $publicNewId = (int)$res['json']['data']['user_id'];
    $publicToken = $res['json']['data']['verify_token'];
    $publicCode = scalar('SELECT code FROM email_verification_codes WHERE user_id = ? AND is_used = 0', [$publicNewId]);
    $res = request('school-portal-verify.php', 'POST', ['token' => $publicToken, 'code' => $publicCode], $public . '; ' . $sdo);
    expectStatus($res, 200, 'Public email verification succeeds with older cookies present');
    check($res['json']['data']['school_name'] === 'Public Renamed', 'Public verification returns school name rather than school head name');
    $publicNew = schoolCookie($res);
    $res = request('school-portal-dashboard.php', 'GET', null, $publicNew);
    check((int)$res['json']['data']['user']['id'] === $publicNewId && $res['json']['data']['school']['public_birthdate'] === null, 'Verification replaces old school identity and masks directory details until approval');

    $res = request('school-portal-register.php', 'POST', [...$registration, 'email' => 'attempts@example.test']);
    expectStatus($res, 200, 'Attempt-limit fixture registers');
    $attemptId = (int)$res['json']['data']['user_id'];
    $attemptToken = $res['json']['data']['verify_token'];
    $attemptCode = scalar('SELECT code FROM email_verification_codes WHERE user_id = ? AND is_used = 0', [$attemptId]);
    for ($try = 1; $try <= 5; $try++) {
        $res = request('school-portal-verify.php', 'POST', ['token' => $attemptToken, 'code' => $attemptCode === '111111' ? '222222' : '111111']);
        expectStatus($res, $try === 5 ? 429 : 401, 'Verification wrong-attempt limit ' . $try);
    }
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $attemptToken, 'code' => $attemptCode]), 410, 'Exhausted verification code cannot be used');
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $attemptToken, 'action' => 'resend']), 200, 'Resend replaces an exhausted code');
    check((int)scalar('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM email_verification_codes WHERE user_id = ? AND is_used = 0', [$attemptId]) <= 600, 'Resent code lifetime matches the ten-minute UI');
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $attemptToken, 'action' => 'resend']), 200, 'Second resend succeeds within limit');
    expectStatus(request('school-portal-verify.php', 'POST', ['token' => $attemptToken, 'action' => 'resend']), 429, 'Resend limit prevents repeated email delivery');

    $res = request('public_schools.php', 'PUT', ['id' => 1, 'name' => 'SDO Updated Head', 'position' => 'Principal II', 'district' => 'DISTRICT 1', 'school_id' => '999999', 'school_name' => 'Public Renamed'], $sdo);
    expectStatus($res, 200, 'SDO directory edits synchronize school district too');
    check((int)scalar('SELECT COUNT(*) FROM users WHERE school_id = 1 AND school_type = \'public\' AND district_id = 1') === 3, 'SDO district change updates every current linked account');
    $testDb->exec('UPDATE public_schools SET active = 0 WHERE id = 1');
    expectStatus(request('school-portal-profile-update.php', 'POST', ['name' => 'Inactive Edit'], $public), 403, 'Inactive linked school blocks canonical edits');
    $testDb->exec('UPDATE public_schools SET active = 1 WHERE id = 1');

    // Exercise both cached (empty-body) and updated Delete buttons using disposable accounts.
    $deleteFixture = $testDb->prepare("INSERT INTO users (email, password, full_name, status, email_verified, role, account_type, permissions, school_type, private_school_id) VALUES (?, ?, 'Delete Fixture', 'active', 1, ?, ?, '[\"dashboard\"]', ?, ?)");
    $deleteFixture->execute(['delete@example.test', $hash, 'teacher', 'portal_user', 'private', 1]);
    $deleteId = (int)$testDb->lastInsertId();
    $testDb->prepare('INSERT INTO login_sessions (user_id, session_token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')->execute([$deleteId, 'delete-fixture']);
    $deletePath = 'user_management.php?action=delete&id=' . $deleteId;
    expectStatus(request($deletePath, 'POST', null, $sdo, [], '{bad json'), 422, 'Malformed delete JSON is rejected');
    expectStatus(request($deletePath, 'POST', null, $public), 401, 'School account cannot delete users');
    $testDb->exec("UPDATE users SET permissions = '[\"dashboard\"]', role = 'viewer' WHERE id = 1");
    expectStatus(request($deletePath, 'POST', null, $sdo), 403, 'SDO user without user-management permission cannot delete');
    $testDb->exec("UPDATE users SET permissions = '[]', role = 'admin' WHERE id = 1");
    check((int)scalar('SELECT COUNT(*) FROM users WHERE id = ?', [$deleteId]) === 1, 'Rejected requests preserve the target account');
    expectStatus(request('user_management.php?action=delete&id=1', 'POST', null, $sdo), 400, 'Self-deletion remains blocked');
    expectStatus(request('user_management.php?action=approve_school&id=' . $deleteId, 'POST', null, $sdo), 422, 'Approval still requires a JSON body');
    expectStatus(request($deletePath, 'POST', null, $sdo), 200, 'Cached Delete button with empty body succeeds');
    check((int)scalar('SELECT COUNT(*) FROM users WHERE id = ?', [$deleteId]) === 0 && (int)scalar('SELECT COUNT(*) FROM login_sessions WHERE user_id = ?', [$deleteId]) === 0, 'Deletion removes the account and revokes its sessions');
    check((int)scalar('SELECT active FROM private_schools WHERE id = 1') === 1, 'Account deletion preserves the linked school');
    expectStatus(request($deletePath, 'POST', [], $sdo, [], '{}'), 404, 'Deleting an already deleted account reports not found');
    $deleteFixture->execute(['delete-admin@example.test', $hash, 'admin', 'sdo_personnel', null, null]);
    $deleteAdminId = (int)$testDb->lastInsertId();
    $testDb->exec("UPDATE users SET permissions = '[\"users\"]', role = 'viewer' WHERE id = 1");
    expectStatus(request('user_management.php?action=delete&id=' . $deleteAdminId, 'POST', [], $sdo, [], '{}'), 403, 'Non-admin user manager cannot delete an administrator');
    check((int)scalar('SELECT COUNT(*) FROM users WHERE id = ?', [$deleteAdminId]) === 1, 'Role hierarchy rejection preserves the administrator');
    $testDb->exec("UPDATE users SET permissions = '[]', role = 'admin' WHERE id = 1");
    expectStatus(request('user_management.php?action=delete&id=' . $deleteAdminId, 'POST', [], $sdo, [], '{}'), 200, 'Updated Delete button with JSON object succeeds');

    $programInput = ['title' => 'Audit Program', 'division_memo' => 'Test Memo', 'start_date' => '2026-10-08', 'end_date' => '2026-10-08', 'venue' => 'Fixture Venue', 'program_type' => 'container', 'page' => 'qatame'];
    $programCreate = request('programs.php', 'POST', $programInput, $sdo);
    expectStatus($programCreate, 200, 'Program creation is compatible with operation auditing');
    $auditProgramId = (int)$programCreate['json']['data']['id'];
    expectStatus(request('programs.php', 'PUT', ['program_id' => $auditProgramId, ...$programInput, 'title' => 'Audit Program Updated'], $sdo), 200, 'Program update accepts its normal program-id field');
    $programEvidence = json_decode(scalar("SELECT details_json FROM audit_logs WHERE entity_type = 'workshops' AND entity_id = ? AND action = 'operation_put'", [(string)$auditProgramId]), true);
    check(($programEvidence['records'][0]['changes']['title']['before'] ?? '') === 'Audit Program' && ($programEvidence['records'][0]['changes']['title']['after'] ?? '') === 'Audit Program Updated', 'Program title edits have before/after evidence');
    expectStatus(request('school-portal-calendar.php', 'POST', ['title' => 'Audit Calendar', 'payload' => ['school_year' => '2026-2027'], 'status' => 'draft'], $public), 201, 'Draft calendar save is logged before submission');
    $calendarId = (int)scalar("SELECT id FROM school_calendar_documents WHERE title = 'Audit Calendar'");
    expectStatus(request('school-portal-calendar.php', 'POST', ['document_id' => $calendarId, 'title' => 'Audit Calendar Updated', 'payload' => ['school_year' => '2026-2027', 'note' => 'Corrected dates'], 'status' => 'draft'], $public), 200, 'Draft calendar updates remain compatible with audit capture');
    $calendarEvidence = json_decode(scalar("SELECT details_json FROM audit_logs WHERE entity_type = 'school_calendar_documents' AND entity_id = ? AND status = 'success' ORDER BY id DESC LIMIT 1", [(string)$calendarId]), true);
    check(($calendarEvidence['records'][0]['changes']['title']['after'] ?? '') === 'Audit Calendar Updated', 'Draft calendar changes are available for conflict review');
    $testDb->exec("INSERT INTO eval_settings (setting_key, setting_value) VALUES ('excluded_keywords', '[\"old\"]')");
    expectStatus(request('settings_api.php', 'POST', ['excluded_keywords' => ['new']], $sdo), 200, 'Report settings still save with audit capture');
    $settingsEvidence = json_decode(scalar("SELECT details_json FROM audit_logs WHERE module = 'settings_api' ORDER BY id DESC LIMIT 1"), true);
    check(($settingsEvidence['records'][0]['changes']['excluded_keywords'] ?? []) === ['before' => ['old'], 'after' => ['new']], 'Keyed report settings preserve old and new values');
    expectStatus(request('speaker_display_settings.php', 'POST', ['show_rating' => 0], $sdo), 200, 'Global speaker display settings save with audit capture');
    expectStatus(request('speaker_display_settings.php', 'POST', ['show_rating' => 1], $sdo), 200, 'Global speaker display settings update succeeds');
    $speakerEvidence = json_decode(scalar("SELECT details_json FROM audit_logs WHERE module = 'speaker_display_settings' ORDER BY id DESC LIMIT 1"), true);
    check((int)($speakerEvidence['records'][0]['changes']['show_rating']['before'] ?? -1) === 0 && (int)($speakerEvidence['records'][0]['changes']['show_rating']['after'] ?? -1) === 1, 'Speaker display changes preserve both settings values');
    expectStatus(request('evaluation_monitoring.php?action=remind', 'POST', [], $sdo), 400, 'Reminder validation uses shared SDO authentication');
    check((int)scalar("SELECT COUNT(*) FROM audit_logs WHERE module = 'evaluation_monitoring' AND status = 'failed'") === 1, 'Failed reminder attempt is recorded without sending mail');
    expectStatus(request('evaluation_monitoring.php?action=remind', 'POST', [], $public), 401, 'School session cannot send SDO reminders');

    // Audit evidence must remain useful after renames/deletion and respect both account boundaries.
    $logs = request('audit_logs.php?limit=200', 'GET', null, $sdo);
    expectStatus($logs, 200, 'SDO can review audit evidence');
    $auditRows = $logs['json']['data'];
    $profileLogs = array_values(array_filter($auditRows, fn($row) => $row['module'] === 'school-portal-profile-update' && $row['status'] === 'success' && $row['details']));
    $publicChanges = [];
    foreach ($profileLogs as $entry) foreach ($entry['details']['records'] as $record) if ($record['table'] === 'public_schools') $publicChanges = array_merge($publicChanges, $record['changes']);
    check(($publicChanges['school_name']['before'] ?? '') === 'Public Test School' && ($publicChanges['school_name']['after'] ?? '') === 'Public Renamed', 'School edit records exact old and new school names');
    check(count(array_filter($auditRows, fn($row) => $row['module'] === 'public_schools' && $row['account_type'] === 'sdo_personnel' && $row['school_type'] === 'public' && (int)$row['school_id'] === 1 && $row['details'])) > 0, 'SDO directory edits identify their affected school');
    check(count(array_filter($auditRows, fn($row) => $row['action'] === 'operation_approve_school' && (int)$row['target_user_id'] === $newId && $row['details'])) > 0, 'Approval evidence identifies the SDO actor and target account');
    check(count(array_filter($auditRows, fn($row) => $row['action'] === 'operation_delete' && $row['status'] === 'failed')) > 0, 'Rejected delete actions are recorded as failures');
    check(count(array_filter($auditRows, fn($row) => $row['action'] === 'register_school_account')) === 3, 'Every successful school registration is logged');
    check(count(array_filter($auditRows, fn($row) => $row['action'] === 'verify_email_failed')) >= 6, 'Incorrect and expired verification attempts are logged without codes');
    check(!str_contains($logs['raw'], $hash) && !str_contains($logs['raw'], $attemptToken) && !str_contains($logs['raw'], 'FixturePassword!42'), 'Audit evidence excludes passwords, hashes, and verification tokens');
    $portalHistory = request('school-portal-activity.php?search=public_schools', 'GET', null, $public);
    expectStatus($portalHistory, 200, 'School activity search works with native PDO parameters');
    check(count(array_filter($portalHistory['json']['data'], fn($row) => $row['account_type'] === 'sdo_personnel' && $row['entity_type'] === 'public_schools')) > 0, 'School can review relevant SDO school-directory edits');
    $foreignHistory = request('school-portal-activity.php?school_id=1&school_type=private&user_id=' . $newId, 'GET', null, $public);
    check(!array_filter($foreignHistory['json']['data'], fn($row) => $row['entity_type'] === 'private_schools' || (int)$row['user_id'] === $newId), 'Client filters cannot expose another school or its account activity');
    $pendingHistory = request('school-portal-activity.php?limit=200', 'GET', null, $pending);
    check(!array_filter($pendingHistory['json']['data'], fn($row) => $row['entity_type'] === 'public_schools'), 'Unapproved school account cannot read shared school history');
    $privateLogs = request('audit_logs.php?school_type=private&school_id=1&limit=200', 'GET', null, $sdo);
    check(count($privateLogs['json']['data']) > 0 && !array_filter($privateLogs['json']['data'], fn($row) => $row['school_type'] !== 'private'), 'Public/private school ID collisions do not mix audit histories');
    expectStatus(request('audit_logs.php', 'GET', null, $public), 401, 'School account cannot read the full SDO audit trail');
    expectStatus(request('audit_logs.php', 'POST', [], $sdo), 405, 'Audit API is read-only');
    $testDb->exec("UPDATE users SET role = 'viewer', permissions = '[\"dashboard\"]' WHERE id = 1");
    expectStatus(request('audit_logs.php', 'GET', null, $sdo), 403, 'SDO audit review still requires permission');
    $testDb->exec("UPDATE users SET role = 'admin', permissions = '[]' WHERE id = 1");

    $returnDecision = ['id' => 1, 'status' => 'Returned for Correction'];
    expectStatus(request('documents-submitted.php?action=update', 'POST', $returnDecision, $sdo), 422, 'A return requires a new reason');
    expectStatus(request('documents-submitted.php?action=update', 'POST', $returnDecision + ['remarks' => " \t\n\u{00A0}"], $sdo), 422, 'Whitespace cannot be used as a return reason');
    expectStatus(request('documents-submitted.php?action=update', 'POST', $returnDecision + ['remarks' => 'Check dates', 'expected_status' => 'Approved'], $sdo), 409, 'An outdated workflow action cannot change the submission');
    expectStatus(request('documents-submitted.php?action=update', 'POST', $returnDecision + ['remarks' => 'Check dates', 'expected_status' => 'Pending Review'], $sdo), 200, 'SDO submission decision succeeds with audit capture');
    $decision = request('school-portal-activity.php?search=documents-submitted', 'GET', null, $public);
    check(count(array_filter($decision['json']['data'], fn($row) => $row['entity_type'] === 'school_submissions' && $row['account_type'] === 'sdo_personnel' && ($row['details']['records'][0]['changes']['remarks']['after'] ?? '') === 'Check dates')) > 0, 'School sees the SDO submission decision and its changed remarks');

    foreach (['Pending Review', 'draft'] as $status) {
        expectStatus(request('documents-submitted.php?action=update', 'POST', ['id' => 1, 'status' => $status], $sdo), 409, 'SDO cannot move a returned document to ' . $status);
    }
    $testDb->prepare("UPDATE school_submissions SET calendar_document_id = ? WHERE id = 1")->execute([$calendarId]);
    expectStatus(request('school-portal-calendar.php?document_id=' . $calendarId, 'DELETE', null, $public), 409, 'Calendar Builder cannot delete a linked returned calendar saved as a draft');
    expectStatus(request('school-portal-calendar.php?document_id=' . $calendarId, 'GET', null, $public), 200, 'The returned calendar remains available to edit');
    check(scalar('SELECT status FROM school_submissions WHERE id = 1') === 'Returned for Correction', 'Rejected actions preserve the calendar submission status');

    expectStatus(request('school-portal-tuition.php?action=list', 'GET', null, $private), 200, 'Tuition Builder initializes its draft storage');
    $tuitionFixture = $testDb->prepare("INSERT INTO school_tuition_documents (user_id, private_school_id, title, mode, payload_json) VALUES (?, 1, ?, 'no_increase', '{}')");
    $tuitionFixture->execute([$newId, 'Returned Tuition Fixture']);
    $tuitionId = (int)$testDb->lastInsertId();
    $testDb->prepare("INSERT INTO school_submissions (user_id, private_school_id, type, title, file_name, file_path, status) VALUES (?, 1, 'no_tuition', 'Returned Tuition Fixture', 'fees.json', ?, 'Returned for Correction')")
        ->execute([$newId, 'school_tuition_documents:' . $tuitionId]);
    expectStatus(request('school-portal-tuition.php', 'POST', ['action' => 'delete', 'id' => $tuitionId], $private), 409, 'Tuition Builder cannot delete a returned no-increase document saved as a draft');
    check((int)scalar('SELECT COUNT(*) FROM school_tuition_documents WHERE id = ?', [$tuitionId]) === 1, 'The returned tuition document remains stored');
    $tuitionFixture->execute([$newId, 'Unsubmitted Tuition Fixture']);
    $draftTuitionId = (int)$testDb->lastInsertId();
    expectStatus(request('school-portal-tuition.php', 'POST', ['action' => 'delete', 'id' => $draftTuitionId], $private), 200, 'An unsubmitted tuition draft can still be deleted');

    $testDb->prepare("UPDATE school_submissions SET school_year = '2097-2098' WHERE id = ?")->execute([$permitId]);
    $permitEdit = ['batch_id' => 'legacy-' . $permitId, 'school_year' => '2097-2098', 'permit_meta' => json_encode([
        'school_name' => 'Public Renamed', 'app_type' => 'recognition', 'gov_authority' => 'Corrected reference',
    ])];
    $permitEditRoute = 'school-portal-permit.php?action=edit';
    $formHeaders = ['Content-Type: application/x-www-form-urlencoded'];
    expectStatus(request($permitEditRoute, 'POST', null, $public, $formHeaders, http_build_query($permitEdit)), 403, 'A pending permit cannot be edited');
    expectStatus(request('school-portal-submissions.php?action=delete', 'POST', ['id' => $permitId], $public), 403, 'A pending permit cannot be deleted from My Submissions');

    $boundary = 'permit-fixture-' . bin2hex(random_bytes(8));
    $draftId = 'cc8b190b-6ba0-4989-970e-d3a335fc1151';
    $draft = json_encode([
        'fields' => ['w-course' => 'Elementary', 'w-school-year' => '2097-2098'],
        'revision' => 'first-revision', 'step' => 3, 'mode' => 'single',
        'records' => [], 'combinedRequirements' => [],
    ]);
    $draftUpload = "--{$boundary}\r\nContent-Disposition: form-data; name=\"draft_id\"\r\n\r\n{$draftId}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"draft\"\r\n\r\n{$draft}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"file_keys\"\r\n\r\n[\"combined\"]\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"files[]\"; filename=\"permit.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.4\n%%EOF\r\n"
        . "--{$boundary}--\r\n";
    $multipartHeaders = ['Content-Type: multipart/form-data; boundary=' . $boundary];
    expectStatus(request('school-portal-permit.php?action=save_draft', 'POST', null, $public, $multipartHeaders, $draftUpload), 200, 'A permit draft saves its attachment before submission');
    $permitDraftList = request('school-portal-permit.php', 'GET', null, $public);
    expectStatus($permitDraftList, 200, 'Permit list includes saved drafts');
    $savedDraft = $permitDraftList['json']['data']['drafts'][0] ?? [];
    check(($savedDraft['id'] ?? '') === $draftId && ($savedDraft['step'] ?? 0) === 3, 'The saved permit draft retains its step and identity');
    $draftFileRoute = 'school-portal-permit.php?action=draft_file&id=' . $draftId . '&key=combined&revision=first-revision';
    $draftFile = request($draftFileRoute, 'GET', null, $public, [], null, true);
    check($draftFile['status'] === 200 && str_starts_with($draftFile['raw'], '%PDF-1.4'), 'The owner can reopen the saved attachment');
    expectStatus(request($draftFileRoute, 'GET', null, $private), 404, 'Other school accounts cannot load the draft attachment');
    expectStatus(request('school-portal-permit.php?action=delete_draft', 'POST', ['id' => $draftId], $public), 200, 'A school can delete an unsubmitted draft');
    $permitUpload = "--{$boundary}\r\nContent-Disposition: form-data; name=\"school_year\"\r\n\r\n2097 – 2098\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"permit_meta\"\r\n\r\n{\"school_name\":\"Public Renamed\",\"app_type\":\"new_course\"}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"permit.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.4\n%%EOF\r\n"
        . "--{$boundary}--\r\n";
    expectStatus(request('school-portal-permit.php?action=upload', 'POST', null, $public, [
        'Content-Type: multipart/form-data; boundary=' . $boundary,
    ], $permitUpload), 409, 'A second permit type in the same school year is blocked');

    expectStatus(request('documents-submitted.php?action=update', 'POST', ['id' => $permitId, 'status' => 'Returned for Correction', 'remarks' => 'Please correct the checklist.'], $sdo), 200, 'SDO can return a permit with a reason');
    foreach (['school-portal-permit.php?action=delete_file', 'school-portal-submissions.php?action=delete', 'school-portal-delete.php'] as $path) {
        expectStatus(request($path, 'POST', ['id' => $permitId], $public), 403, 'Returned permit file is protected by ' . $path);
    }
    expectStatus(request('school-portal-permit.php?action=delete', 'POST', ['batch_id' => 'legacy-' . $permitId], $public), 403, 'A returned permit application cannot be deleted');
    $file = request($portalDownload, 'GET', null, $public, [], null, true);
    check($file['status'] === 200 && $file['raw'] === 'Synthetic permit fixture', 'The returned permit file remains available after deletion requests');
    $differentYear = array_replace($permitEdit, ['school_year' => '2098-2099']);
    expectStatus(request($permitEditRoute, 'POST', null, $public, $formHeaders, http_build_query($differentYear)), 422, 'A returned permit cannot change school year');
    expectStatus(request($permitEditRoute, 'POST', null, $public, $formHeaders, http_build_query($permitEdit)), 200, 'The school can correct and resubmit a returned permit');
    check(scalar('SELECT status FROM school_submissions WHERE id = ?', [$permitId]) === 'pending', 'Resubmission closes the permit for further edits');

    $workflowApi = 'documents-submitted.php';
    $batchId = 'fixture-indorsement-batch';
    $batchHistory = json_encode([['event' => 'submitted', 'gpr3_submission' => [
        'permit_batch_id' => $batchId, 'address' => 'Original address', 'course' => 'Elementary Course',
    ]]]);
    $fileFixture = $testDb->prepare("INSERT INTO school_submissions
        (user_id, school_id, district_id, type, title, file_name, file_path, school_year, status, history_json)
        VALUES (2, 1, 2, 'permit', 'Indorsement Fixture', ?, ?, '2026-2027', 'pending', ?)");
    $fileFixture->execute(['permit-a.pdf', $permitPath, $batchHistory]);
    $batchFirstId = (int)$testDb->lastInsertId();
    $fileFixture->execute(['permit-b.pdf', $permitPath, $batchHistory]);
    $batchSecondId = (int)$testDb->lastInsertId();
    $forward = ['action' => 'update', 'id' => $batchSecondId, 'status' => 'For Endorsement'];
    $listLetters = ['action' => 'list_indorsements', 'id' => $batchFirstId];

    $first = request($workflowApi, 'POST', $forward + ['expected_status' => 'Pending Review'], $sdo);
    expectStatus($first, 200, 'A permit batch advances and automatically saves a letter');
    check(($first['json']['indorsement_number'] ?? 0) === 1, 'The first forwarding saves the first indorsement');
    check((int)scalar("SELECT COUNT(*) FROM school_submissions WHERE id IN (?, ?) AND status = 'For Endorsement' AND indorsement_count = 1", [$batchFirstId, $batchSecondId]) === 2, 'Both files share the workflow advance and letter number');
    $retry = request($workflowApi, 'POST', $forward, $sdo);
    check(($retry['json']['indorsement_number'] ?? 0) === 1, 'Retrying the same forwarding does not allocate another letter');
    $letters = request($workflowApi, 'POST', $listLetters, $sdo)['json']['letters'];
    check(array_column($letters, 'ind_number') === [1] && $letters[0]['address'] === 'Original address', 'The application saves one shared letter with a snapshot of the submitted details');
    expectStatus(request($workflowApi, 'POST', $listLetters, $public), 401, 'School accounts cannot open the staff letter editor');
    $edited = $letters[0];
    $edited['body_text'] = 'Verified and edited letter.';
    expectStatus(request($workflowApi, 'POST', ['action' => 'save_indorsement', 'id' => $batchSecondId, 'ind_number' => 1, 'letter' => $edited], $sdo), 200, 'Staff can edit the saved letter through either file in its application');

    foreach ([$batchFirstId, $batchSecondId] as $fileId) {
        expectStatus(request($workflowApi, 'POST', ['action' => 'update', 'id' => $fileId, 'status' => 'Returned for Correction', 'remarks' => 'Update the address'], $sdo), 200, 'Staff can return a forwarded permit file for correction');
    }
    expectStatus(request($workflowApi, 'POST', $forward, $sdo), 409, 'A returned application cannot allocate a letter before resubmission');
    $correctedHistory = str_replace('Original address', 'Corrected address', $batchHistory);
    $testDb->prepare("UPDATE school_submissions SET status = 'pending', history_json = ? WHERE id IN (?, ?)")
        ->execute([$correctedHistory, $batchFirstId, $batchSecondId]);
    $second = request($workflowApi, 'POST', $forward + ['expected_status' => 'Pending Review'], $sdo);
    check(($second['json']['indorsement_number'] ?? 0) === 2, 'Forwarding the corrected application saves the second indorsement');
    $letters = request($workflowApi, 'POST', $listLetters, $sdo)['json']['letters'];
    check(array_column($letters, 'ind_number') === [2, 1] && $letters[0]['address'] === 'Corrected address'
        && $letters[1]['address'] === 'Original address' && $letters[1]['body_text'] === 'Verified and edited letter.',
        'The new letter uses the corrected details and preserves earlier saved edits');

    require $root . '/config/audit_log.php';
    $deleteFixture->execute(['audit-identity@example.test', $hash, 'teacher', 'portal_user', 'private', 1]);
    $identityId = (int)$testDb->lastInsertId();
    auditLog(['pdo' => $testDb, 'user_id' => $identityId, 'role' => 'teacher', 'action' => 'identity_preservation', 'module' => 'school_portal', 'status' => 'success', 'description' => 'Identity history fixture']);
    $testDb->prepare("UPDATE users SET full_name = 'Renamed Fixture', private_school_id = 777 WHERE id = ?")->execute([$identityId]);
    expectStatus(request('user_management.php?action=delete&id=' . $identityId, 'POST', [], $sdo), 200, 'Disposable history actor can be deleted');
    $preserved = request('audit_logs.php?search=identity_preservation', 'GET', null, $sdo)['json']['data'][0];
    check($preserved['actor_name'] === 'Delete Fixture' && $preserved['school_name'] === 'Private Renamed' && (int)$preserved['school_id'] === 1, 'Actor and school snapshots survive account rename, reassignment, and deletion');
    $health = request('audit_logs.php?list=health', 'GET', null, $sdo);
    check($health['json']['data']['history_protected'] === true, 'Audit history update/delete protection is installed');
    foreach (['UPDATE audit_logs SET description = \'Tampered\' WHERE id = 1', 'DELETE FROM audit_logs WHERE id = 1'] as $sql) {
        try { $testDb->exec($sql); check(false, 'Audit history mutation must be blocked'); }
        catch (PDOException $e) { check($e->getCode() === '45000', 'Database rejects audit history mutation'); }
    }
    $testDb->beginTransaction();
    auditEnsureTable($testDb);
    auditLog(['pdo' => $testDb, 'user_id' => 1, 'role' => 'admin', 'action' => 'rollback_probe', 'module' => 'test', 'status' => 'success']);
    check($testDb->inTransaction(), 'Audit initialization does not implicitly commit a business transaction');
    $testDb->rollBack();
    check((int)scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'rollback_probe'") === 0, 'Rolled-back audit writes do not claim a successful committed change');
    $testDb->exec('ALTER TABLE audit_logs DROP COLUMN file_name');
    expectStatus(request('audit_logs.php?list=health', 'GET', null, $sdo), 200, 'Partial legacy audit schema repairs missing file-name column');
    $csv = request('audit_logs.php?export=csv&school_type=private&school_id=1', 'GET', null, $sdo, [], null, true);
    check($csv['status'] === 200 && str_contains($csv['raw'], 'actor_name') && str_contains($csv['raw'], 'request_id') && str_contains($csv['raw'], 'Delete Fixture'), 'CSV export preserves the evidence needed for review');
    check((int)scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'export'") === 1, 'Exporting audit evidence is itself logged');

    $challenge = bin2hex(random_bytes(32));
    $testDb->prepare("INSERT INTO two_factor_codes (user_id, code, temp_token, expires_at) VALUES (1, '483251', ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))")->execute([$challenge]);
    $challengeInput = ['temp_token' => $challenge, 'code' => '483251'];
    expectStatus(request('verify-2fa.php', 'POST', $challengeInput), 200, 'A valid 2FA challenge creates a session');
    expectStatus(request('verify-2fa.php', 'POST', $challengeInput), 401, 'A used 2FA challenge is rejected');

    $registeredReset = request('forgot-password.php', 'POST', ['email' => 'sdo@example.test']);
    $unknownReset = request('forgot-password.php', 'POST', ['email' => 'unknown@example.test']);
    expectStatus($registeredReset, 200, 'Registered address receives a generic reset response');
    expectStatus($unknownReset, 200, 'Unknown address receives the same reset status');
    check($registeredReset['json']['message'] === $unknownReset['json']['message'] && strlen($unknownReset['json']['data']['token']) === 100, 'Reset responses have a consistent public shape');
    expectStatus(request('forgot-password.php', 'POST', ['email' => 'SDO@example.test']), 429, 'Reset throttling applies across email case variants');
    $issuedToken = $registeredReset['json']['data']['token'];
    check((int)scalar('SELECT COUNT(*) FROM password_reset_tokens WHERE token = ? AND is_used = 0', [$issuedToken]) === 1, 'Throttled requests preserve the outstanding reset token');
    $testDb->prepare('DELETE FROM password_reset_tokens WHERE token = ?')->execute([$issuedToken]);

    $resetInsert = $testDb->prepare("INSERT INTO password_reset_tokens (user_id, token, code, expires_at) VALUES (1, ?, '483251', DATE_ADD(NOW(), INTERVAL 15 MINUTE))");
    $resetToken = bin2hex(random_bytes(50));
    $resetInsert->execute([$resetToken]);
    $resetInput = ['token' => $resetToken, 'code' => '111111', 'password' => 'FixtureNewPassword42', 'password_confirm' => 'FixtureNewPassword42'];
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $endpoint = $attempt % 2 === 0 ? 'verify-reset-code.php' : 'reset-password.php';
        expectStatus(request($endpoint, 'POST', $resetInput), 400, 'Incorrect reset code is rejected');
    }
    check((int)scalar('SELECT attempts FROM password_reset_tokens WHERE token = ?', [$resetToken]) === 5, 'Both reset endpoints share the attempt counter');
    $resetInput['code'] = '483251';
    expectStatus(request('reset-password.php', 'POST', $resetInput), 400, 'Correct code cannot unlock an exhausted token');
    $resetInput['token'] = bin2hex(random_bytes(50));
    $resetInsert->execute([$resetInput['token']]);
    expectStatus(request('reset-password.php', 'POST', $resetInput), 200, 'A fresh token can reset the password');
    check((int)scalar('SELECT COUNT(*) FROM login_sessions WHERE user_id = 1') === 0, 'Successful password reset revokes existing sessions');

    echo PHP_EOL . $passed . ' checks passed. Real school data and email delivery were not changed.' . PHP_EOL;

    if (in_array('--browser', $argv, true)) {
        foreach (['js', 'css'] as $folder) {
            mkdir($runtime . '/' . $folder);
            foreach (glob($root . '/' . $folder . '/*') as $file) if (is_file($file)) copy($file, $runtime . '/' . $folder . '/' . basename($file));
        }
        foreach (glob($root . '/*.html') as $file) copy($file, $runtime . '/' . basename($file));
        // Loopback fixture only: never copied to the application or deployment package.
        file_put_contents($runtime . '/fixture-audit-login.php', "<?php\n" .
            "\$portal = (\$_GET['side'] ?? '') === 'school';\n" .
            "setcookie(\$portal ? 'school_session_token' : 'session_token', \$portal ? 'public-fixture' : 'sdo-fixture', ['path' => '/', 'httponly' => true]);\n" .
            "header('Location: ' . (\$portal ? 'school-portal-audit.html' : 'audit-logs.html'));\n");
        echo 'BROWSER TEST URL: ' . $base . '/school-portal.html' . PHP_EOL;
        echo 'BROWSER TEST STOP FILE: ' . $runtime . '/stop' . PHP_EOL;
        flush();
        $deadline = time() + 1800;
        while (!file_exists($runtime . '/stop') && time() < $deadline) { clearstatcache(); usleep(200000); }
    }
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $testDb = null;
    if ($created) {
        if (!preg_match('/^qatalyst_portal_test_[a-f0-9]{12}$/D', $testName) || $testName === DB_NAME) throw new RuntimeException('Unsafe test database cleanup.');
        $adminDb->exec("DROP DATABASE `$testName`");
    }
    if (is_dir($runtime)) removeRuntime($runtime, __DIR__ . '/.runtime');
}
