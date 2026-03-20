<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

try {
    $cfg = require __DIR__ . '/db_config.php';
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
    if ($conn->connect_error) throw new Exception('DB: ' . $conn->connect_error);
    $conn->set_charset("utf8mb4");

    function extract_display_section_code($value) {
        $raw = trim((string)$value);
        if ($raw === '') return '';
        $parts = explode('@@', $raw, 2);
        return trim((string)($parts[0] ?? ''));
    }

    function require_prepared($stmt, $conn, $context) {
        if (!$stmt) {
            throw new Exception($context . ' prepare failed: ' . $conn->error);
        }
        return $stmt;
    }

    function require_executed($stmt, $context) {
        if (!$stmt->execute()) {
            throw new Exception($context . ' execute failed: ' . $stmt->error);
        }
    }

    // GET SECTIONS
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getSections') {
        $query = "SELECT s.*, sub.subject_name, sub.subject_code, sub.subject_type, r.room_number AS room_number FROM sections s LEFT JOIN subjects sub ON s.subject_id = sub.subject_id LEFT JOIN rooms r ON s.room_id = r.room_id ORDER BY s.section_id DESC";
        $result = $conn->query($query);
        $sections = [];
        while ($row = $result->fetch_assoc()) {
            $row['stored_section_code'] = $row['section_code'];
            $row['section_code'] = extract_display_section_code($row['section_code'] ?? '');
            $row['max_slots'] = isset($row['max_slots']) ? max(50, (int)$row['max_slots']) : 50;
            $sections[] = $row;
        }
        echo json_encode(['success' => true, 'data' => $sections]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'getSectionCapacityMonitor') {
        $query = "SELECT
                    SUBSTRING_INDEX(s.section_code, '@@', 1) AS display_section_code,
                    s.period_id,
                    MIN(s.section_id) AS section_id,
                    MAX(s.max_slots) AS max_slots,
                    ep.school_year,
                    CASE
                        WHEN ep.semester = '1st Semester' THEN '1st Sem'
                        WHEN ep.semester = '2nd Semester' THEN '2nd Sem'
                        ELSE ep.semester
                    END AS category_label,
                    COUNT(DISTINCT e.student_id) AS enrolled_count
                  FROM sections s
                  LEFT JOIN enrollment_periods ep ON s.period_id = ep.period_id
                  LEFT JOIN enrollment_subjects es ON es.section_id = s.section_id
                  LEFT JOIN enrollments e ON e.enrollment_id = es.enrollment_id
                  GROUP BY SUBSTRING_INDEX(s.section_code, '@@', 1), s.period_id, ep.school_year, ep.semester
                  ORDER BY MIN(s.section_id) DESC";
        $result = $conn->query($query);
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $sectionCode = extract_display_section_code($row['display_section_code'] ?? '');
            $parts = preg_split('/\s+/', $sectionCode);
            $course = $parts[0] ?? '';
            $maxSlots = max(50, (int)($row['max_slots'] ?? 0));
            $enrolledCount = min((int)($row['enrolled_count'] ?? 0), $maxSlots);
            $availableSlots = max($maxSlots - $enrolledCount, 0);

            $rows[] = [
                'section_id' => (int)$row['section_id'],
                'course' => $course,
                'section_code' => $sectionCode,
                'category' => $row['category_label'] ?? '',
                'school_year' => $row['school_year'] ?? '',
                'max_slots' => $maxSlots,
                'enrolled_count' => $enrolledCount,
                'available_slots' => $availableSlots,
                'status' => $availableSlots > 0 ? 'Active' : 'Full'
            ];
        }
        echo json_encode(['success' => true, 'data' => $rows]);
        exit;
    }

    // SAVE SECTION
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'saveSection') {
        $sec_name = trim($_POST['sec_name'] ?? '');
        $sec_sub = trim($_POST['sec_sub'] ?? '');
        $sec_cat = trim($_POST['sec_cat'] ?? '');
        $sec_year = trim($_POST['sec_year'] ?? '');
        $sec_syear = trim($_POST['sec_syear'] ?? '');

        if (empty($sec_name) || empty($sec_cat) || empty($sec_syear)) {
            echo json_encode(['success' => false, 'message' => 'Section, category, and school year are required']);
            exit;
        }

        // Split subjects by ' | ' to handle multiple subjects
        $subjects = array_map('trim', explode(' | ', $sec_sub));
        $subjects = array_filter($subjects); // Remove empty entries

        if (empty($subjects)) {
            echo json_encode(['success' => false, 'message' => 'At least one subject is required']);
            exit;
        }

        $semesterMap = [
            '1st Sem' => '1st Semester',
            '2nd Sem' => '2nd Semester',
            'Summer' => 'Summer'
        ];
        $semester = $semesterMap[$sec_cat] ?? $sec_cat;

        // Check/create period for the selected category + school year
        $pstmt = require_prepared($conn->prepare("SELECT period_id FROM enrollment_periods WHERE school_year = ? AND semester = ? ORDER BY period_id DESC LIMIT 1"), $conn, 'saveSection period lookup');
        $pstmt->bind_param("ss", $sec_syear, $semester);
        require_executed($pstmt, 'saveSection period lookup');
        $presult = $pstmt->get_result();
        if ($presult->num_rows == 0) {
            $sdate = date('Y-m-d');
            $edate = date('Y-m-d', strtotime('+6 months'));
            $pins = require_prepared($conn->prepare("INSERT INTO enrollment_periods (school_year, semester, start_date, end_date, is_active) VALUES (?, ?, ?, ?, TRUE)"), $conn, 'saveSection period insert');
            $pins->bind_param("ssss", $sec_syear, $semester, $sdate, $edate);
            require_executed($pins, 'saveSection period insert');
            $period_id = $conn->insert_id;
            $pins->close();
        } else {
            $period_id = $presult->fetch_assoc()['period_id'];
        }
        $pstmt->close();

        $conn->begin_transaction();
        try {
            $existingStmt = require_prepared($conn->prepare("SELECT s.section_id,
                                                   s.section_code,
                                                   s.subject_id,
                                                   sub.subject_name
                                            FROM sections s
                                            LEFT JOIN subjects sub ON s.subject_id = sub.subject_id
                                            WHERE (s.section_code = ? OR s.section_code LIKE CONCAT(?, '@@%'))
                                              AND s.period_id = ?
                                            ORDER BY CASE WHEN s.section_code = ? THEN 0 ELSE 1 END, s.section_id ASC"), $conn, 'saveSection existing lookup');
            $existingStmt->bind_param("ssis", $sec_name, $sec_name, $period_id, $sec_name);
            require_executed($existingStmt, 'saveSection existing lookup');
            $existingResult = $existingStmt->get_result();

            $existingRows = [];
            while ($row = $existingResult->fetch_assoc()) {
                $existingRows[] = $row;
            }
            $existingStmt->close();

            $canonicalRow = $existingRows[0] ?? null;
            $existingSubjects = [];
            $existingLookup = [];

            foreach ($existingRows as $row) {
                $rowSubjects = array_values(array_filter(array_map('trim', explode(' | ', (string)($row['subject_name'] ?? '')))));
                foreach ($rowSubjects as $rowSubject) {
                    $key = strtoupper($rowSubject);
                    if (!isset($existingLookup[$key])) {
                        $existingLookup[$key] = true;
                        $existingSubjects[] = $rowSubject;
                    }
                }
            }

            $newSubjects = [];
            foreach ($subjects as $subj) {
                $key = strtoupper($subj);
                if (isset($existingLookup[$key])) {
                    continue;
                }
                $existingLookup[$key] = true;
                $newSubjects[] = $subj;
            }

            if ($canonicalRow && empty($newSubjects)) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Duplicate section detected for the same subject, category, and school year.']);
                exit;
            }

            if ($canonicalRow) {
                if (strpos((string)$canonicalRow['section_code'], '@@') !== false) {
                    $normalizeSectionStmt = require_prepared($conn->prepare("UPDATE sections SET section_code = ? WHERE section_id = ?"), $conn, 'saveSection normalize section');
                    $sectionId = (int)$canonicalRow['section_id'];
                    $normalizeSectionStmt->bind_param("si", $sec_name, $sectionId);
                    require_executed($normalizeSectionStmt, 'saveSection normalize section');
                    $normalizeSectionStmt->close();
                    $canonicalRow['section_code'] = $sec_name;
                }

                $mergedSubjects = array_values(array_filter(array_merge($existingSubjects, $newSubjects)));
                $mergedSubjectName = implode(' | ', $mergedSubjects);
                $currentSubjectId = (int)$canonicalRow['subject_id'];

                $usageStmt = require_prepared($conn->prepare("SELECT COUNT(*) AS section_count FROM sections WHERE subject_id = ?"), $conn, 'saveSection subject usage');
                $usageStmt->bind_param("i", $currentSubjectId);
                require_executed($usageStmt, 'saveSection subject usage');
                $usageResult = $usageStmt->get_result();
                $usageCount = $usageResult ? (int)$usageResult->fetch_assoc()['section_count'] : 0;
                $usageStmt->close();

                if ($usageCount > 1) {
                    $newCode = strtoupper(substr(preg_replace('/[^A-Z0-9]/', '', $sec_name), 0, 6));
                    if ($newCode === '') $newCode = 'SUBJ';
                    $newCode = substr($newCode . date('His') . rand(10, 99), 0, 20);
                    $newSubjectStmt = require_prepared($conn->prepare("INSERT INTO subjects (subject_code, subject_name, subject_type, units) VALUES (?, ?, ?, 3)"), $conn, 'saveSection subject insert');
                    $newSubjectStmt->bind_param("sss", $newCode, $mergedSubjectName, $sec_cat);
                    require_executed($newSubjectStmt, 'saveSection subject insert');
                    $newSubjectId = $conn->insert_id;
                    $newSubjectStmt->close();

                    $updateSectionStmt = require_prepared($conn->prepare("UPDATE sections SET subject_id = ?, section_code = ? WHERE section_id = ?"), $conn, 'saveSection update section subject');
                    $sectionId = (int)$canonicalRow['section_id'];
                    $updateSectionStmt->bind_param("isi", $newSubjectId, $sec_name, $sectionId);
                    require_executed($updateSectionStmt, 'saveSection update section subject');
                    $updateSectionStmt->close();
                } else {
                    $updateSubjectStmt = require_prepared($conn->prepare("UPDATE subjects SET subject_name = ?, subject_type = ? WHERE subject_id = ?"), $conn, 'saveSection update subject');
                    $updateSubjectStmt->bind_param("ssi", $mergedSubjectName, $sec_cat, $currentSubjectId);
                    require_executed($updateSubjectStmt, 'saveSection update subject');
                    $updateSubjectStmt->close();

                    if ((string)$canonicalRow['section_code'] !== $sec_name) {
                        $normalizeSectionStmt = require_prepared($conn->prepare("UPDATE sections SET section_code = ? WHERE section_id = ?"), $conn, 'saveSection normalize canonical section');
                        $sectionId = (int)$canonicalRow['section_id'];
                        $normalizeSectionStmt->bind_param("si", $sec_name, $sectionId);
                        require_executed($normalizeSectionStmt, 'saveSection normalize canonical section');
                        $normalizeSectionStmt->close();
                    }
                }

                $conn->commit();
                echo json_encode(['success' => true, 'message' => count($newSubjects) . ' subject(s) saved!']);
                exit;
            }

            $created = 0;
            foreach ($subjects as $subjectName) {
                // Check if subject exists
                $stmt = require_prepared($conn->prepare("SELECT subject_id FROM subjects WHERE subject_name = ? LIMIT 1"), $conn, 'saveSection subject lookup');
                $stmt->bind_param("s", $subjectName);
                require_executed($stmt, 'saveSection subject lookup');
                $result = $stmt->get_result();
                if ($result && $result->num_rows > 0) {
                    $subject_id = (int)$result->fetch_assoc()['subject_id'];
                } else {
                    $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/', '', $sec_name), 0, 6));
                    if ($code === '') $code = 'SUBJ';
                    $code = substr($code . date('His') . rand(10, 99), 0, 20);
                    $insSubject = require_prepared($conn->prepare("INSERT INTO subjects (subject_code, subject_name, subject_type, units) VALUES (?, ?, ?, 3)"), $conn, 'saveSection subject insert');
                    $insSubject->bind_param("sss", $code, $subjectName, $sec_cat);
                    require_executed($insSubject, 'saveSection subject insert');
                    $subject_id = $conn->insert_id;
                    $insSubject->close();
                }
                $stmt->close();

                $ins = require_prepared($conn->prepare("INSERT INTO sections (section_code, subject_id, period_id, max_slots) VALUES (?, ?, ?, 50)"), $conn, 'saveSection section insert');
                $ins->bind_param("sii", $sec_name, $subject_id, $period_id);
                require_executed($ins, 'saveSection section insert');
                $created += $ins->affected_rows > 0 ? 1 : 0;
                $ins->close();
                            // Only log new section creation after Audit Trail is enabled
                            // (No backfill, no old records, only log from now on)
                            if (isset($_POST['audit_trail_enabled']) && $_POST['audit_trail_enabled'] === '1') {
                                require_once('db_local.php');
                                $auditUser = 'Admin'; // Replace with session user if available
                                $auditAction = 'Create Section';
                                $auditModule = 'Section Creation';
                                $auditDetails = 'Created section ' . $sec_name . '.';
                                $auditStmt = $local_db->prepare("INSERT INTO audit_trail (user, action, module, details) VALUES (?, ?, ?, ?)");
                                $auditStmt->bind_param("ssss", $auditUser, $auditAction, $auditModule, $auditDetails);
                                $auditStmt->execute();
                                $auditStmt->close();
                            }
            }

            if ($created <= 0) {
                throw new Exception('Insert failed: ' . $conn->error);
            }

            $conn->commit();
            echo json_encode(['success' => true, 'message' => $created . ' section(s) saved!']);
        } catch (Exception $inner) {
            $conn->rollback();
            throw $inner;
        }
        exit;
    }

    // DELETE SECTION (will first remove related schedules and enrollment subjects)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'deleteSection') {
        $sec_id = (int)($_POST['section_id'] ?? 0);
        if ($sec_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid section ID']);
            exit;
        }

        // Remove related schedule entries first to avoid foreign key constraint errors
        $delSchedules = $conn->prepare("DELETE FROM schedules WHERE section_id = ?");
        $delSchedules->bind_param('i', $sec_id);
        $delSchedules->execute();
        $delSchedules->close();

        // Also remove any enrollment_subjects tied to this section (if present)
        $delEnroll = $conn->prepare("DELETE FROM enrollment_subjects WHERE section_id = ?");
        $delEnroll->bind_param('i', $sec_id);
        $delEnroll->execute();
        $delEnroll->close();

        // Now delete the section
        $delSec = $conn->prepare("DELETE FROM sections WHERE section_id = ?");
        $delSec->bind_param('i', $sec_id);
        $delSec->execute();
        $affected = $delSec->affected_rows;
        $delSec->close();

        if ($affected > 0) {
            echo json_encode(['success' => true, 'message' => 'Section deleted']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Section not found or could not be deleted']);
        }
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Invalid action']);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>
