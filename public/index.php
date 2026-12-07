<?php
session_start();
require_once '../config/db.php';

if (!isset($_SESSION['staff_id'])) {
    header("Location: login.php");
    exit;
}

$currentStaffId = (int)$_SESSION['staff_id'];
$userRole = $_SESSION['role'] ?? 'Teacher';
$isCoverSupervisor = ($userRole === 'Cover Supervisor');
$isTeacher = ($userRole === 'Teacher');
$isSLT = ($userRole === 'SLT Member');

$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$todayName = date('l');
$activeDay = in_array($todayName, $validDays, true) ? $todayName : 'Monday';

// Ensure schema columns exist for cover status tracking, supply payment & personal timetable tokens
$schemaUpdates = [
    "ALTER TABLE Allocation ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'Assigned'",
    "ALTER TABLE Allocation ADD COLUMN acknowledged_at DATETIME NULL DEFAULT NULL",
    "ALTER TABLE Allocation ADD COLUMN completed_at DATETIME NULL DEFAULT NULL",
    "ALTER TABLE Staff ADD COLUMN calendar_token VARCHAR(64) NULL DEFAULT NULL UNIQUE",
    "ALTER TABLE Absences ADD COLUMN payment DECIMAL(10,2) NOT NULL DEFAULT 0.00"
];
foreach ($schemaUpdates as $ddl) {
    try {
        $pdo->exec($ddl);
        if (str_contains($ddl, 'ADD COLUMN payment')) {
            $pdo->exec("UPDATE Absences SET payment = 78.24 WHERE payment = 0");
        }
    } catch (PDOException $e) {
        // Column already exists
    }
}

// Ensure every active staff member has a personal timetable access token & notify teachers when generated
$missingTokens = $pdo->query("
    SELECT staff_id, role
    FROM Staff
    WHERE calendar_token IS NULL OR calendar_token = ''
")->fetchAll();

if (!empty($missingTokens)) {
    $genTokenStmt = $pdo->prepare("UPDATE Staff SET calendar_token = ? WHERE staff_id = ?");
    $tokenNotifStmt = $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)");
    foreach ($missingTokens as $mRow) {
        $sid = (int)$mRow['staff_id'];
        $genTokenStmt->execute([bin2hex(random_bytes(16)), $sid]);
        if (($mRow['role'] ?? '') === 'Teacher') {
            $tokenNotifStmt->execute([
                $sid,
                "New personal timetable access link generated — copy it from your Home dashboard for quick mobile access."
            ]);
        }
    }
}

$successMsg = '';
$errorMsg = '';

// =========================================================================
// POST HANDLERS
// =========================================================================

// A. Teacher Regenerate Personal Access Link
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['regenerate_token'])) {
    if (!$isTeacher) {
        $errorMsg = "Only teachers can regenerate a personal timetable access link.";
    } else {
        $newToken = bin2hex(random_bytes(16));
        $updToken = $pdo->prepare("UPDATE Staff SET calendar_token = ? WHERE staff_id = ?");
        $updToken->execute([$newToken, $currentStaffId]);

        $notifInsert = $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)");
        $notifInsert->execute([
            $currentStaffId,
            "New personal timetable access link generated — copy it from your Home dashboard for quick mobile access."
        ]);

        $successMsg = "A new personal timetable access link has been generated and added to your notifications.";
    }
}

