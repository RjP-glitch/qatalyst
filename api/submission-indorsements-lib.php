<?php

declare(strict_types=1);

const DS_INDORSEMENT_TYPES = [
    'calendar' => 'school_calendar',
    'tuition' => 'tuition_increase',
    'no_tuition' => 'no_increase',
    'permit' => 'school_permit',
];

function dsEnsureSubmissionIndorsements(PDO $pdo): void
{
    try {
        $pdo->query('SELECT 1 FROM school_submission_indorsements LIMIT 0');
        return;
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== 1146) throw $error;
    }
    // Install before opening the workflow transaction because MySQL DDL commits it.
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_submission_indorsements (
        submission_key VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ind_number INT UNSIGNED NOT NULL,
        letter_json MEDIUMTEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (submission_key, ind_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function dsSubmissionHistory(array $record): array
{
    $history = json_decode((string)($record['history_json'] ?? ''), true);
    if (!is_array($history)) return [];
    return array_is_list($history) ? $history : [$history];
}

function dsSubmissionPermitMeta(array $record): array
{
    foreach (dsSubmissionHistory($record) as $event) {
        if (is_array($event['gpr3_submission'] ?? null)) return $event['gpr3_submission'];
    }
    return [];
}

function dsSubmissionIndorsementKey(array $record): string
{
    $batchId = $record['type'] === 'permit' ? trim((string)(dsSubmissionPermitMeta($record)['permit_batch_id'] ?? '')) : '';
    return $batchId === ''
        ? 'submission:' . (int)$record['id']
        : 'permit:' . hash('sha256', $record['user_id'] . ':' . $batchId);
}

function dsLockIndorsementSubmissions(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT * FROM school_submissions WHERE id = ?');
    $stmt->execute([$id]);
    $record = $stmt->fetch();
    if (!$record) throw new RuntimeException('Submission not found.', 404);

    $key = dsSubmissionIndorsementKey($record);
    if (str_starts_with($key, 'permit:')) {
        $stmt = $pdo->prepare("SELECT * FROM school_submissions WHERE user_id = ? AND type = 'permit' ORDER BY id FOR UPDATE");
        $stmt->execute([$record['user_id']]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM school_submissions WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
    }
    $records = array_values(array_filter($stmt->fetchAll(), static fn(array $row): bool => dsSubmissionIndorsementKey($row) === $key));
    if (!in_array($id, array_map('intval', array_column($records, 'id')), true)) {
        throw new RuntimeException('The submission changed. Reopen it to continue.', 409);
    }
    return [$key, $records];
}

function dsHistoricalIndorsementNumber(array $record): int
{
    $count = 0;
    $forwarded = false;
    foreach (dsSubmissionHistory($record) as $event) {
        $status = normalizeSubmissionWorkflowStatus((string)($event['status'] ?? ''));
        if ($status === 'For Endorsement' && !$forwarded) {
            $count++;
            $forwarded = true;
        } elseif (in_array($status, ['Returned for Correction', 'Pending Review', 'draft'], true)) {
            $forwarded = false;
        }
    }
    return max($count, (int)($record['indorsement_count'] ?? 0));
}

function dsIndorsementSchoolYear(array $record): string
{
    $year = trim((string)($record['school_year'] ?? ''));
    if ($year === '' && preg_match('/\((\d{4}\s*[-\x{2010}-\x{2015}]\s*\d{4})\)/u', (string)($record['title'] ?? ''), $match)) {
        $year = $match[1];
    }
    return preg_replace('/\s*[\x{2010}-\x{2015}\x{2212}-]\s*/u', '-', preg_replace('/^SY\s*/i', '', $year));
}

function dsIndorsementDirectoryLevels(string $value): string
{
    $levels = json_decode($value, true);
    if (!is_array($levels)) return $value;
    $labels = ['preschool' => 'Preschool', 'kindergarten' => 'Kindergarten'] + dsTuitionLevelLabels();
    return implode(' + ', array_map(static fn(string $level): string => $labels[strtolower($level)] ?? $level, array_filter($levels, 'is_string')));
}

function dsBuildIndorsementLetter(PDO $pdo, array $record): array
{
    $type = $record['type'];
    $school = [];
    if (!empty($record['private_school_id'])) {
        $stmt = $pdo->prepare("SELECT name, levels, CONCAT_WS(', ', NULLIF(street_address, ''), NULLIF(barangay, ''), NULLIF(city, '')) AS address
            FROM private_schools WHERE id = ?");
        $stmt->execute([$record['private_school_id']]);
        $school = $stmt->fetch() ?: [];
    } elseif (!empty($record['school_id'])) {
        $stmt = $pdo->prepare('SELECT school_name AS name FROM public_schools WHERE id = ?');
        $stmt->execute([$record['school_id']]);
        $school = $stmt->fetch() ?: [];
    }

    $letter = [
        'type' => DS_INDORSEMENT_TYPES[$type],
        'school_name' => $school['name'] ?? $record['title'] ?? '',
        'address' => $school['address'] ?? '',
        'school_year' => dsIndorsementSchoolYear($record),
        'level' => dsIndorsementDirectoryLevels((string)($school['levels'] ?? '')),
        'total_days' => '',
        'start_date' => '',
        'end_date' => '',
        'letter_date' => date('Y-m-d'),
        'sig_name' => '',
        'sig_position' => '',
        'body_text' => '',
    ];

    if ($type === 'calendar' && !empty($record['calendar_document_id'])) {
        $stmt = $pdo->prepare('SELECT payload_json FROM school_calendar_documents WHERE id = ?');
        $stmt->execute([$record['calendar_document_id']]);
        $payload = json_decode((string)$stmt->fetchColumn(), true);
        $calendars = is_array($payload['calendars'] ?? null) ? $payload['calendars'] : (is_array($payload) ? [$payload] : []);
        $days = $startDates = $endDates = [];
        foreach ($calendars as $calendar) {
            if (!is_array($calendar)) continue;
            $form = $calendar['form'] ?? [];
            $letter['school_name'] = ($form['f_school'] ?? '') ?: $letter['school_name'];
            $letter['address'] = ($form['f_chk_address'] ?? '') ?: $letter['address'];
            $letter['level'] = ($form['f_dept'] ?? '') ?: $letter['level'];
            $startDates[] = (string)($form['f_opening'] ?? '');
            $endDates[] = (string)($form['f_closing'] ?? '');
            $days[] = array_sum(array_column(dsComputeSchoolDaysByMonth($calendar), 'days'));
        }
        if (is_array($payload['levels'] ?? null) && $payload['levels']) $letter['level'] = implode(' + ', $payload['levels']);
        if (count(array_unique($days)) === 1 && $days[0] > 0) $letter['total_days'] = (string)$days[0];
        if (count(array_unique($startDates)) === 1) $letter['start_date'] = $startDates[0];
        if (count(array_unique($endDates)) === 1) $letter['end_date'] = $endDates[0];
    } elseif ($type === 'permit') {
        $meta = dsSubmissionPermitMeta($record);
        $letter['school_name'] = ($meta['school_name'] ?? '') ?: $letter['school_name'];
        $letter['address'] = ($meta['address'] ?? '') ?: $letter['address'];
        $letter['level'] = ($meta['course'] ?? '') ?: $letter['level'];
        $letter['permit_application_type'] = $meta['app_type'] ?? '';
    } elseif (in_array($type, ['tuition', 'no_tuition'], true)) {
        $doc = dsFindTuitionDocument($pdo, $record);
        $payload = json_decode((string)($doc['payload_json'] ?? ''), true);
        $form = $payload['form'] ?? [];
        $levels = [];
        foreach (dsTuitionLevelLabels() as $key => $label) {
            if (!empty($doc['has_' . $key] ?? $payload['has_' . $key] ?? $form['has_' . $key] ?? false)) $levels[] = $label;
        }
        if ($levels) $letter['level'] = implode(' + ', $levels);
    }

    try {
        $signatory = $pdo->query("SELECT name, position FROM personnel_directory
            WHERE LOWER(position) LIKE '%schools division superintendent%' AND LOWER(position) NOT LIKE '%assistant%'
            ORDER BY division, name, id LIMIT 1")->fetch();
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== 1146) throw $error;
        $signatory = [];
    }
    $letter['sig_name'] = $signatory['name'] ?? 'ROWENA T. QUIAMBAO, CESO VI';
    $letter['sig_position'] = $signatory['position'] ?? 'Schools Division Superintendent';
    return $letter;
}

function dsReadIndorsementLetters(PDO $pdo, string $key): array
{
    $stmt = $pdo->prepare('SELECT ind_number, letter_json, updated_at FROM school_submission_indorsements WHERE submission_key = ? ORDER BY ind_number DESC FOR UPDATE');
    $stmt->execute([$key]);
    $letters = [];
    foreach ($stmt->fetchAll() as $row) {
        $number = (int)$row['ind_number'];
        $letters[$number] = json_decode($row['letter_json'], true, 512, JSON_THROW_ON_ERROR)
            + ['ind_number' => $number, 'updated_at' => $row['updated_at']];
    }
    return $letters;
}

function dsInsertIndorsementLetter(PDO $pdo, string $key, int $number, array $letter): void
{
    $stmt = $pdo->prepare('INSERT INTO school_submission_indorsements (submission_key, ind_number, letter_json) VALUES (?, ?, ?)');
    $stmt->execute([$key, $number, json_encode($letter, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}

function dsImportLegacyIndorsements(PDO $pdo, string $key, array $record): void
{
    $privateId = (int)($record['private_school_id'] ?? 0);
    $publicId = (int)($record['school_id'] ?? 0);
    $year = dsIndorsementSchoolYear($record);
    if ((!$privateId && !$publicId) || $year === '') return;

    $identity = $privateId ? 'private_school_id = ?' : 'school_id = ? AND COALESCE(private_school_id, 0) = 0';
    $stmt = $pdo->prepare("SELECT * FROM school_submissions WHERE {$identity} AND type = ?");
    $stmt->execute([$privateId ?: $publicId, $record['type']]);
    foreach ($stmt->fetchAll() as $other) {
        // The former school/type/year records cannot identify an individual application.
        if (dsIndorsementSchoolYear($other) === $year && dsSubmissionIndorsementKey($other) !== $key) return;
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM school_indorsements WHERE {$identity} AND type = ? ORDER BY updated_at DESC, id DESC");
        $stmt->execute([$privateId ?: $publicId, DS_INDORSEMENT_TYPES[$record['type']]]);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== 1146) throw $error;
        return;
    }
    $imported = [];
    foreach ($stmt->fetchAll() as $old) {
        $number = (int)$old['ind_number'];
        if ($number < 1 || isset($imported[$number]) || dsIndorsementSchoolYear($old) !== $year) continue;
        $letter = array_intersect_key($old, array_flip([
            'type', 'school_name', 'address', 'school_year', 'level', 'letter_date', 'sig_name', 'sig_position', 'preview_text',
        ]));
        dsInsertIndorsementLetter($pdo, $key, $number, $letter + ['total_days' => '', 'start_date' => '', 'end_date' => '', 'body_text' => '']);
        $imported[$number] = true;
    }
}

function dsGetIndorsementLetters(PDO $pdo, string $key, array $records): array
{
    $letters = dsReadIndorsementLetters($pdo, $key);
    if ($letters) return $letters;
    dsImportLegacyIndorsements($pdo, $key, $records[0]);
    $letters = dsReadIndorsementLetters($pdo, $key);
    if ($letters) return $letters;

    // Provide a letter for records forwarded before the automatic save existed.
    foreach ($records as $record) {
        if (!in_array(normalizeSubmissionWorkflowStatus((string)$record['status']), ['For Endorsement', 'Approved', 'Released to School'], true)) continue;
        $number = max(1, ...array_map('dsHistoricalIndorsementNumber', $records));
        $letter = dsBuildIndorsementLetter($pdo, $record);
        $letter['reconstructed'] = true;
        $date = ($record['date_actioned'] ?? '') ?: (($record['reviewed_at'] ?? '') ?: ($record['updated_at'] ?? ''));
        $letter['letter_date'] = substr((string)$date, 0, 10) ?: $letter['letter_date'];
        dsInsertIndorsementLetter($pdo, $key, $number, $letter);
        return dsReadIndorsementLetters($pdo, $key);
    }
    return [];
}

function dsManageSubmissionIndorsements(PDO $pdo, array $body, string $action): void
{
    try {
        dsEnsureSubmissionIndorsements($pdo);
        $pdo->beginTransaction();
        [$key, $records] = dsLockIndorsementSubmissions($pdo, (int)($body['id'] ?? 0));
        if (!isset(DS_INDORSEMENT_TYPES[$records[0]['type']])) throw new RuntimeException('This submission type has no indorsement letter.', 422);
        $letters = dsGetIndorsementLetters($pdo, $key, $records);
        if ($action === 'save_indorsement') {
            $number = (int)($body['ind_number'] ?? 0);
            if (!isset($letters[$number])) throw new RuntimeException('Saved indorsement not found.', 404);
            $fields = $body['letter'] ?? [];
            $letter = $letters[$number];
            unset($letter['ind_number'], $letter['updated_at']);
            foreach (['school_name', 'address', 'school_year', 'level', 'letter_date', 'sig_name', 'sig_position', 'total_days', 'start_date', 'end_date', 'body_text'] as $field) {
                if (!is_string($fields[$field] ?? null)) throw new RuntimeException('The letter fields are incomplete.', 422);
                $value = trim($fields[$field]);
                if (strlen($value) > ($field === 'body_text' ? 50000 : 1000)) throw new RuntimeException('One of the letter fields is too long.', 422);
                $letter[$field] = $value;
            }
            // A structured body replaces the old, complete plain-text preview.
            unset($letter['preview_text']);
            $stmt = $pdo->prepare('UPDATE school_submission_indorsements SET letter_json = ? WHERE submission_key = ? AND ind_number = ?');
            $stmt->execute([json_encode($letter, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $key, $number]);
            $letters = dsReadIndorsementLetters($pdo, $key);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        dsIndorsementError($pdo, $e);
    }
    respond(true, 'OK', ['letters' => array_values($letters)]);
}

function actionForwardSubmission(PDO $pdo, int $id, array $body, array $authUser): never
{
    $newStatus = 'For Endorsement';
    $changes = [];
    try {
        dsEnsureSubmissionIndorsements($pdo);
        $pdo->beginTransaction();
        [$key, $records] = dsLockIndorsementSubmissions($pdo, $id);
        if (!isset(DS_INDORSEMENT_TYPES[$records[0]['type']])) throw new RuntimeException('This submission type has no indorsement letter.', 422);

        $alreadyForwarded = false;
        foreach ($records as $record) {
            $status = normalizeSubmissionWorkflowStatus((string)$record['status']);
            if (isEditRequestPending(dsSubmissionHistory($record))) {
                throw new RuntimeException('This document is locked while its edit request is waiting for SDO approval.', 409);
            }
            if ($status === 'Returned for Correction') {
                throw new RuntimeException('The school must resubmit this document after making corrections.', 409);
            }
            if (!in_array($status, ['Pending Review', $newStatus], true)) {
                throw new RuntimeException('The submission must be in Pending Review to forward it for indorsement.', 409);
            }
            if ((int)$record['id'] === $id && isset($body['expected_status'])
                && (!is_string($body['expected_status']) || normalizeSubmissionWorkflowStatus($body['expected_status']) !== $status)) {
                throw new RuntimeException('The submission status changed. Review the available actions.', 409);
            }
            $alreadyForwarded = $alreadyForwarded || $status === $newStatus;
        }

        $letters = dsGetIndorsementLetters($pdo, $key, $records);
        $number = max(0, ...array_keys($letters), ...array_map('dsHistoricalIndorsementNumber', $records));
        if (!$alreadyForwarded) {
            $number++;
            dsInsertIndorsementLetter($pdo, $key, $number, dsBuildIndorsementLetter($pdo, $records[0]));
        }
        foreach ($records as $record) {
            $remarks = clean($body['remarks'] ?? $record['remarks'] ?? '');
            if (normalizeSubmissionWorkflowStatus((string)$record['status']) === $newStatus && $remarks === (string)($record['remarks'] ?? '')) continue;
            if (!dsWriteSubmissionStatus($pdo, $record, $newStatus, $remarks, $authUser, $number)) {
                throw new RuntimeException('The submission changed while it was being updated. Review the available actions.', 409);
            }
            $changes[] = [$record, $remarks];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        dsIndorsementError($pdo, $e);
    }

    foreach ($changes as [$record, $remarks]) {
        dsAfterSubmissionUpdate($pdo, $record, $newStatus, $remarks, $authUser);
    }
    respond(true, 'Submission forwarded and indorsement saved.', ['indorsement_number' => $number]);
}

function dsIndorsementError(PDO $pdo, Throwable $error): never
{
    if ($pdo->inTransaction()) $pdo->rollBack();
    $code = (int)$error->getCode();
    if (in_array($code, [404, 409, 422], true)) respond(false, $error->getMessage(), null, $code);
    error_log('[submission-indorsements] ' . $error->getMessage());
    respond(false, 'Could not save or load the submission indorsement. Please try again.', null, 500);
}
