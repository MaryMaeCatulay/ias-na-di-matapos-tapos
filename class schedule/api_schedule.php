<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

try {
    // load centralized DB credentials from configuration file
    $cfg = require __DIR__ . '/db_config.php';
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
    if ($conn->connect_error) throw new Exception('DB: ' . $conn->connect_error);
    $conn->set_charset("utf8mb4");

    function extractDisplaySectionCode($value) {
        $raw = trim((string)$value);
        if ($raw === '') return '';
        $parts = explode('@@', $raw, 2);
        return trim((string)($parts[0] ?? ''));
    }

    function resolveFacultyNameById($conn, $facultyId) {
        $facultyId = (int)$facultyId;
        if ($facultyId <= 0) return null;

        $empCols = [];
        $cres = $conn->query("SHOW COLUMNS FROM employees");
        if ($cres) {
            while ($crow = $cres->fetch_assoc()) $empCols[] = $crow['Field'];
        }

        $pkCandidates = ['faculty_id','employee_id','id','employee_number'];
        $pkCol = null;
        foreach ($pkCandidates as $c) {
            if (in_array($c, $empCols, true)) {
                $pkCol = $c;
                break;
            }
        }
        if (!$pkCol) return null;

        if (in_array('first_name', $empCols, true) && in_array('last_name', $empCols, true)) {
            $nameExpr = "CONCAT_WS(' ', first_name, last_name)";
        } elseif (in_array('employee_name', $empCols, true)) {
            $nameExpr = 'employee_name';
        } elseif (in_array('first_name', $empCols, true)) {
            $nameExpr = 'first_name';
        } else {
            return null;
        }

        $stmt = $conn->prepare("SELECT $nameExpr AS name FROM employees WHERE $pkCol = ? LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param('i', $facultyId);
        $stmt->execute();
        $res = $stmt->get_result();
        $name = ($res && $res->num_rows > 0) ? ($res->fetch_assoc()['name'] ?? null) : null;
        $stmt->close();
        return $name;
    }

    function requirePrepared($stmt, $conn, $context) {
        if (!$stmt) {
            throw new Exception($context . ' prepare failed: ' . $conn->error);
        }
        return $stmt;
    }

    function requireExecuted($stmt, $context) {
        if (!$stmt->execute()) {
            throw new Exception($context . ' execute failed: ' . $stmt->error);
        }
    }

    // GET SECTIONS
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getSections') {
        $query = "SELECT s.section_id,
                         s.section_code,
                         s.subject_id,
                         s.period_id,
                         s.faculty_id,
                         s.room_id,
                         s.max_slots,
                         s.enrolled_count,
                         s.schedule_days,
                         s.time_start,
                         s.time_end,
                         sub.subject_name,
                         sub.subject_code,
                         sub.subject_type,
                         r.room_number AS room_number,
                         ep.school_year,
                         CASE
                             WHEN ep.semester = '1st Semester' THEN '1st Sem'
                             WHEN ep.semester = '2nd Semester' THEN '2nd Sem'
                             ELSE ep.semester
                         END AS category_label
                  FROM sections s
                  LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                  LEFT JOIN rooms r ON s.room_id = r.room_id
                  LEFT JOIN enrollment_periods ep ON s.period_id = ep.period_id
                  WHERE COALESCE(TRIM(s.section_code), '') <> ''
                    AND s.subject_id IS NOT NULL
                  ORDER BY s.section_id DESC";
        $result = $conn->query($query);
        if (!$result) {
            throw new Exception('getSections query failed: ' . $conn->error);
        }

        $sections = [];
        while ($row = $result->fetch_assoc()) {
            $row['max_slots'] = isset($row['max_slots']) ? max(50, intval($row['max_slots'])) : 50;
            $row['enrolled_count'] = isset($row['enrolled_count']) ? intval($row['enrolled_count']) : 0;
            $row['stored_section_code'] = $row['section_code'];
            $row['section_code'] = extractDisplaySectionCode($row['section_code']);
            $row['faculty_name'] = resolveFacultyNameById($conn, $row['faculty_id'] ?? 0) ?: '';
            $sections[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $sections]);
        exit;
    }

        // GET ALL SCHEDULES (for view_classtimetable.html)
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getScheduleAll') {
        $query = "SELECT s.section_id, s.section_code, s.schedule_days AS schedule_day, s.time_start, s.time_end,
                         s.faculty_id, sub.subject_name, sub.subject_code, sub.subject_type,
                         r.room_number AS room_number, NULL AS faculty_name
                  FROM sections s
                  LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                  LEFT JOIN rooms r ON s.room_id = r.room_id
                  WHERE COALESCE(s.schedule_days,'') <> ''
                    AND COALESCE(s.time_start,'') <> ''
                  ORDER BY s.section_code ASC, s.schedule_days ASC, s.time_start ASC";
        $result = $conn->query($query);
        $schedules = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $row['section_code'] = extractDisplaySectionCode($row['section_code'] ?? '');
                if (empty($row['faculty_name']) && !empty($row['faculty_id'])) {
                    $row['faculty_name'] = resolveFacultyNameById($conn, $row['faculty_id']);
                }
                $schedules[] = $row;
            }
        }
        echo json_encode(['success' => true, 'data' => $schedules]);
        exit;
        }

    // GET SCHEDULE FOR SECTION (used by module2)
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getSchedule') {
        $sec_id = isset($_GET['section_id']) ? (int)$_GET['section_id'] : 0;
        if ($sec_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid section']);
            exit;
        }
        $codeStmt = requirePrepared($conn->prepare("SELECT section_code FROM sections WHERE section_id = ? LIMIT 1"), $conn, 'getSchedule section lookup');
        $codeStmt->bind_param('i', $sec_id);
        requireExecuted($codeStmt, 'getSchedule section lookup');
        $codeRes = $codeStmt->get_result();
        $codeRow = $codeRes ? $codeRes->fetch_assoc() : null;
        $codeStmt->close();
        if (!$codeRow) {
            echo json_encode(['success' => false, 'message' => 'Section not found']);
            exit;
        }

        $displaySectionCode = extractDisplaySectionCode($codeRow['section_code'] ?? '');
        $stmt = requirePrepared($conn->prepare("SELECT s.section_id, s.section_code, s.schedule_days AS schedule_day, s.time_start, s.time_end,
                                       s.faculty_id, sub.subject_name, r.room_number AS room_number, NULL AS faculty_name
                                FROM sections s
                                LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                                LEFT JOIN rooms r ON s.room_id = r.room_id
                                WHERE (s.section_code = ? OR s.section_code LIKE CONCAT(?, '@@%'))
                                  AND COALESCE(s.schedule_days,'') <> ''
                                  AND COALESCE(s.time_start,'') <> ''
                                  AND COALESCE(sub.subject_name, '') NOT LIKE '%|%'
                                ORDER BY s.schedule_days ASC, s.time_start ASC, s.section_id ASC"), $conn, 'getSchedule rows');
        $stmt->bind_param('ss', $displaySectionCode, $displaySectionCode);
        requireExecuted($stmt, 'getSchedule rows');
        $res = $stmt->get_result();
        $schedules = [];
        while ($row = $res->fetch_assoc()) {
            $row['section_code'] = extractDisplaySectionCode($row['section_code'] ?? '');
            if (empty($row['faculty_name']) && !empty($row['faculty_id'])) {
                $row['faculty_name'] = resolveFacultyNameById($conn, $row['faculty_id']);
            }
            $schedules[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $schedules]);
        exit;
    }

    // ASSIGN SCHEDULE (stored in sections table)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assignSchedule') {
        $sec_id = (int)($_POST['section_id'] ?? 0);
        $day = trim($_POST['schedule_days'] ?? '');
        $stime = trim($_POST['time_start'] ?? '');
        $etime = trim($_POST['time_end'] ?? '');
        $subject = trim($_POST['subject_name'] ?? '');
        $subject_id_raw = $_POST['subject_id'] ?? '';
        $subject_id = is_numeric($subject_id_raw) ? (int)$subject_id_raw : 0;
        $room = trim($_POST['room_number'] ?? '');
        $faculty = trim($_POST['faculty_name'] ?? '');
        // Debug log: received values
        file_put_contents('assignSchedule_debug.log', "Received: section_id=$sec_id, day=$day, time_start=$stime, time_end=$etime, subject_name=$subject, room_number=$room, faculty_name=$faculty\n", FILE_APPEND);
        if ($sec_id <= 0 || empty($day) || empty($stime) || empty($etime) || empty($subject)) {
            file_put_contents('assignSchedule_debug.log', "Missing required fields\n", FILE_APPEND);
            echo json_encode(['success' => false, 'message' => 'Fill all fields']);
            exit;
        }

        // Helper: convert time to minutes
        function toMinutes($t) {
            $parts = explode(':', $t);
            if (count($parts) >= 2) return intval($parts[0])*60 + intval($parts[1]);
            return null;
        }
        $new_start = toMinutes($stime);
        $new_end = toMinutes($etime);

        // Helper: check time overlap
        function rangesOverlap($aStart, $aEnd, $bStart, $bEnd) {
            if ($aStart === null || $bStart === null) return false;
            if ($aEnd === null) $aEnd = $aStart + 60;
            if ($bEnd === null) $bEnd = $bStart + 60;
            return ($aStart < $bEnd) && ($bStart < $aEnd);
        }

        $sectionStmt = requirePrepared($conn->prepare("SELECT section_id, section_code, subject_id, period_id, faculty_id, room_id, max_slots, enrolled_count, schedule_days, time_start, time_end
                                       FROM sections WHERE section_id = ? LIMIT 1"), $conn, 'assignSchedule section lookup');
        $sectionStmt->bind_param('i', $sec_id);
        requireExecuted($sectionStmt, 'assignSchedule section lookup');
        $sectionRes = $sectionStmt->get_result();
        $sectionRow = $sectionRes ? $sectionRes->fetch_assoc() : null;
        $sectionStmt->close();
        if (!$sectionRow) {
            echo json_encode(['success' => false, 'message' => 'Section not found.']);
            exit;
        }

        $displaySectionCode = extractDisplaySectionCode($sectionRow['section_code'] ?? '');
        $assignSubjectId = $subject_id > 0 ? $subject_id : (int)($sectionRow['subject_id'] ?? 0);
        if ($subject !== '') {
            $exactSubjectLookup = requirePrepared($conn->prepare("SELECT subject_id FROM subjects WHERE subject_name = ? ORDER BY subject_id ASC LIMIT 1"), $conn, 'assignSchedule exact subject lookup');
            $exactSubjectLookup->bind_param('s', $subject);
            requireExecuted($exactSubjectLookup, 'assignSchedule exact subject lookup');
            $exactSubjectRes = $exactSubjectLookup->get_result();
            if ($exactSubjectRes && $exactSubjectRes->num_rows > 0) {
                $assignSubjectId = (int)$exactSubjectRes->fetch_assoc()['subject_id'];
            }
            $exactSubjectLookup->close();
        }
        if ($assignSubjectId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid subject selected.']);
            exit;
        }

        if (!empty($room)) {
            $roomStmt = requirePrepared($conn->prepare("SELECT s.section_id, s.section_code, s.time_start, s.time_end
                                        FROM sections s
                                        LEFT JOIN rooms r ON s.room_id = r.room_id
                                        WHERE r.room_number = ?
                                          AND s.schedule_days = ?
                                          AND s.section_id <> ?
                                          AND COALESCE(s.time_start,'') <> ''"), $conn, 'assignSchedule room conflict');
            $roomStmt->bind_param('ssi', $room, $day, $sec_id);
            requireExecuted($roomStmt, 'assignSchedule room conflict');
            $roomRes = $roomStmt->get_result();
            while ($row = $roomRes->fetch_assoc()) {
                $exist_start = toMinutes($row['time_start']);
                $exist_end = toMinutes($row['time_end']);
                if (rangesOverlap($new_start, $new_end, $exist_start, $exist_end)) {
                    echo json_encode(['success' => false, 'message' => 'Room conflict: Room is already booked for another section at this time.']);
                    $roomStmt->close();
                    exit;
                }
            }
            $roomStmt->close();
        }

        if (!empty($sectionRow['faculty_id'])) {
            $facultyId = (int)$sectionRow['faculty_id'];
            $facStmt = requirePrepared($conn->prepare("SELECT section_id, time_start, time_end
                                       FROM sections
                                       WHERE faculty_id = ?
                                         AND schedule_days = ?
                                         AND section_id <> ?
                                         AND COALESCE(time_start,'') <> ''"), $conn, 'assignSchedule teacher conflict');
            $facStmt->bind_param('isi', $facultyId, $day, $sec_id);
            requireExecuted($facStmt, 'assignSchedule teacher conflict');
            $facRes = $facStmt->get_result();
            while ($row = $facRes->fetch_assoc()) {
                $exist_start = toMinutes($row['time_start']);
                $exist_end = toMinutes($row['time_end']);
                if (rangesOverlap($new_start, $new_end, $exist_start, $exist_end)) {
                    echo json_encode(['success' => false, 'message' => 'Teacher conflict: This instructor already has a class at this time.']);
                    $facStmt->close();
                    exit;
                }
            }
            $facStmt->close();
        }

        $slotToken = strtoupper(preg_replace('/[^A-Z0-9]/', '', $day . $stime . $etime));
        if ($slotToken === '') $slotToken = date('His');
        $storedSectionCode = $displaySectionCode . '@@' . $assignSubjectId . '@@' . $slotToken;

        $existingScheduleStmt = requirePrepared($conn->prepare("SELECT section_id
                                     FROM sections
                                     WHERE (section_code = ? OR section_code LIKE CONCAT(?, '@@%'))
                                       AND subject_id = ?
                                       AND schedule_days = ?
                                       AND time_start = ?
                                       AND time_end = ?
                                     LIMIT 1"), $conn, 'assignSchedule existing row');
        $existingScheduleStmt->bind_param('ssisss', $displaySectionCode, $displaySectionCode, $assignSubjectId, $day, $stime, $etime);
        requireExecuted($existingScheduleStmt, 'assignSchedule existing row');
        $existingScheduleRes = $existingScheduleStmt->get_result();
        $existingScheduleRow = $existingScheduleRes ? $existingScheduleRes->fetch_assoc() : null;
        $existingScheduleStmt->close();

        if ($existingScheduleRow) {
            $savedSectionId = (int)$existingScheduleRow['section_id'];
            $upd = requirePrepared($conn->prepare("UPDATE sections SET schedule_days = ?, time_start = ?, time_end = ?, room_id = ?, faculty_id = ? WHERE section_id = ?"), $conn, 'assignSchedule update');
            $roomId = isset($sectionRow['room_id']) && $sectionRow['room_id'] !== null ? (int)$sectionRow['room_id'] : null;
            $facultyId = isset($sectionRow['faculty_id']) && $sectionRow['faculty_id'] !== null ? (int)$sectionRow['faculty_id'] : null;
            $upd->bind_param('sssiii', $day, $stime, $etime, $roomId, $facultyId, $savedSectionId);
            requireExecuted($upd, 'assignSchedule update');
            $upd->close();
        } else {
            $ins = requirePrepared($conn->prepare("INSERT INTO sections (section_code, subject_id, period_id, faculty_id, room_id, max_slots, enrolled_count, schedule_days, time_start, time_end)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"), $conn, 'assignSchedule insert');
            $periodId = isset($sectionRow['period_id']) ? (int)$sectionRow['period_id'] : 0;
            $facultyId = isset($sectionRow['faculty_id']) && $sectionRow['faculty_id'] !== null ? (int)$sectionRow['faculty_id'] : null;
            $roomId = isset($sectionRow['room_id']) && $sectionRow['room_id'] !== null ? (int)$sectionRow['room_id'] : null;
            $maxSlots = isset($sectionRow['max_slots']) ? (int)$sectionRow['max_slots'] : 50;
            $enrolledCount = isset($sectionRow['enrolled_count']) ? (int)$sectionRow['enrolled_count'] : 0;
            $ins->bind_param('siiiiiisss', $storedSectionCode, $assignSubjectId, $periodId, $facultyId, $roomId, $maxSlots, $enrolledCount, $day, $stime, $etime);
            requireExecuted($ins, 'assignSchedule insert');
            $savedSectionId = (int)$conn->insert_id;
            $ins->close();
        }

        $savedStmt = requirePrepared($conn->prepare("SELECT s.section_id, s.section_code, s.schedule_days AS schedule_day, s.time_start, s.time_end,
                                            s.faculty_id, sub.subject_name, r.room_number AS room_number, NULL AS faculty_name
                                     FROM sections s
                                     LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                                     LEFT JOIN rooms r ON s.room_id = r.room_id
                                     WHERE s.section_id = ? LIMIT 1"), $conn, 'assignSchedule verify');
        $savedStmt->bind_param('i', $savedSectionId);
        requireExecuted($savedStmt, 'assignSchedule verify');
        $savedRes = $savedStmt->get_result();
        $saved = $savedRes ? $savedRes->fetch_assoc() : null;
        $savedStmt->close();

        // Debug log: verification values
        file_put_contents('assignSchedule_debug.log', "Verification: " . print_r($saved, true) . "\n", FILE_APPEND);

        if ($saved) {
            $saved['section_code'] = extractDisplaySectionCode($saved['section_code'] ?? '');
            $saved['subject_name'] = $subject !== '' ? $subject : ($saved['subject_name'] ?? '');
            $saved['faculty_name'] = resolveFacultyNameById($conn, $saved['faculty_id'] ?? 0);
        }
        // Normalize time values for comparison
        function normalizeTime($t) {
            if (!$t) return '';
            $parts = explode(':', $t);
            if (count($parts) === 2) return $t . ':00'; // e.g. 07:00 -> 07:00:00
            if (count($parts) === 3) return $parts[0] . ':' . $parts[1] . ':' . $parts[2];
            return $t;
        }
        $savedDay = $saved['schedule_day'] ?? '';
        $savedStart = normalizeTime($saved['time_start'] ?? '');
        $savedEnd = normalizeTime($saved['time_end'] ?? '');
        $cmpStart = normalizeTime($stime);
        $cmpEnd = normalizeTime($etime);
        if (!$saved || $savedDay !== $day || $savedStart !== $cmpStart || $savedEnd !== $cmpEnd) {
            file_put_contents('assignSchedule_debug.log', "Verification failed: schedule values not persisted\n", FILE_APPEND);
            throw new Exception('assignSchedule verification failed: schedule values were not persisted');
        }

        file_put_contents('assignSchedule_debug.log', "Verification passed: schedule values persisted\n", FILE_APPEND);
        echo json_encode(['success' => true, 'message' => 'Schedule saved successfully!', 'data' => $saved]);
        exit;
    }

    // UPDATE SECTION SCHEDULE (schedule_days and time_start in sections table)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'updateSectionSchedule') {
        $sec_id = (int)($_POST['section_id'] ?? 0);
        $day = trim($_POST['schedule_days'] ?? '');
        $stime = trim($_POST['time_start'] ?? '');
        $etime = trim($_POST['time_end'] ?? '');
        if ($sec_id <= 0 || empty($day) || empty($stime)) {
            echo json_encode(['success' => false, 'message' => 'Fill all fields for section update']);
            exit;
        }
        // Update the sections table with the new schedule_days and time_start (and optionally time_end)
        if (!empty($etime)) {
            $upd = requirePrepared($conn->prepare("UPDATE sections SET schedule_days = ?, time_start = ?, time_end = ? WHERE section_id = ?"), $conn, 'updateSectionSchedule update');
            $upd->bind_param("sssi", $day, $stime, $etime, $sec_id);
        } else {
            $upd = requirePrepared($conn->prepare("UPDATE sections SET schedule_days = ?, time_start = ? WHERE section_id = ?"), $conn, 'updateSectionSchedule update');
            $upd->bind_param("ssi", $day, $stime, $sec_id);
        }
        requireExecuted($upd, 'updateSectionSchedule update');
        $upd->close();
        // Optionally fetch updated section
        $sstmt = requirePrepared($conn->prepare("SELECT * FROM sections WHERE section_id = ? LIMIT 1"), $conn, 'updateSectionSchedule verify');
        $sstmt->bind_param("i", $sec_id);
        requireExecuted($sstmt, 'updateSectionSchedule verify');
        $res = $sstmt->get_result();
        $updated = $res->fetch_assoc();
        $sstmt->close();
        echo json_encode(['success' => true, 'message' => 'Section schedule updated!', 'data' => $updated]);
        exit;
    }
    // ASSIGN ROOM
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assignRoom') {
        $sec_id = (int)($_POST['section_id'] ?? 0);
        $room_no = trim($_POST['room_number'] ?? '');

        if ($sec_id <= 0 || empty($room_no)) {
            echo json_encode(['success' => false, 'message' => 'Fill all fields']);
            exit;
        }

        // Check/create room
        $stmt = requirePrepared($conn->prepare("SELECT room_id FROM rooms WHERE room_number = ?"), $conn, 'assignRoom room lookup');
        $stmt->bind_param("s", $room_no);
        requireExecuted($stmt, 'assignRoom room lookup');
        $result = $stmt->get_result();

        if ($result->num_rows == 0) {
            $build = "Building A";
            $cap = 40;
            $ins = requirePrepared($conn->prepare("INSERT INTO rooms (room_number, building, capacity) VALUES (?, ?, ?)"), $conn, 'assignRoom room insert');
            $ins->bind_param("ssi", $room_no, $build, $cap);
            requireExecuted($ins, 'assignRoom room insert');
            $room_id = $conn->insert_id;
            $ins->close();
        } else {
            $room_id = $result->fetch_assoc()['room_id'];
        }
        $stmt->close();

        $sectionStmt = requirePrepared($conn->prepare("SELECT section_code FROM sections WHERE section_id = ? LIMIT 1"), $conn, 'assignRoom section lookup');
        $sectionStmt->bind_param("i", $sec_id);
        requireExecuted($sectionStmt, 'assignRoom section lookup');
        $sectionResult = $sectionStmt->get_result();
        $sectionRow = $sectionResult ? $sectionResult->fetch_assoc() : null;
        $sectionStmt->close();

        if (!$sectionRow) {
            echo json_encode(['success' => false, 'message' => 'Section not found']);
            exit;
        }

        $displaySectionCode = extractDisplaySectionCode($sectionRow['section_code'] ?? '');

        // Apply the room to every subject row under the same visible section code.
        $upd = requirePrepared($conn->prepare("UPDATE sections SET room_id = ? WHERE section_code = ? OR section_code LIKE CONCAT(?, '@@%')"), $conn, 'assignRoom update');
        $upd->bind_param("iss", $room_id, $displaySectionCode, $displaySectionCode);
        requireExecuted($upd, 'assignRoom update');
        // Fetch updated section to return to client
        $sstmt = requirePrepared($conn->prepare("SELECT s.*, sub.subject_name, sub.subject_code, r.room_number AS room_number, NULL AS faculty_name
                     FROM sections s
                     LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                     LEFT JOIN rooms r ON s.room_id = r.room_id
                     WHERE s.section_id = ? LIMIT 1"), $conn, 'assignRoom verify');
        $sstmt->bind_param("i", $sec_id);
        requireExecuted($sstmt, 'assignRoom verify');
        $sres = $sstmt->get_result();
        $updated = $sres->fetch_assoc();
        $sstmt->close();
        if (!$updated || (string)($updated['room_id'] ?? '') === '') {
            throw new Exception('assignRoom verification failed: room was not persisted');
        }

        echo json_encode(['success' => true, 'message' => 'Room assigned!', 'data' => $updated]);
        exit;
    }

    // ASSIGN TEACHER
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assignTeacher') {
            // UNASSIGN TEACHER (clear instructor assignment for a subject in Teacher Loading)
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'unassignTeacher') {
                $sec_id = (int)($_POST['section_id'] ?? 0);
                $subject_id = isset($_POST['subject_id']) ? (int)$_POST['subject_id'] : 0;
                if ($sec_id <= 0 || $subject_id <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Invalid section or subject.']);
                    exit;
                }
                $upd = $conn->prepare("UPDATE sections SET faculty_id = NULL WHERE section_id = ? AND subject_id = ?");
                $upd->bind_param("ii", $sec_id, $subject_id);
                if (!$upd->execute()) {
                    echo json_encode(['success' => false, 'message' => 'Database error: ' . $upd->error]);
                    $upd->close();
                    exit;
                }
                $upd->close();
                echo json_encode(['success' => true, 'message' => 'Instructor assignment cleared.']);
                exit;
            }
        $sec_id = (int)($_POST['section_id'] ?? 0);
        $teacher = trim($_POST['faculty_name'] ?? '');
        $selected_subject_name = trim($_POST['selected_subject'] ?? '');
        $subject_id_raw = $_POST['subject_id'] ?? '';
        $subject_id = is_numeric($subject_id_raw) ? (int)$subject_id_raw : 0;
        file_put_contents('assignTeacher_debug.log', "Received: section_id=$sec_id, subject_id=$subject_id_raw, selected_subject=$selected_subject_name, faculty_name=$teacher\n", FILE_APPEND);

        // Validate required fields
        if ($sec_id <= 0 || empty($teacher) || ($subject_id <= 0 && $selected_subject_name === '')) {
            echo json_encode(['success' => false, 'message' => 'Fill all fields (section, subject, instructor)']);
            file_put_contents('assignTeacher_debug.log', "Missing required fields\n", FILE_APPEND);
            exit;
        }

        // Discover employees table columns so we can search safely across different schemas
        $cols = [];
        $cres = $conn->query("SHOW COLUMNS FROM employees");
        while ($crow = $cres->fetch_assoc()) $cols[] = $crow['Field'];

        // Determine PK column in employees table (common names)
        $pkCandidates = ['faculty_id','employee_id','id','employee_number'];
        $pkCol = null;
        foreach ($pkCandidates as $c) { if (in_array($c, $cols)) { $pkCol = $c; break; } }

        // Build search query depending on available columns
        $pattern = "%$teacher%";
        if (in_array('first_name', $cols) && in_array('last_name', $cols) && $pkCol) {
            $q = "SELECT $pkCol AS pid, CONCAT_WS(' ', first_name, last_name) AS fullname FROM employees WHERE CONCAT_WS(' ', first_name, last_name) LIKE ? LIMIT 1";
        } elseif (in_array('employee_name', $cols) && $pkCol) {
            $q = "SELECT $pkCol AS pid, employee_name AS fullname FROM employees WHERE employee_name LIKE ? LIMIT 1";
        } elseif (in_array('first_name', $cols) && $pkCol) {
            $q = "SELECT $pkCol AS pid, first_name AS fullname FROM employees WHERE first_name LIKE ? LIMIT 1";
        } else {
            // Fallback: try to find any matching column by name using LIKE on several possible fields
            $likeCols = array_intersect(['first_name','last_name','employee_name','employee_number'], $cols);
            if (count($likeCols) > 0 && $pkCol) {
                $conds = [];
                foreach ($likeCols as $lc) $conds[] = "$lc LIKE ?";
                $q = "SELECT $pkCol AS pid, " . (in_array('first_name',$cols) ? "CONCAT_WS(' ', first_name, last_name)" : (in_array('employee_name',$cols)?'employee_name':'NULL')) . " AS fullname FROM employees WHERE (" . implode(' OR ', $conds) . ") LIMIT 1";
            } else {
                throw new Exception('Employees table schema not compatible');
            }
        }

        $stmt = requirePrepared($conn->prepare($q), $conn, 'assignTeacher employee lookup');

        // Bind parameters depending on number of LIKE columns
        if (isset($likeCols) && count($likeCols) > 0 && strpos($q, ' OR ') !== false) {
            // bind same pattern for each ?
            $types = str_repeat('s', count($likeCols));
            $params = array_fill(0, count($likeCols), $pattern);
            $stmt->bind_param($types, ...$params);
        } else {
            $stmt->bind_param('s', $pattern);
        }

        requireExecuted($stmt, 'assignTeacher employee lookup');
        $res = $stmt->get_result();
        if ($res->num_rows == 0) {
            // Teacher not found - create a new employees row using available columns
            $stmt->close();
            // helper: generate a collision-resistant employee_number when needed
            $hasEmpNum = in_array('employee_number', $cols);
            $generateEmpNum = function() use ($conn) {
                do {
                    $emp = uniqid('EMP');
                    $cst = requirePrepared($conn->prepare("SELECT 1 FROM employees WHERE employee_number = ? LIMIT 1"), $conn, 'assignTeacher employee number lookup');
                    $cst->bind_param('s', $emp);
                    requireExecuted($cst, 'assignTeacher employee number lookup');
                    $cres2 = $cst->get_result();
                    $exists = ($cres2 && $cres2->num_rows > 0);
                    $cst->close();
                } while ($exists);
                return $emp;
            };

            // Determine how to insert based on available columns
            if (in_array('first_name', $cols) && in_array('last_name', $cols)) {
                $parts = preg_split('/\s+/', $teacher, 2);
                $fn = $parts[0] ?? $teacher;
                $ln = $parts[1] ?? '';
                if ($hasEmpNum) {
                    $empnum = $generateEmpNum();
                    $ins = requirePrepared($conn->prepare("INSERT INTO employees (employee_number, first_name, last_name, employee_type, employment_status) VALUES (?, ?, ?, 'Faculty', 'Regular')"), $conn, 'assignTeacher employee insert');
                    $ins->bind_param("sss", $empnum, $fn, $ln);
                } else {
                    $ins = requirePrepared($conn->prepare("INSERT INTO employees (first_name, last_name, employee_type, employment_status) VALUES (?, ?, 'Faculty', 'Regular')"), $conn, 'assignTeacher employee insert');
                    $ins->bind_param("ss", $fn, $ln);
                }
                requireExecuted($ins, 'assignTeacher employee insert');
                $faculty_id = $conn->insert_id;
                $fullname = trim($fn . ' ' . $ln);
                $ins->close();
            } elseif (in_array('employee_name', $cols)) {
                if ($hasEmpNum) {
                    $empnum = $generateEmpNum();
                    $ins = requirePrepared($conn->prepare("INSERT INTO employees (employee_number, employee_name, employee_type, employment_status) VALUES (?, ?, 'Faculty', 'Regular')"), $conn, 'assignTeacher employee insert');
                    $ins->bind_param("ss", $empnum, $teacher);
                } else {
                    $ins = requirePrepared($conn->prepare("INSERT INTO employees (employee_name, employee_type, employment_status) VALUES (?, 'Faculty', 'Regular')"), $conn, 'assignTeacher employee insert');
                    $ins->bind_param("s", $teacher);
                }
                requireExecuted($ins, 'assignTeacher employee insert');
                $faculty_id = $conn->insert_id;
                $fullname = $teacher;
                $ins->close();
            } elseif (in_array('employee_number', $cols)) {
                // minimal insert using employee_number and a generated name
                $empnum = $generateEmpNum();
                $ins = requirePrepared($conn->prepare("INSERT INTO employees (employee_number, first_name, last_name, employee_type, employment_status) VALUES (?, ?, ?, 'Faculty', 'Regular')"), $conn, 'assignTeacher employee insert');
                $parts = preg_split('/\s+/', $teacher, 2);
                $fn = $parts[0] ?? $teacher;
                $ln = $parts[1] ?? '';
                $ins->bind_param("sss", $empnum, $fn, $ln);
                requireExecuted($ins, 'assignTeacher employee insert');
                $faculty_id = $conn->insert_id;
                $fullname = trim($fn . ' ' . $ln);
                $ins->close();
            } else {
                // Last resort: cannot create; return error
                echo json_encode(['success' => false, 'message' => 'Employees schema incompatible - cannot create teacher']);
                exit;
            }
        } else {
            $found = $res->fetch_assoc();
            $faculty_id = $found['pid'];
            $fullname = $found['fullname'] ?? $teacher;
            $stmt->close();
        }

        // Assign teacher to section/subject as a new row
        // Find the section row to copy
        $sectionRow = null;
        $secStmt = $conn->prepare("SELECT s.*, sub.subject_name
                                   FROM sections s
                                   LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                                   WHERE s.section_id = ? LIMIT 1");
        $secStmt->bind_param("i", $sec_id);
        $secStmt->execute();
        $secRes = $secStmt->get_result();
        if ($secRes && $secRes->num_rows > 0) {
            $sectionRow = $secRes->fetch_assoc();
        }
        $secStmt->close();
        if (!$sectionRow) {
            echo json_encode(['success' => false, 'message' => 'Section not found for assignment']);
            exit;
        }
        $assignSubjectId = 0;
        $assignSubjectName = $selected_subject_name;

        if ($assignSubjectName === '' && $subject_id > 0) {
            $subCheck = requirePrepared($conn->prepare("SELECT subject_id, subject_name FROM subjects WHERE subject_id = ? LIMIT 1"), $conn, 'assignTeacher subject lookup');
            $subCheck->bind_param("i", $subject_id);
            requireExecuted($subCheck, 'assignTeacher subject lookup');
            $subRes = $subCheck->get_result();
            if (!$subRes || $subRes->num_rows == 0) {
                $subCheck->close();
                echo json_encode(['success' => false, 'message' => 'Invalid subject selected.']);
                file_put_contents('assignTeacher_debug.log', "Invalid subject_id: $subject_id\n", FILE_APPEND);
                exit;
            }
            $subjectRow = $subRes->fetch_assoc();
            $assignSubjectId = (int)$subjectRow['subject_id'];
            $assignSubjectName = trim((string)($subjectRow['subject_name'] ?? ''));
            $subCheck->close();
        }

        if ($assignSubjectName !== '') {
            $exactSubjectLookup = requirePrepared($conn->prepare("SELECT subject_id, subject_name FROM subjects WHERE subject_name = ? ORDER BY subject_id ASC LIMIT 1"), $conn, 'assignTeacher exact subject lookup');
            $exactSubjectLookup->bind_param("s", $assignSubjectName);
            requireExecuted($exactSubjectLookup, 'assignTeacher exact subject lookup');
            $exactSubjectRes = $exactSubjectLookup->get_result();
            if ($exactSubjectRes && $exactSubjectRes->num_rows > 0) {
                $exactSubjectRow = $exactSubjectRes->fetch_assoc();
                $assignSubjectId = (int)$exactSubjectRow['subject_id'];
                $assignSubjectName = trim((string)($exactSubjectRow['subject_name'] ?? $assignSubjectName));
            }
            $exactSubjectLookup->close();
        }

        if ($assignSubjectId <= 0 && $assignSubjectName !== '') {
            $subjectType = '';
            if (!empty($sectionRow['subject_id'])) {
                $typeStmt = requirePrepared($conn->prepare("SELECT subject_type FROM subjects WHERE subject_id = ? LIMIT 1"), $conn, 'assignTeacher subject type lookup');
                $sourceSubjectId = (int)$sectionRow['subject_id'];
                $typeStmt->bind_param("i", $sourceSubjectId);
                requireExecuted($typeStmt, 'assignTeacher subject type lookup');
                $typeRes = $typeStmt->get_result();
                if ($typeRes && $typeRes->num_rows > 0) {
                    $subjectType = trim((string)($typeRes->fetch_assoc()['subject_type'] ?? ''));
                }
                $typeStmt->close();
            }

            $generatedCode = strtoupper(substr(preg_replace('/[^A-Z0-9]/', '', $assignSubjectName), 0, 12));
            if ($generatedCode === '') $generatedCode = 'SUBJ';
            $generatedCode = substr($generatedCode . date('His') . rand(10, 99), 0, 20);

            $createSubject = requirePrepared($conn->prepare("INSERT INTO subjects (subject_code, subject_name, subject_type, units) VALUES (?, ?, ?, 3)"), $conn, 'assignTeacher subject insert');
            $createSubject->bind_param("sss", $generatedCode, $assignSubjectName, $subjectType);
            requireExecuted($createSubject, 'assignTeacher subject insert');
            $assignSubjectId = (int)$conn->insert_id;
            $createSubject->close();
        }

        if ($assignSubjectId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid subject selected.']);
            file_put_contents('assignTeacher_debug.log', "Could not resolve exact subject for assignment\n", FILE_APPEND);
            exit;
        }
        $displaySectionCode = extractDisplaySectionCode($sectionRow['section_code'] ?? '');
        $storedSectionCodeForAssignment = $displaySectionCode . '@@' . $assignSubjectId;
        $displaySectionCodeSql = $conn->real_escape_string($displaySectionCode);
        $storedSectionCodeSql = $conn->real_escape_string($storedSectionCodeForAssignment);
        $scheduleDaysSql = $conn->real_escape_string((string)($sectionRow['schedule_days'] ?? ''));
        $timeStartSql = $conn->real_escape_string((string)($sectionRow['time_start'] ?? ''));
        $timeEndSql = $conn->real_escape_string((string)($sectionRow['time_end'] ?? ''));
        $periodIdInt = isset($sectionRow['period_id']) ? (int)$sectionRow['period_id'] : 0;
        $roomIdSql = isset($sectionRow['room_id']) && $sectionRow['room_id'] !== null ? (int)$sectionRow['room_id'] : 'NULL';
        $maxSlotsInt = isset($sectionRow['max_slots']) ? (int)$sectionRow['max_slots'] : 50;
        $enrolledCountInt = isset($sectionRow['enrolled_count']) ? (int)$sectionRow['enrolled_count'] : 0;
        $secIdInt = (int)$sec_id;
        $facultyIdInt = (int)$faculty_id;
        $assignSubjectIdInt = (int)$assignSubjectId;

        $conflictRes = $conn->query("SELECT section_id, subject_id
                                     FROM sections
                                     WHERE (section_code = '{$displaySectionCodeSql}' OR section_code LIKE '{$displaySectionCodeSql}@@%')
                                       AND faculty_id = {$facultyIdInt}
                                       AND subject_id <> {$assignSubjectIdInt}
                                     LIMIT 1");
        if (!$conflictRes) {
            throw new Exception('assignTeacher duplicate teacher check query failed: ' . $conn->error);
        }
        if ($conflictRes && $conflictRes->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Teacher conflict: this teacher is already assigned in this section.']);
            exit;
        }
        $updateBySubjectSql = "UPDATE sections
                               SET faculty_id = {$facultyIdInt}
                               WHERE (section_code = '{$displaySectionCodeSql}' OR section_code LIKE '{$displaySectionCodeSql}@@%')
                                 AND subject_id = {$assignSubjectIdInt}
                               LIMIT 1";
        try {
            $updateBySubjectResult = $conn->query($updateBySubjectSql);
        } catch (Throwable $queryError) {
            echo json_encode(['success' => false, 'message' => 'Error: ' . $queryError->getMessage()]);
            exit;
        }
        if (!$updateBySubjectResult) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
            exit;
        }

        $existingAssignmentCheck = $conn->query("SELECT section_id FROM sections WHERE (section_code = '{$displaySectionCodeSql}' OR section_code LIKE '{$displaySectionCodeSql}@@%') AND subject_id = {$assignSubjectIdInt} LIMIT 1");
        if (!$existingAssignmentCheck) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
            exit;
        }
        $existingAssignmentRow = $existingAssignmentCheck->fetch_assoc();

        if ($existingAssignmentRow) {
            $newSectionId = (int)$existingAssignmentRow['section_id'];
        } else {
            $insertSql = "INSERT INTO sections (section_code, subject_id, period_id, faculty_id, room_id, max_slots, enrolled_count, schedule_days, time_start, time_end)
                          VALUES ('{$storedSectionCodeSql}', {$assignSubjectIdInt}, {$periodIdInt}, {$facultyIdInt}, {$roomIdSql}, {$maxSlotsInt}, {$enrolledCountInt}, '{$scheduleDaysSql}', '{$timeStartSql}', '{$timeEndSql}')";
            try {
                $insertResult = $conn->query($insertSql);
            } catch (Throwable $queryError) {
                echo json_encode(['success' => false, 'message' => 'Error: ' . $queryError->getMessage()]);
                exit;
            }
            if (!$insertResult) {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
                exit;
            }
            $newSectionId = $conn->insert_id;
        }

        echo json_encode([
            'success' => true,
            'message' => 'Saved successfully.',
            'data' => [
                'section_id' => (int)$newSectionId,
                'section_code' => $displaySectionCode,
                'subject_id' => (int)$assignSubjectId,
                'subject_name' => $assignSubjectName,
                'faculty_id' => (int)$faculty_id,
                'faculty_name' => $fullname,
                'schedule_days' => $sectionRow['schedule_days'] ?? '',
                'time_start' => $sectionRow['time_start'] ?? '',
                'time_end' => $sectionRow['time_end'] ?? ''
            ]
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Invalid action']);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>