// B. Teacher Cover Acknowledgement & Completion Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cover_action'], $_POST['allocation_id'])) {
    if (!$isTeacher) {
        $errorMsg = "Only the assigned teacher can update cover status.";
    } else {
        $allocationId = (int)$_POST['allocation_id'];
        $action = $_POST['cover_action'];

        $allocCheck = $pdo->prepare("
            SELECT 
                al.allocation_id,
                al.status,
                t.period,
                t.subject,
                t.Room,
                COALESCE(t.year_group, 'Y9') AS year_group
            FROM Allocation al
            INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
            WHERE al.allocation_id = ? AND al.staff_id = ?
            LIMIT 1
        ");
        $allocCheck->execute([$allocationId, $currentStaffId]);
        $allocRow = $allocCheck->fetch();

        if (!$allocRow) {
            $errorMsg = "Cover allocation not found for your account.";
        } else {
            $teacherDisplay = trim($_SESSION['user_name'] ?? 'Teacher');
            $lessonSummary = "P" . (int)$allocRow['period'] . " " . $allocRow['subject'] . " (" . $allocRow['year_group'] . ") in " . $allocRow['Room'];

            $supervisors = $pdo->query("SELECT staff_id FROM Staff WHERE role = 'Cover Supervisor' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
            $notifInsert = $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)");

            if ($action === 'acknowledge' && $allocRow['status'] === 'Assigned') {
                $upd = $pdo->prepare("
                    UPDATE Allocation
                    SET status = 'Acknowledged', acknowledged_at = NOW()
                    WHERE allocation_id = ? AND staff_id = ?
                ");
                $upd->execute([$allocationId, $currentStaffId]);

                $msg = $teacherDisplay . " acknowledged cover for " . $lessonSummary . ".";
                foreach ($supervisors as $supId) {
                    $notifInsert->execute([(int)$supId, $msg]);
                }
                $successMsg = "Cover acknowledged for " . $lessonSummary . ". Cover Supervisor notified.";
            } elseif ($action === 'complete' && in_array($allocRow['status'], ['Assigned', 'Acknowledged'], true)) {
                $upd = $pdo->prepare("
                    UPDATE Allocation
                    SET status = 'Completed',
                        acknowledged_at = COALESCE(acknowledged_at, NOW()),
                        completed_at = NOW()
                    WHERE allocation_id = ? AND staff_id = ?
                ");
                $upd->execute([$allocationId, $currentStaffId]);

                $msg = $teacherDisplay . " marked cover as completed for " . $lessonSummary . ".";
                foreach ($supervisors as $supId) {
                    $notifInsert->execute([(int)$supId, $msg]);
                }
                $successMsg = "Cover marked as completed for " . $lessonSummary . ". Cover Supervisor notified.";
            }
        }
    }
}

// C. Log Staff Absence POST Request (Cover Supervisor Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_absence_submit'])) {
    if (!$isCoverSupervisor) {
        $errorMsg = "Only a Cover Supervisor can log staff absences.";
    } else {
        $absentStaffId = (int)($_POST['absent_staff_id'] ?? 0);
        $absenceDate = trim($_POST['absence_date'] ?? '');
        $absenceReason = trim($_POST['absence_reason'] ?? '');
        $supplyPayment = max(0, (float)($_POST['supply_payment'] ?? 0));

        if ($absentStaffId <= 0 || $absenceDate === '') {
            $errorMsg = "Please select a staff member and a valid absence date.";
        } else {
            $dupStmt = $pdo->prepare("SELECT absence_id FROM Absences WHERE staff_id = ? AND date = ?");
            $dupStmt->execute([$absentStaffId, $absenceDate]);

            if ($dupStmt->fetch()) {
                $errorMsg = "This staff member is already logged as absent on that date.";
            } else {
                $insertAbsence = $pdo->prepare("INSERT INTO Absences (staff_id, date, reason, payment) VALUES (?, ?, ?, ?)");
                if ($insertAbsence->execute([$absentStaffId, $absenceDate, $absenceReason !== '' ? $absenceReason : 'Unplanned Absence', $supplyPayment])) {
                    $staffNameStmt = $pdo->prepare("SELECT first_Name, last_name FROM Staff WHERE staff_id = ?");
                    $staffNameStmt->execute([$absentStaffId]);
                    $staffRow = $staffNameStmt->fetch();

                    $absenceDayName = date('l', strtotime($absenceDate));
                    if (!in_array($absenceDayName, $validDays, true)) {
                        $absenceDayName = 'Monday';
                    }

                    $lessonCountStmt = $pdo->prepare("SELECT COUNT(*) FROM Timetable WHERE staff_id = ? AND day_of_week = ?");
                    $lessonCountStmt->execute([$absentStaffId, $absenceDayName]);
                    $affectedLessons = (int)$lessonCountStmt->fetchColumn();

                    $fullName = $staffRow ? trim($staffRow['first_Name'] . ' ' . $staffRow['last_name']) : 'Staff member';
                    $successMsg = "Absence logged for " . $fullName . " (" . $absenceDate . ") — " . $affectedLessons . " lesson(s) queued for cover.";
                } else {
                    $errorMsg = "Failed to log absence. Please try again.";
                }
            }
        }
    }
}

// =========================================================================
// COMMON DATA: NOTIFICATIONS
// =========================================================================
$notifStmt = $pdo->prepare("
    SELECT notification_id, message, is_read, created_at
    FROM Notification
    WHERE staff_id = ?
    ORDER BY created_at DESC, notification_id DESC
");
$notifStmt->execute([$currentStaffId]);
$notifications = $notifStmt->fetchAll();

$unreadCount = 0;
foreach ($notifications as $notif) {
    if ((int)$notif['is_read'] === 0) {
        $unreadCount++;
    }
}

// =========================================================================
// ROLE-SPECIFIC QUERIES
// =========================================================================
if ($isSLT) {
    $sltStream = strtolower(trim($_GET['stream'] ?? 'weekly'));
    if (!in_array($sltStream, ['weekly', 'monthly', 'termly'], true)) {
        $sltStream = 'weekly';
    }
    $sltDays = $sltStream === 'monthly' ? 30 : ($sltStream === 'termly' ? 90 : 7);
    $sltPeriodText = $sltStream === 'monthly' ? 'this month' : ($sltStream === 'termly' ? 'this term' : 'this week');

    $sltAbsStmt = $pdo->prepare("
        SELECT 
            COUNT(DISTINCT staff_id) AS absent_staff_count,
            COALESCE(SUM(payment), 0) AS total_supply_spend
        FROM Absences
        WHERE date >= DATE_SUB(CURRENT_DATE, INTERVAL ? DAY)
    ");
    $sltAbsStmt->execute([$sltDays]);
    $sltAbsData = $sltAbsStmt->fetch() ?: ['absent_staff_count' => 0, 'total_supply_spend' => 0];
    $sltAbsentCount = (int)$sltAbsData['absent_staff_count'];
    $sltSupplySpend = (float)$sltAbsData['total_supply_spend'];

    $sltAllocStmt = $pdo->prepare("
        SELECT 
            al.allocation_id,
            al.date,
            al.status,
            t.period,
            t.subject,
            t.Room,
            COALESCE(t.year_group, 'Y10') AS year_group,
            cs.first_Name AS cover_first,
            cs.last_name AS cover_last,
            cs.subject AS cover_dept
        FROM Allocation al
        INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
        INNER JOIN Staff cs ON al.staff_id = cs.staff_id
        WHERE al.date >= DATE_SUB(CURRENT_DATE, INTERVAL ? DAY)
        ORDER BY al.date DESC, t.period ASC
    ");
    $sltAllocStmt->execute([$sltDays]);
    $sltAllocations = $sltAllocStmt->fetchAll();

    $sltAssigned = 0;
    $sltAck = 0;
    $sltComp = 0;
    $sltDeptMap = [];
    $sltDateMap = [];

    foreach ($sltAllocations as $sa) {
        $st = $sa['status'] ?? 'Assigned';
        if ($st === 'Completed') {
            $sltComp++;
        } elseif ($st === 'Acknowledged') {
            $sltAck++;
        } else {
            $sltAssigned++;
        }
        $dept = $sa['cover_dept'] ?: 'General';
        $sltDeptMap[$dept] = ($sltDeptMap[$dept] ?? 0) + 1;

        $dLbl = date('d M', strtotime($sa['date']));
        $sltDateMap[$dLbl] = ($sltDateMap[$dLbl] ?? 0) + 1;
    }

    // Build Pie SVG slices for Cover Equity Graphs
    $hivemindPalette = ['#2F444C', '#FF8C00', '#1C98ED', '#457A00', '#E31919', '#000000'];
    $pieSlices = [];
    $totalDeptCount = array_sum($sltDeptMap);

    if ($totalDeptCount > 0) {
        $cumAngle = -90.0;
        $colorIdx = 0;
        foreach ($sltDeptMap as $dName => $dCount) {
            $fraction = $dCount / $totalDeptCount;
            $sweep = $fraction * 360.0;
            $startRad = deg2rad($cumAngle);
            $endRad = deg2rad($cumAngle + $sweep);
            $cx = 50;
            $cy = 50;
            $r = 42;
            $x1 = $cx + $r * cos($startRad);
            $y1 = $cy + $r * sin($startRad);
            $x2 = $cx + $r * cos($endRad);
            $y2 = $cy + $r * sin($endRad);
            $largeArc = $sweep > 180 ? 1 : 0;
            $hex = $hivemindPalette[$colorIdx % count($hivemindPalette)];

            $pieSlices[] = [
                'label' => $dName,
                'count' => $dCount,
                'pct' => round($fraction * 100),
                'color' => $hex,
                'is_full' => ($sweep >= 359.9),
                'd' => sprintf("M %.2f %.2f L %.2f %.2f A %.2f %.2f 0 %d 1 %.2f %.2f Z", $cx, $cy, $x1, $y1, $r, $r, $largeArc, $x2, $y2)
            ];
            $cumAngle += $sweep;
            $colorIdx++;
        }
    }

    // Build Line SVG points for Recurring Teacher Use
    $sltDateMap = array_reverse($sltDateMap, true);
    if (empty($sltDateMap)) {
        $sltDateMap = [
            date('d M', strtotime('-3 days')) => 0,
            date('d M', strtotime('-2 days')) => 0,
            date('d M', strtotime('-1 day')) => 0,
            date('d M') => 0
        ];
    } elseif (count($sltDateMap) === 1) {
        $onlyKey = array_key_first($sltDateMap);
        $onlyVal = $sltDateMap[$onlyKey];
        $sltDateMap = [
            date('d M', strtotime('-1 day')) => 0,
            $onlyKey => $onlyVal
        ];
    }

    $trendLabels = array_keys($sltDateMap);
    $trendValues = array_values($sltDateMap);
    $maxTrendVal = max(max($trendValues), 4);

} elseif ($isTeacher) {
    $meStmt = $pdo->prepare("SELECT hours, subject, calendar_token FROM Staff WHERE staff_id = ? LIMIT 1");
    $meStmt->execute([$currentStaffId]);
    $meInfo = $meStmt->fetch() ?: ['hours' => 0, 'subject' => '', 'calendar_token' => ''];

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $personalTimetableUrl = $scheme . '://' . $host . $baseDir . '/personal_timetable.php?token=' . urlencode($meInfo['calendar_token']);

    $myLessonsStmt = $pdo->prepare("
        SELECT timetable_id, period, Room, subject, year_group, class_code
        FROM Timetable
        WHERE staff_id = ? AND day_of_week = ?
        ORDER BY period ASC
    ");
    $myLessonsStmt->execute([$currentStaffId, $activeDay]);
    $myRegularLessons = $myLessonsStmt->fetchAll();

    $myCoverStmt = $pdo->prepare("
        SELECT 
            al.allocation_id,
            al.status,
            t.period,
            t.Room,
            t.subject,
            COALESCE(t.year_group, 'Y9') AS year_group,
            t.class_code,
            ab_staff.first_Name AS absent_first,
            ab_staff.last_name AS absent_last
        FROM Allocation al
        INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
        INNER JOIN Staff ab_staff ON t.staff_id = ab_staff.staff_id
        WHERE al.staff_id = ? AND al.date = CURRENT_DATE
        ORDER BY t.period ASC
    ");
    $myCoverStmt->execute([$currentStaffId]);
    $myAssignedCover = $myCoverStmt->fetchAll();

    $pendingCoverCount = 0;
    foreach ($myAssignedCover as $cItem) {
        if ($cItem['status'] !== 'Completed') {
            $pendingCoverCount++;
        }
    }
} else {
    $absentCount = (int)$pdo->query("SELECT COUNT(DISTINCT staff_id) FROM Absences WHERE date = CURRENT_DATE")->fetchColumn();

    $totalAbsentLessonsStmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM Timetable t
        INNER JOIN Absences a ON t.staff_id = a.staff_id AND a.date = CURRENT_DATE
        WHERE t.day_of_week = ?
    ");
    $totalAbsentLessonsStmt->execute([$activeDay]);
    $totalAbsentLessons = (int)$totalAbsentLessonsStmt->fetchColumn();

    $coveredCount = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM Allocation 
        WHERE date = CURRENT_DATE
    ")->fetchColumn();

    $uncoveredCount = max($totalAbsentLessons - $coveredCount, 0);

    $availableTeachersCount = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM Staff 
        WHERE is_active = 1 
          AND staff_id NOT IN (SELECT staff_id FROM Absences WHERE date = CURRENT_DATE)
    ")->fetchColumn();

    $lessonsStmt = $pdo->prepare("
        SELECT 
            t.timetable_id,
            t.period,
            t.Room,
            t.subject,
            s.first_Name,
            s.last_name,
            al.allocation_id,
            al.status AS allocation_status,
            cs.first_Name AS cover_first,
            cs.last_name AS cover_last
        FROM Timetable t
        INNER JOIN Absences a ON t.staff_id = a.staff_id AND a.date = CURRENT_DATE
        INNER JOIN Staff s ON t.staff_id = s.staff_id
        LEFT JOIN Allocation al ON t.timetable_id = al.timetable_id AND al.date = CURRENT_DATE
        LEFT JOIN Staff cs ON al.staff_id = cs.staff_id
        WHERE t.day_of_week = ?
        ORDER BY t.period ASC
    ");
    $lessonsStmt->execute([$activeDay]);
    $lessons = $lessonsStmt->fetchAll();

    $targetSubject = '';
    foreach ($lessons as $l) {
        if (!$l['allocation_id']) {
            $targetSubject = $l['subject'];
            break;
        }
    }

    $teachersStmt = $pdo->query("
        SELECT staff_id, first_Name, last_name, subject, hours
        FROM Staff
        WHERE is_active = 1
          AND role = 'Teacher'
          AND staff_id NOT IN (SELECT staff_id FROM Absences WHERE date = CURRENT_DATE)
        ORDER BY hours DESC, first_Name ASC
        LIMIT 6
    ");
    $teachers = $teachersStmt->fetchAll();

    $allActiveStaff = [];
    if ($isCoverSupervisor) {
        $allActiveStaff = $pdo->query("
            SELECT staff_id, first_Name, last_name, subject
            FROM Staff
            WHERE is_active = 1 AND role = 'Teacher'
            ORDER BY first_Name ASC, last_name ASC
        ")->fetchAll();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
    <style>
        .welcome-banner.slt-banner {
            display: flex;
            flex-direction: column;
            align-items: stretch;
            gap: 12px;
        }
        .slt-banner-bottom {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            width: 100%;
        }
        .slt-stream-bar {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0;
        }
        .slt-stream-label {
            color: #FF8C00;
            font-weight: 700;
            font-size: 15px;
        }
        .slt-select {
            background-color: #2F444C;
            color: #FFFFFF;
            border: 1px solid #2F444C;
            border-radius: 8px;
            padding: 7px 14px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-export-csv {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background-color: #2F444C;
            color: #FFFFFF;
            padding: 8px 18px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: opacity 0.2s ease;
        }
        .btn-export-csv:hover {
            opacity: 0.9;
        }
        .stats-grid.slt-stats-grid {
            align-items: stretch;
        }
        .stat-card.slt-kpi-card {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 165px;
        }
        .slt-card-visual {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-top: 8px;
            flex: 1;
        }
        .slt-legend-list {
            display: flex;
            flex-direction: column;
            gap: 5px;
            font-size: 11px;
            font-weight: 600;
            color: var(--text-primary);
            flex: 1;
        }
        .slt-legend-item {
            display: flex;
            align-items: center;
            gap: 6px;
            line-height: 1.2;
        }
        .slt-legend-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .slt-line-wrap {
            width: 100%;
            margin-top: 6px;
        }
        .slt-line-svg {
            width: 100%;
            height: 220px;
            display: block;
        }
    </style>
</head>
<body>
    <div class="dashboard-wrapper">

        <!-- Mobile Drawer Backdrop -->
        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
        
        <!-- Sidebar -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-header">
                <a href="index.php" class="logo-box">
                    <img src="../assets/logo.png" alt="Hive Mind" class="logo-full">
                    <img src="../assets/hm_logo.png" alt="App Icon" class="logo-icon">
                </a>
            </div>

            <nav class="sidebar-nav">
                <a href="index.php" class="nav-link active">
                    <img src="../assets/House-256.png" alt="Home" class="nav-icon">
                    <span class="nav-text">Home</span>
                </a>
                <?php if ($isSLT): ?>
                    <a href="reports.php" class="nav-link">
                        <img src="../assets/reports.png" alt="Reports" class="nav-icon">
                        <span class="nav-text">Reports</span>
                    </a>
                <?php endif; ?>
                <?php if ($isCoverSupervisor): ?>
                    <a href="allocate.php" class="nav-link">
                        <img src="../assets/User-Add-256.png" alt="Assign Cover" class="nav-icon">
                        <span class="nav-text">Assign cover</span>
                    </a>
                <?php endif; ?>
                <a href="timetable.php" class="nav-link">
                    <img src="../assets/Calendar-Date-04-256.png" alt="Timetable" class="nav-icon">
                    <span class="nav-text">Timetable</span>
                </a>
                <?php if ($isTeacher): ?>
                    <a href="history.php" class="nav-link">
                        <img src="../assets/history.png" alt="History" class="nav-icon">
                        <span class="nav-text">History</span>
                    </a>
                <?php endif; ?>
                <a href="resources.php" class="nav-link">
                    <img src="../assets/Folder-256.png" alt="Resources" class="nav-icon">
                    <span class="nav-text">Resources</span>
                </a>
                <a href="settings.php" class="nav-link">
                    <img src="../assets/Settings-02-256.png" alt="Settings" class="nav-icon">
                    <span class="nav-text">Settings</span>
                </a>

                <a href="logout.php" class="nav-link logout-link">
                    <img src="../assets/logout.png" alt="Log Out" class="nav-icon">
                    <span class="nav-text">Log Out</span>
                </a>
            </nav>

            <div class="user-profile">
                <img src="../assets/User-Profile-256.png" alt="Avatar" class="avatar-icon">
                <div class="user-details">
                    <span class="username"><?= htmlspecialchars($_SESSION['user_name']); ?></span>
                    <span class="role-badge"><?= htmlspecialchars($userRole); ?></span>
                </div>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="main-content">
            
            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" id="dashboardSearch" data-filter-target="<?= $isSLT ? '#sltAllocationTable' : ($isTeacher ? '#teacherTodayTable' : '#dashboardTeachersTable') ?>" placeholder="Search...">
                    </div>
                </div>

                <div class="header-actions">
                    <select class="module-dropdown" aria-label="Select Module">
                        <option value="module1">Module 1</option>
                        <option value="module2" selected>Module 2</option>
                        <option value="module3">Module 3</option>
                    </select>

                    <button type="button" class="header-action-btn" id="themeToggle" title="Theme: System Default">
                        <img src="../assets/sun.png" alt="Theme" class="header-action-icon" id="themeIcon">
                        <span class="theme-mode-badge" id="themeModeBadge">A</span>
                    </button>

                    <div class="notification-wrapper" id="notificationWrapper">
                        <button type="button" class="header-action-btn" id="notificationBtn" aria-label="Notifications" aria-expanded="false" title="Notifications">
                            <img src="../assets/Bell-256.png" alt="Notifications" class="header-action-icon" id="bellIcon">
                            <span class="notification-badge <?= $unreadCount === 0 ? 'hidden' : '' ?>" id="notificationBadge"><?= $unreadCount ?></span>
                        </button>

                        <div class="notification-dropdown" id="notificationDropdown">
                            <div class="notification-header">
                                <span class="notification-title">Notifications</span>
                                <button type="button" class="btn-mark-read <?= $unreadCount === 0 ? 'hidden' : '' ?>" id="markAllReadBtn">Mark all as read</button>
                            </div>
                            <div class="notification-list">
                                <?php if (empty($notifications)): ?>
                                    <div class="notification-empty">No notifications yet.</div>
                                <?php else: ?>
                                    <?php foreach ($notifications as $notif): ?>
                                        <div class="notification-item <?= (int)$notif['is_read'] === 0 ? 'unread' : 'read' ?>">
                                            <span class="notification-message"><?= htmlspecialchars($notif['message']) ?></span>
                                            <?php if (!empty($notif['created_at'])): ?>
                                                <span class="notification-time"><?= htmlspecialchars(date('d M Y, H:i', strtotime($notif['created_at']))) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <a href="settings.php" class="header-icon-link" title="Profile & Settings">
                        <img src="../assets/orange_profile.png" alt="Profile" class="header-icon">
                    </a>
                </div>
            </header>

            <?php if ($isSLT): ?>
                <!-- =========================================================
                     SENIOR LEADERSHIP TEAM (SLT) DASHBOARD VIEW
                     ========================================================= -->
                <section class="welcome-banner slt-banner">
                    <h1>Hello <?= htmlspecialchars($_SESSION['user_name']); ?>!</h1>
                    <div class="slt-banner-bottom">
                        <form method="GET" action="index.php" class="slt-stream-bar">
                            <label for="homeStreamSelect" class="slt-stream-label">Stream</label>
                            <select name="stream" id="homeStreamSelect" class="slt-select" onchange="this.form.submit()">
                                <option value="weekly" <?= $sltStream === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                                <option value="monthly" <?= $sltStream === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                                <option value="termly" <?= $sltStream === 'termly' ? 'selected' : '' ?>>Termly</option>
                            </select>
                        </form>

                        <a href="reports.php?stream=<?= urlencode($sltStream) ?>&amp;export=csv" class="btn-export-csv">&#8681; Export CSV</a>
                    </div>
                </section>

                <!-- 4 SLT Cards -->
                <section class="stats-grid slt-stats-grid">
                    <div class="stat-card slt-kpi-card">
                        <span class="stat-title">Absent staff <?= htmlspecialchars($sltPeriodText) ?></span>
                        <span class="stat-value"><?= $sltAbsentCount ?> Teachers</span>
                        <span class="sub-detail">Unique staff absent in window</span>
                    </div>

                    <div class="stat-card slt-kpi-card">
                        <span class="stat-title">Supply spending</span>
                        <span class="stat-value">&pound;<?= number_format($sltSupplySpend, 2) ?></span>
                        <span class="sub-detail">Recorded cover expenditure</span>
                    </div>

                    <div class="stat-card slt-kpi-card">
                        <span class="stat-title">Cover Equity Graphs</span>
                        <div class="slt-card-visual">
                            <svg width="96" height="96" viewBox="0 0 100 100" aria-label="Cover Equity Chart">
                                <?php if (empty($pieSlices)): ?>
                                    <circle cx="50" cy="50" r="42" fill="#E6DFD3" stroke="#2F444C" stroke-width="2" />
                                    <text x="50" y="54" text-anchor="middle" font-size="11" font-weight="700" fill="#2F444C">0 Cover</text>
                                <?php else: ?>
                                    <?php foreach ($pieSlices as $sl): ?>
                                        <?php if ($sl['is_full']): ?>
                                            <circle cx="50" cy="50" r="42" fill="<?= htmlspecialchars($sl['color']) ?>" />
                                        <?php else: ?>
                                            <path d="<?= htmlspecialchars($sl['d']) ?>" fill="<?= htmlspecialchars($sl['color']) ?>" stroke="#FFFFFF" stroke-width="1.5" />
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </svg>

                            <div class="slt-legend-list">
                                <?php if (empty($pieSlices)): ?>
                                    <div class="slt-legend-item">
                                        <span class="slt-legend-dot" style="background:#2F444C;"></span>
                                        <span>No cover logged</span>
                                    </div>
                                <?php else: ?>
                                    <?php foreach (array_slice($pieSlices, 0, 4) as $sl): ?>
                                        <div class="slt-legend-item">
                                            <span class="slt-legend-dot" style="background:<?= htmlspecialchars($sl['color']) ?>;"></span>
                                            <span><?= htmlspecialchars($sl['label']) ?> (<?= (int)$sl['pct'] ?>%)</span>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="stat-card slt-kpi-card">
                        <span class="stat-title">Compliance</span>
                        <?php
                            $maxBarVal = max($sltComp, $sltAck, $sltAssigned, 1);
                            $hComp = max(6, (int)round(($sltComp / $maxBarVal) * 56));
                            $hAck  = max(6, (int)round(($sltAck / $maxBarVal) * 56));
                            $hOpen = max(6, (int)round(($sltAssigned / $maxBarVal) * 56));
                            $compPct = ($sltComp + $sltAck + $sltAssigned) > 0
                                ? round((($sltComp + $sltAck) / ($sltComp + $sltAck + $sltAssigned)) * 100)
                                : 100;
                        ?>
                        <div class="slt-card-visual">
                            <svg width="118" height="92" viewBox="0 0 120 94" aria-label="Compliance Bar Chart">
                                <line x1="10" y1="72" x2="112" y2="72" stroke="#2F444C" stroke-width="1.5" />
                                <rect x="18" y="<?= 72 - $hComp ?>" width="20" height="<?= $hComp ?>" rx="3" fill="#457A00" />
                                <text x="28" y="<?= 68 - $hComp ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#2F444C"><?= $sltComp ?></text>
                                <text x="28" y="85" text-anchor="middle" font-size="10" font-weight="600" fill="#2F444C">Done</text>

                                <rect x="50" y="<?= 72 - $hAck ?>" width="20" height="<?= $hAck ?>" rx="3" fill="#1C98ED" />
                                <text x="60" y="<?= 68 - $hAck ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#2F444C"><?= $sltAck ?></text>
                                <text x="60" y="85" text-anchor="middle" font-size="10" font-weight="600" fill="#2F444C">Ack</text>

                                <rect x="82" y="<?= 72 - $hOpen ?>" width="20" height="<?= $hOpen ?>" rx="3" fill="#E31919" />
                                <text x="92" y="<?= 68 - $hOpen ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#2F444C"><?= $sltAssigned ?></text>
                                <text x="92" y="85" text-anchor="middle" font-size="10" font-weight="600" fill="#2F444C">Open</text>
                            </svg>

                            <div class="slt-legend-list">
                                <div style="font-size:18px; font-weight:800; color:#2F444C;"><?= $compPct ?>%</div>
                                <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#457A00;"></span><span>Completed</span></div>
                                <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#1C98ED;"></span><span>Acknowledged</span></div>
                                <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#E31919;"></span><span>Assigned</span></div>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Two Main SLT Panels -->
                <section class="panels-grid">
                    <div class="panel-card">
                        <div class="panel-header">
                            <h2>Recurring Teacher Use</h2>
                            <span class="panel-subtext"><?= count($sltAllocations) ?> allocations</span>
                        </div>

                        <?php
                            $svgW = 460;
                            $svgH = 210;
                            $padL = 36;
                            $padR = 20;
                            $padT = 20;
                            $padB = 34;
                            $plotW = $svgW - $padL - $padR;
                            $plotH = $svgH - $padT - $padB;
                            $ptCount = count($trendValues);
                            $stepX = $ptCount > 1 ? ($plotW / ($ptCount - 1)) : $plotW;
                            $coords = [];
                            foreach ($trendValues as $i => $val) {
                                $px = $padL + ($i * $stepX);
                                $py = $padT + $plotH - (($val / $maxTrendVal) * $plotH);
                                $coords[] = ['x' => round($px, 1), 'y' => round($py, 1), 'val' => $val, 'lbl' => $trendLabels[$i]];
                            }
                            $polyPoints = implode(' ', array_map(static fn($c) => $c['x'] . ',' . $c['y'], $coords));
                            $areaPoints = $padL . ',' . ($padT + $plotH) . ' ' . $polyPoints . ' ' . ($padL + (($ptCount - 1) * $stepX)) . ',' . ($padT + $plotH);
                        ?>
                        <div class="slt-line-wrap">
                            <svg class="slt-line-svg" viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" preserveAspectRatio="none" aria-label="Recurring Teacher Use Line Chart">
                                <?php for ($g = 0; $g <= 4; $g++):
                                    $gy = round($padT + ($plotH * ($g / 4)), 1);
                                    $gVal = (int)round($maxTrendVal * (1 - ($g / 4)));
                                ?>
                                    <line x1="<?= $padL ?>" y1="<?= $gy ?>" x2="<?= $svgW - $padR ?>" y2="<?= $gy ?>" stroke="#E6DFD3" stroke-width="1" />
                                    <text x="<?= $padL - 8 ?>" y="<?= $gy + 4 ?>" text-anchor="end" font-size="11" font-weight="600" fill="#2F444C"><?= $gVal ?></text>
                                <?php endfor; ?>

                                <polygon points="<?= htmlspecialchars($areaPoints) ?>" fill="rgba(255, 140, 0, 0.14)" />
                                <polyline fill="none" stroke="#FF8C00" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="<?= htmlspecialchars($polyPoints) ?>" />

                                <?php foreach ($coords as $pt): ?>
                                    <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="5" fill="#2F444C" stroke="#FF8C00" stroke-width="2" />
                                    <text x="<?= $pt['x'] ?>" y="<?= $pt['y'] - 9 ?>" text-anchor="middle" font-size="11" font-weight="700" fill="#2F444C"><?= (int)$pt['val'] ?></text>
                                    <text x="<?= $pt['x'] ?>" y="<?= $svgH - 10 ?>" text-anchor="middle" font-size="11" font-weight="600" fill="#2F444C"><?= htmlspecialchars($pt['lbl']) ?></text>
                                <?php endforeach; ?>
                            </svg>
                        </div>

                        <div class="panel-footer">
                            <a href="reports.php?stream=<?= urlencode($sltStream) ?>" class="panel-footer-link">Open Full Analytics Report</a>
                        </div>
                    </div>

                    <div class="panel-card">
                        <div class="panel-header">
                            <h2>Allocation History</h2>
                            <span class="panel-subtext"><?= htmlspecialchars(ucfirst($sltStream)) ?></span>
                        </div>

                        <?php if (empty($sltAllocations)): ?>
                            <div class="empty-state">No cover allocations recorded in this timeframe.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="data-table" id="sltAllocationTable">
                                    <thead>
                                        <tr>
                                            <th>TEACHER</th>
                                            <th>PERIOD</th>
                                            <th>LESSON</th>
                                            <th>ROOM</th>
                                            <th>Y GROUP</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (array_slice($sltAllocations, 0, 8) as $saRow): ?>
                                            <tr>
                                                <td><strong><?= htmlspecialchars(trim($saRow['cover_first'] . ' ' . $saRow['cover_last'])) ?></strong></td>
                                                <td>P<?= (int)$saRow['period'] ?></td>
                                                <td><?= htmlspecialchars($saRow['subject']) ?></td>
                                                <td><?= htmlspecialchars($saRow['Room']) ?></td>
                                                <td><?= htmlspecialchars($saRow['year_group']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <div class="panel-footer">
                            <a href="reports.php?stream=<?= urlencode($sltStream) ?>" class="panel-footer-link">View Full Allocation History</a>
                        </div>
                    </div>
                </section>

            <?php elseif ($isTeacher): ?>
                <!-- =========================================================
                     TEACHER DASHBOARD VIEW
                     ========================================================= -->
                <section class="welcome-banner allocate-banner">
                    <div>
                        <h1>Today &mdash; <?= htmlspecialchars(trim($_SESSION['user_name'])) ?></h1>
                        <p><?= htmlspecialchars(date('l, j F Y')) ?> (Active Schedule: <?= htmlspecialchars($activeDay) ?>)</p>
                    </div>
                    <div class="banner-controls-row">
                        <a href="timetable.php" class="btn-allocate">View Timetable</a>
                        <a href="resources.php" class="btn-new-issue">View Lesson Plan</a>
                    </div>
                </section>

                <?php if ($successMsg): ?>
                    <div class="alert-banner alert-success"><?= htmlspecialchars($successMsg) ?></div>
                <?php endif; ?>

                <?php if ($errorMsg): ?>
                    <div class="alert-banner alert-error"><?= htmlspecialchars($errorMsg) ?></div>
                <?php endif; ?>

                <!-- 4 Teacher Stat Cards -->
                <section class="stats-grid">
                    <div class="stat-card">
                        <span class="stat-title">Today's Lessons</span>
                        <span class="stat-value"><?= count($myRegularLessons) ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Assigned Cover Today</span>
                        <span class="stat-value"><?= count($myAssignedCover) ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Pending Action</span>
                        <span class="stat-value"><?= $pendingCoverCount ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Cover Hours Left</span>
                        <span class="stat-value"><?= (int)$meInfo['hours'] ?></span>
                    </div>
                </section>

                <!-- Two Main Panels -->
                <section class="panels-grid">

                    <!-- Left Panel: Assigned Cover Today (Acknowledge & Complete) -->
                    <div class="panel-card" id="assignedCoverPanel">
                        <div class="panel-header">
                            <h2>Assigned Cover Today</h2>
                            <span class="panel-subtext"><?= count($myAssignedCover) ?> assigned</span>
                        </div>

                        <div class="instruction-note">
                            <strong>How cover works:</strong> <strong>1.</strong> Click <strong>Acknowledge</strong> to notify the Cover Supervisor that you have seen your cover allocation. <strong>2.</strong> Click <strong>Mark Completed</strong> once the lesson finishes.
                        </div>

                        <?php if (empty($myAssignedCover)): ?>
                            <div class="empty-state">No cover lessons assigned to you today.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>PERIOD</th>
                                            <th>LESSON &amp; ROOM</th>
                                            <th>STATUS</th>
                                            <th>ACTION</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($myAssignedCover as $cover): 
                                            $cStatus = $cover['status'];
                                            $statusClass = $cStatus === 'Completed'
                                                ? 'status-covered'
                                                : ($cStatus === 'Acknowledged' ? 'status-acknowledged' : 'status-assigned');
                                            $absentTeacher = trim($cover['absent_first'] . ' ' . $cover['absent_last']);
                                        ?>
                                            <tr>
                                                <td><strong>P<?= (int)$cover['period'] ?></strong></td>
                                                <td>
                                                    <strong><?= htmlspecialchars($cover['subject']) ?> (<?= htmlspecialchars($cover['year_group']) ?>)</strong>
                                                    <div class="sub-detail">Room <?= htmlspecialchars($cover['Room']) ?> &bull; Covering <?= htmlspecialchars($absentTeacher) ?></div>
                                                </td>
                                                <td><span class="<?= $statusClass ?>"><?= htmlspecialchars($cStatus) ?></span></td>
                                                <td>
                                                    <?php if ($cStatus === 'Assigned'): ?>
                                                        <form method="POST" action="index.php" class="inline-form">
                                                            <input type="hidden" name="allocation_id" value="<?= (int)$cover['allocation_id'] ?>">
                                                            <input type="hidden" name="cover_action" value="acknowledge">
                                                            <button type="submit" class="btn-acknowledge">Acknowledge</button>
                                                        </form>
                                                    <?php elseif ($cStatus === 'Acknowledged'): ?>
                                                        <form method="POST" action="index.php" class="inline-form">
                                                            <input type="hidden" name="allocation_id" value="<?= (int)$cover['allocation_id'] ?>">
                                                            <input type="hidden" name="cover_action" value="complete">
                                                            <button type="submit" class="btn-complete">Mark Completed</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <span class="clash-none">Done</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <div class="panel-footer">
                            <a href="history.php" class="panel-footer-link">View Cover History</a>
                        </div>
                    </div>

                    <!-- Right Panel: Today's Regular Timetable & Personal Access Link -->
                    <div class="panel-card">
                        <div class="panel-header">
                            <h2>My Lessons Today (<?= htmlspecialchars($activeDay) ?>)</h2>
                            <span class="panel-subtext"><?= htmlspecialchars($meInfo['subject']) ?></span>
                        </div>

                        <?php if (empty($myRegularLessons)): ?>
                            <div class="empty-state">You have no regular classes scheduled on <?= htmlspecialchars($activeDay) ?>.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="data-table" id="teacherTodayTable">
                                    <thead>
                                        <tr>
                                            <th>PERIOD</th>
                                            <th>SUBJECT &amp; CLASS</th>
                                            <th>YEAR GROUP</th>
                                            <th>ROOM</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($myRegularLessons as $lesson): ?>
                                            <tr>
                                                <td><strong>P<?= (int)$lesson['period'] ?></strong></td>
                                                <td>
                                                    <strong><?= htmlspecialchars($lesson['subject']) ?></strong>
                                                    <?php if (!empty($lesson['class_code'])): ?>
                                                        <div class="sub-detail"><?= htmlspecialchars($lesson['class_code']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($lesson['year_group']) ?></td>
                                                <td><?= htmlspecialchars($lesson['Room']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <!-- Personal Timetable Access Link Box -->
                        <div class="personal-link-box">
                            <div class="personal-link-header">
                                <span class="personal-link-title">Personal Timetable Access Link</span>
                                <span class="personal-link-sub">Bookmark on mobile for quick read-only access</span>
                            </div>
                            <div class="personal-link-row">
                                <input type="text" id="personalTimetableInput" class="personal-link-input" value="<?= htmlspecialchars($personalTimetableUrl) ?>" readonly>
                                <button type="button" id="copyPersonalLinkBtn" class="btn-allocate">Copy Link</button>
                                <a href="<?= htmlspecialchars($personalTimetableUrl) ?>" class="btn-new-issue">Open</a>
                                <form method="POST" action="index.php" class="inline-form">
                                    <button type="submit" name="regenerate_token" value="1" class="btn-secondary-pill" title="Generate a new link and notify your bell feed">Regenerate</button>
                                </form>
                            </div>
                        </div>

                        <div class="panel-footer">
                            <a href="timetable.php" class="panel-footer-link">Full Weekly Timetable</a>
                        </div>
                    </div>

                </section>

            <?php else: ?>
                <!-- =========================================================
                     COVER SUPERVISOR DASHBOARD VIEW
                     ========================================================= -->
                <section class="welcome-banner">
                    <div>
                        <h1>Hello <?= htmlspecialchars($_SESSION['user_name']); ?>!</h1>
                        <p>Welcome back to Hivemind ED Cover Management (<?= htmlspecialchars($activeDay) ?>)</p>
                    </div>
                    <?php if ($isCoverSupervisor): ?>
                        <button type="button" class="btn-new-issue" data-open-absence-modal>+ New Issue</button>
                    <?php endif; ?>
                </section>

                <?php if ($successMsg): ?>
                    <div class="alert-banner alert-success"><?= htmlspecialchars($successMsg) ?></div>
                <?php endif; ?>

                <?php if ($errorMsg): ?>
                    <div class="alert-banner alert-error"><?= htmlspecialchars($errorMsg) ?></div>
                <?php endif; ?>

                <!-- 4 Stat Cards -->
                <section class="stats-grid">
                    <div class="stat-card">
                        <span class="stat-title">Staff Absent</span>
                        <span class="stat-value"><?= $absentCount ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Uncovered Lessons</span>
                        <span class="stat-value"><?= $uncoveredCount ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Covered Lessons</span>
                        <span class="stat-value"><?= $coveredCount ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Available Teachers</span>
                        <span class="stat-value"><?= $availableTeachersCount ?></span>
                    </div>
                </section>

                <!-- Two Main Panels -->
                <section class="panels-grid">
                    
                    <!-- Left Panel -->
                    <div class="panel-card">
                        <div class="panel-header">
                            <h2>Lessons Requiring Cover Today</h2>
                        </div>

                        <?php if (empty($lessons)): ?>
                            <div class="empty-state">No lessons requiring cover today.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>PERIOD</th>
                                            <th>SUBJECT</th>
                                            <th>ROOM</th>
                                            <th>STATUS</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($lessons as $lesson): 
                                            $coverName = trim(($lesson['cover_first'] ?? '') . ' ' . ($lesson['cover_last'] ?? ''));
                                            $allocState = $lesson['allocation_status'] ?? 'Assigned';
                                        ?>
                                            <tr>
                                                <td>P<?= (int)$lesson['period'] ?></td>
                                                <td>
                                                    <strong><?= htmlspecialchars($lesson['subject']) ?></strong>
                                                    <div class="sub-detail"><?= htmlspecialchars(trim($lesson['first_Name'] . ' ' . $lesson['last_name'])) ?></div>
                                                </td>
                                                <td><?= htmlspecialchars($lesson['Room']) ?></td>
                                                <td>
                                                    <?php if ($lesson['allocation_id']): ?>
                                                        <?php if ($allocState === 'Completed'): ?>
                                                            <span class="status-covered">Completed (<?= htmlspecialchars($coverName) ?>)</span>
                                                        <?php elseif ($allocState === 'Acknowledged'): ?>
                                                            <span class="status-acknowledged">Acknowledged (<?= htmlspecialchars($coverName) ?>)</span>
                                                        <?php else: ?>
                                                            <span class="status-assigned">Assigned (<?= htmlspecialchars($coverName) ?>)</span>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        <a href="allocate.php?lesson_id=<?= (int)$lesson['timetable_id'] ?>" class="status-uncovered">Needs Cover</a>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>

                        <div class="panel-footer">
                            <a href="allocate.php" class="panel-footer-link">All Lessons</a>
                        </div>
                    </div>

                    <!-- Right Panel -->
                    <div class="panel-card">
                        <div class="panel-header">
                            <h2>Available Teachers</h2>
                        </div>

                        <div class="table-responsive">
                            <table class="data-table" id="dashboardTeachersTable">
                                <thead>
                                    <tr>
                                        <th>TEACHER</th>
                                        <th>SUBJECT</th>
                                        <th>COMPATIBILITY</th>
                                        <th>ACTION</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($teachers as $teacher): 
                                        $score = 50 + min((int)$teacher['hours'], 15);
                                        if ($targetSubject && strcasecmp(trim($teacher['subject']), trim($targetSubject)) === 0) {
                                            $score += 35;
                                        }
                                        $score = min($score, 100);
                                        $badgeClass = $score >= 80 ? 'compat-high' : ($score >= 60 ? 'compat-med' : 'compat-low');
                                    ?>
                                        <tr>
                                            <td><?= htmlspecialchars(trim($teacher['first_Name'] . ' ' . $teacher['last_name'])) ?></td>
                                            <td><?= htmlspecialchars($teacher['subject']) ?></td>
                                            <td><span class="compat-badge <?= $badgeClass ?>"><?= $score ?>%</span></td>
                                            <td>
                                                <a href="allocate.php?highlight_staff=<?= (int)$teacher['staff_id'] ?>" class="btn-allocate">Allocate</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="panel-footer">
                            <a href="allocate.php" class="panel-footer-link">All Teachers</a>
                        </div>
                    </div>

                </section>
            <?php endif; ?>
        </main>
    </div>

    <?php if ($isCoverSupervisor): ?>
        <!-- Log Staff Absence Modal (+ New Issue) -->
        <div class="modal-backdrop" id="absenceModal" aria-hidden="true">
            <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="absenceModalTitle">
                <div class="modal-header">
                    <h3 id="absenceModalTitle">Log Staff Absence</h3>
                    <button type="button" class="modal-close-btn" id="closeAbsenceModal" aria-label="Close modal">&times;</button>
                </div>
                <form method="POST" action="index.php" class="modal-body">
                    <div class="form-group">
                        <label for="absent_staff_id" class="form-label">Staff Member</label>
                        <select name="absent_staff_id" id="absent_staff_id" class="form-input" required>
                            <option value="">-- Select Teacher --</option>
                            <?php foreach ($allActiveStaff as $staffMember): ?>
                                <option value="<?= (int)$staffMember['staff_id'] ?>">
                                    <?= htmlspecialchars(trim($staffMember['first_Name'] . ' ' . $staffMember['last_name']) . ' (' . $staffMember['subject'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="absence_date" class="form-label">Absence Date</label>
                        <input type="date" name="absence_date" id="absence_date" class="form-input" value="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="absence_reason" class="form-label">Reason</label>
                        <select name="absence_reason" id="absence_reason" class="form-input" required>
                            <option value="Illness">Illness</option>
                            <option value="Medical Appointment">Medical Appointment</option>
                            <option value="Training / CPD">Training / CPD</option>
                            <option value="Personal Leave">Personal Leave</option>
                            <option value="School Trip / Fixture">School Trip / Fixture</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="supply_payment" class="form-label">Supply / Cover Cost (&pound;)</label>
                        <input type="number" step="0.01" min="0" name="supply_payment" id="supply_payment" class="form-input" value="0.00" placeholder="e.g. 75.00">
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn-modal-cancel" id="cancelAbsenceModal">Cancel</button>
                        <button type="submit" name="log_absence_submit" class="btn-modal-submit">Log Absence</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <script src="script.js?v=8"></script>
    <script>
        (function () {
            const copyBtn = document.getElementById('copyPersonalLinkBtn');
            const linkInput = document.getElementById('personalTimetableInput');
            if (copyBtn && linkInput) {
                copyBtn.addEventListener('click', function () {
                    linkInput.select();
                    linkInput.setSelectionRange(0, 99999);
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(linkInput.value);
                    } else {
                        document.execCommand('copy');
                    }
                    const originalText = copyBtn.textContent;
                    copyBtn.textContent = 'Copied!';
                    setTimeout(function () {
                        copyBtn.textContent = originalText;
                    }, 1800);
                });
            }
        })();
    </script>
</body>
</html>