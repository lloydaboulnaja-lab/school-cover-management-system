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

if ($isTeacher) {
    header("Location: index.php");
    exit;
}

$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$todayName = date('l');
$activeDay = in_array($todayName, $validDays, true) ? $todayName : 'Monday';

$successMsg = '';
$errorMsg = '';

$highlightStaffId = isset($_GET['highlight_staff']) ? (int)$_GET['highlight_staff'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_cover'])) {
    if (!$isCoverSupervisor) {
        $errorMsg = "Only a Cover Supervisor can assign cover allocations.";
    } else {
        $timetableId = (int)($_POST['timetable_id'] ?? 0);
        $coverStaffId = (int)($_POST['cover_staff_id'] ?? 0);

        if ($timetableId <= 0 || $coverStaffId <= 0) {
            $errorMsg = "Please select a valid lesson and covering teacher.";
        } else {
            $lessonCheck = $pdo->prepare("
                SELECT 
                    t.timetable_id,
                    t.period,
                    t.Room,
                    t.subject,
                    COALESCE(t.year_group, 'Y9') AS year_group,
                    s.first_Name AS absent_first,
                    s.last_name AS absent_last,
                    al.allocation_id
                FROM Timetable t
                INNER JOIN Absences a ON t.staff_id = a.staff_id AND a.date = CURRENT_DATE
                INNER JOIN Staff s ON t.staff_id = s.staff_id
                LEFT JOIN Allocation al ON t.timetable_id = al.timetable_id AND al.date = CURRENT_DATE
                WHERE t.timetable_id = ? AND t.day_of_week = ?
                LIMIT 1
            ");
            $lessonCheck->execute([$timetableId, $activeDay]);
            $targetLesson = $lessonCheck->fetch();

            if (!$targetLesson) {
                $errorMsg = "Selected lesson does not require cover today.";
            } elseif (!empty($targetLesson['allocation_id'])) {
                $errorMsg = "This lesson has already been allocated cover today.";
            } else {
                $teacherCheck = $pdo->prepare("
                    SELECT staff_id, first_Name, last_name, hours
                    FROM Staff
                    WHERE staff_id = ?
                      AND is_active = 1
                      AND role = 'Teacher'
                      AND staff_id NOT IN (SELECT staff_id FROM Absences WHERE date = CURRENT_DATE)
                    LIMIT 1
                ");
                $teacherCheck->execute([$coverStaffId]);
                $coverTeacher = $teacherCheck->fetch();

                if (!$coverTeacher) {
                    $errorMsg = "Selected teacher is unavailable or absent today.";
                } elseif ((int)$coverTeacher['hours'] <= 0) {
                    $errorMsg = "Selected teacher has 0 remaining cover hours.";
                } else {
                    $periodNum = (int)$targetLesson['period'];

                    $ttClashStmt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM Timetable
                        WHERE staff_id = ? AND day_of_week = ? AND period = ?
                    ");
                    $ttClashStmt->execute([$coverStaffId, $activeDay, $periodNum]);
                    $hasRegularClash = ((int)$ttClashStmt->fetchColumn() > 0);

                    $alClashStmt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM Allocation al
                        INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
                        WHERE al.staff_id = ? AND al.date = CURRENT_DATE AND t.period = ?
                    ");
                    $alClashStmt->execute([$coverStaffId, $periodNum]);
                    $hasCoverClash = ((int)$alClashStmt->fetchColumn() > 0);

                    if ($hasRegularClash || $hasCoverClash) {
                        $errorMsg = "Period clash detected: " . trim($coverTeacher['first_Name'] . ' ' . $coverTeacher['last_name']) . " is already scheduled during Period " . $periodNum . ".";
                    } else {
                        try {
                            $pdo->beginTransaction();

                            $insertAlloc = $pdo->prepare("
                                INSERT INTO Allocation (staff_id, timetable_id, date, status)
                                VALUES (?, ?, CURRENT_DATE, 'Assigned')
                            ");
                            $insertAlloc->execute([$coverStaffId, $timetableId]);

                            $decrementHours = $pdo->prepare("
                                UPDATE Staff
                                SET hours = GREATEST(hours - 1, 0)
                                WHERE staff_id = ?
                            ");
                            $decrementHours->execute([$coverStaffId]);

                            $absentFullName = trim($targetLesson['absent_first'] . ' ' . $targetLesson['absent_last']);
                            $coverFullName = trim($coverTeacher['first_Name'] . ' ' . $coverTeacher['last_name']);
                            $notifMessage = "Cover assigned: P" . $periodNum . " " . $targetLesson['subject'] . " (" . $targetLesson['year_group'] . ") in Room " . $targetLesson['Room'] . " for " . $absentFullName . ".";

                            $insertNotif = $pdo->prepare("
                                INSERT INTO Notification (staff_id, message, is_read)
                                VALUES (?, ?, 0)
                            ");
                            $insertNotif->execute([$coverStaffId, $notifMessage]);

                            $pdo->commit();
                            $successMsg = "Cover assigned to " . $coverFullName . " for P" . $periodNum . " " . $targetLesson['subject'] . " (" . $targetLesson['Room'] . ").";
                        } catch (PDOException $e) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $errorMsg = "Database error while assigning cover. Please try again.";
                        }
                    }
                }
            }
        }
    }
}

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

$lessonsStmt = $pdo->prepare("
    SELECT 
        t.timetable_id,
        t.period,
        t.Room,
        t.subject,
        COALESCE(t.year_group, 'Y9') AS year_group,
        t.class_code,
        s.first_Name,
        s.last_name,
        a.reason AS absence_reason,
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
    ORDER BY t.period ASC, s.first_Name ASC
");
$lessonsStmt->execute([$activeDay]);
$lessons = $lessonsStmt->fetchAll();

$uncoveredLessons = [];
$coveredCount = 0;
foreach ($lessons as $lRow) {
    if ($lRow['allocation_id']) {
        $coveredCount++;
    } else {
        $uncoveredLessons[] = $lRow;
    }
}

$requestedLessonId = isset($_GET['lesson_id']) ? (int)$_GET['lesson_id'] : 0;
$selectedLesson = null;

if ($requestedLessonId > 0) {
    foreach ($uncoveredLessons as $uLesson) {
        if ((int)$uLesson['timetable_id'] === $requestedLessonId) {
            $selectedLesson = $uLesson;
            break;
        }
    }
}
if ($selectedLesson === null && !empty($uncoveredLessons)) {
    $selectedLesson = $uncoveredLessons[0];
}

$rawTeachers = $pdo->query("
    SELECT staff_id, first_Name, last_name, subject, hours
    FROM Staff
    WHERE is_active = 1
      AND role = 'Teacher'
      AND staff_id NOT IN (SELECT staff_id FROM Absences WHERE date = CURRENT_DATE)
    ORDER BY hours DESC, first_Name ASC
")->fetchAll();

$busyMap = [];
$ttBusyStmt = $pdo->prepare("
    SELECT staff_id, period, subject, Room
    FROM Timetable
    WHERE day_of_week = ?
");
$ttBusyStmt->execute([$activeDay]);
foreach ($ttBusyStmt->fetchAll() as $tb) {
    $sid = (int)$tb['staff_id'];
    $p = (int)$tb['period'];
    $busyMap[$sid][$p] = 'Teaching ' . $tb['subject'] . ' (' . $tb['Room'] . ')';
}

$alBusyRows = $pdo->query("
    SELECT al.staff_id, t.period, t.subject, t.Room
    FROM Allocation al
    INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
    WHERE al.date = CURRENT_DATE
")->fetchAll();
foreach ($alBusyRows as $ab) {
    $sid = (int)$ab['staff_id'];
    $p = (int)$ab['period'];
    $busyMap[$sid][$p] = 'Covering ' . $ab['subject'] . ' (' . $ab['Room'] . ')';
}

$evaluatedTeachers = [];
$freeForSelectedCount = 0;

foreach ($rawTeachers as $tRow) {
    $sid = (int)$tRow['staff_id'];
    $hoursLeft = (int)$tRow['hours'];
    $hasClash = false;
    $clashDetail = 'None';
    $score = 50 + min($hoursLeft, 15);

    if ($selectedLesson !== null) {
        $targetPeriod = (int)$selectedLesson['period'];
        if (isset($busyMap[$sid][$targetPeriod])) {
            $hasClash = true;
            $clashDetail = 'P' . $targetPeriod . ' Busy';
        }
        if (strcasecmp(trim($tRow['subject']), trim($selectedLesson['subject'])) === 0) {
            $score += 35;
        }
    }

    $score = min($score, 100);
    $canAllocate = ($selectedLesson !== null && !$hasClash && $hoursLeft > 0 && $isCoverSupervisor);

    if ($selectedLesson !== null && !$hasClash && $hoursLeft > 0) {
        $freeForSelectedCount++;
    }

    $tRow['has_clash'] = $hasClash;
    $tRow['clash_detail'] = $clashDetail;
    $tRow['compat_score'] = $score;
    $tRow['can_allocate'] = $canAllocate;
    $evaluatedTeachers[] = $tRow;
}

usort($evaluatedTeachers, function ($a, $b) {
    $aReady = (!$a['has_clash'] && (int)$a['hours'] > 0) ? 1 : 0;
    $bReady = (!$b['has_clash'] && (int)$b['hours'] > 0) ? 1 : 0;
    if ($aReady !== $bReady) {
        return $bReady <=> $aReady;
    }
    if ($a['compat_score'] !== $b['compat_score']) {
        return $b['compat_score'] <=> $a['compat_score'];
    }
    return (int)$b['hours'] <=> (int)$a['hours'];
});
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Cover - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
    <style>
        .row-selected-lesson {
            background-color: rgba(255, 140, 0, 0.10);
        }
        .row-highlighted-staff {
            outline: 2px solid #FF8C00;
            outline-offset: -2px;
        }
    </style>
</head>
<body>
    <div class="dashboard-wrapper">

        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

        <aside class="sidebar" id="sidebar">
            <div class="sidebar-header">
                <a href="index.php" class="logo-box">
                    <img src="../assets/logo.png" alt="Hive Mind" class="logo-full">
                    <img src="../assets/hm_logo.png" alt="App Icon" class="logo-icon">
                </a>
            </div>

            <nav class="sidebar-nav">
                <a href="index.php" class="nav-link">
                    <img src="../assets/House-256.png" alt="Home" class="nav-icon">
                    <span class="nav-text">Home</span>
                </a>
                <a href="allocate.php" class="nav-link active">
                    <img src="../assets/User-Add-256.png" alt="Assign Cover" class="nav-icon">
                    <span class="nav-text">Assign cover</span>
                </a>
                <a href="timetable.php" class="nav-link">
                    <img src="../assets/Calendar-Date-04-256.png" alt="Timetable" class="nav-icon">
                    <span class="nav-text">Timetable</span>
                </a>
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

        <main class="main-content">

            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" id="allocateTeacherSearch" data-filter-target="#allocateTeachersTable" placeholder="Filter teachers by name or subject...">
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

            <section class="welcome-banner allocate-banner">
                <div>
                    <h1>Cover Allocation Queue</h1>
                    <p><?= htmlspecialchars(date('l, j F Y')) ?> (Active Schedule: <?= htmlspecialchars($activeDay) ?>)</p>
                </div>
                <div class="banner-controls-row">
                    <?php if ($selectedLesson !== null): ?>
                        <span class="status-assigned">
                            Target: P<?= (int)$selectedLesson['period'] ?> <?= htmlspecialchars($selectedLesson['subject']) ?> (<?= htmlspecialchars($selectedLesson['Room']) ?>)
                        </span>
                    <?php endif; ?>
                    <a href="index.php" class="btn-allocate">Back to Dashboard</a>
                </div>
            </section>

            <?php if ($successMsg): ?>
                <div class="alert-banner alert-success"><?= htmlspecialchars($successMsg) ?></div>
            <?php endif; ?>

            <?php if ($errorMsg): ?>
                <div class="alert-banner alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-title">Total Cover Queue</span>
                    <span class="stat-value"><?= count($lessons) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Uncovered Lessons</span>
                    <span class="stat-value"><?= count($uncoveredLessons) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Covered Today</span>
                    <span class="stat-value"><?= $coveredCount ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Clash-Free Staff</span>
                    <span class="stat-value"><?= $selectedLesson !== null ? $freeForSelectedCount : count($evaluatedTeachers) ?></span>
                </div>
            </section>

            <section class="panels-grid">

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Absent Staff Lessons Today</h2>
                        <span class="panel-subtext"><?= count($uncoveredLessons) ?> uncovered</span>
                    </div>

                    <?php if (empty($lessons)): ?>
                        <div class="empty-state">No staff absences recorded for today.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>PERIOD</th>
                                        <th>LESSON &amp; ABSENT STAFF</th>
                                        <th>ROOM</th>
                                        <th>STATUS / SELECT</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lessons as $lesson): 
                                        $tid = (int)$lesson['timetable_id'];
                                        $isSelectedRow = ($selectedLesson !== null && (int)$selectedLesson['timetable_id'] === $tid);
                                        $coverName = trim(($lesson['cover_first'] ?? '') . ' ' . ($lesson['cover_last'] ?? ''));
                                        $allocState = $lesson['allocation_status'] ?? 'Assigned';
                                        $selectParams = ['lesson_id' => $tid];
                                        if ($highlightStaffId > 0) {
                                            $selectParams['highlight_staff'] = $highlightStaffId;
                                        }
                                    ?>
                                        <tr class="<?= $isSelectedRow ? 'row-selected-lesson' : '' ?>">
                                            <td><strong>P<?= (int)$lesson['period'] ?></strong></td>
                                            <td>
                                                <strong><?= htmlspecialchars($lesson['subject']) ?> (<?= htmlspecialchars($lesson['year_group']) ?>)</strong>
                                                <div class="sub-detail">
                                                    <?= htmlspecialchars(trim($lesson['first_Name'] . ' ' . $lesson['last_name'])) ?>
                                                    <?php if (!empty($lesson['absence_reason'])): ?>
                                                        &bull; <?= htmlspecialchars($lesson['absence_reason']) ?>
                                                    <?php endif; ?>
                                                </div>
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
                                                <?php elseif ($isSelectedRow): ?>
                                                    <span class="status-uncovered">Selected</span>
                                                <?php else: ?>
                                                    <a href="allocate.php?<?= htmlspecialchars(http_build_query($selectParams)) ?>" class="btn-allocate">Select</a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Available Teachers</h2>
                        <span class="panel-subtext">
                            <?php if ($selectedLesson !== null): ?>
                                Evaluating P<?= (int)$selectedLesson['period'] ?> <?= htmlspecialchars($selectedLesson['subject']) ?>
                            <?php else: ?>
                                All lessons covered
                            <?php endif; ?>
                        </span>
                    </div>

                    <?php if (empty($evaluatedTeachers)): ?>
                        <div class="empty-state">No active teachers available today.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table" id="allocateTeachersTable">
                                <thead>
                                    <tr>
                                        <th>TEACHER</th>
                                        <th>CLASH</th>
                                        <th>HOURS</th>
                                        <th>MATCH</th>
                                        <th>ACTION</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($evaluatedTeachers as $teacher): 
                                        $tid = (int)$teacher['staff_id'];
                                        $score = (int)$teacher['compat_score'];
                                        $badgeClass = $score >= 80 ? 'compat-high' : ($score >= 60 ? 'compat-med' : 'compat-low');
                                        $isHighlighted = ($highlightStaffId > 0 && $highlightStaffId === $tid);
                                    ?>
                                        <tr class="<?= $isHighlighted ? 'row-highlighted-staff' : '' ?>">
                                            <td>
                                                <strong><?= htmlspecialchars(trim($teacher['first_Name'] . ' ' . $teacher['last_name'])) ?></strong>
                                                <div class="sub-detail"><?= htmlspecialchars($teacher['subject']) ?></div>
                                            </td>
                                            <td>
                                                <?php if ($teacher['has_clash']): ?>
                                                    <span class="status-uncovered"><?= htmlspecialchars($teacher['clash_detail']) ?></span>
                                                <?php else: ?>
                                                    <span class="clash-none">None</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= (int)$teacher['hours'] ?> hrs</td>
                                            <td><span class="compat-badge <?= $badgeClass ?>"><?= $score ?>%</span></td>
                                            <td>
                                                <?php if ($teacher['can_allocate'] && $selectedLesson !== null): ?>
                                                    <form method="POST" action="allocate.php" class="inline-form">
                                                        <input type="hidden" name="timetable_id" value="<?= (int)$selectedLesson['timetable_id'] ?>">
                                                        <input type="hidden" name="cover_staff_id" value="<?= $tid ?>">
                                                        <button type="submit" name="assign_cover" value="1" class="btn-allocate">Allocate</button>
                                                    </form>
                                                <?php else: ?>
                                                    <button type="button" class="btn-allocate btn-disabled" disabled>
                                                        <?= $selectedLesson === null ? 'Complete' : ($teacher['has_clash'] ? 'Busy' : 'No Hours') ?>
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

            </section>
        </main>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>