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

$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$todayName = date('l');
$activeDay = in_array($todayName, $validDays, true) ? $todayName : 'Monday';

$successMsg = '';
$errorMsg = '';

// 1. Handle Log Staff Absence POST Request (Cover Supervisor Only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['log_absence_submit'])) {
    if (!$isCoverSupervisor) {
        $errorMsg = "Only a Cover Supervisor can log staff absences.";
    } else {
        $absentStaffId = (int)($_POST['absent_staff_id'] ?? 0);
        $absenceDate = trim($_POST['absence_date'] ?? '');
        $absenceReason = trim($_POST['absence_reason'] ?? '');

        if ($absentStaffId <= 0 || $absenceDate === '') {
            $errorMsg = "Please select a staff member and a valid absence date.";
        } else {
            $dupStmt = $pdo->prepare("SELECT absence_id FROM Absences WHERE staff_id = ? AND date = ?");
            $dupStmt->execute([$absentStaffId, $absenceDate]);

            if ($dupStmt->fetch()) {
                $errorMsg = "This staff member is already logged as absent on that date.";
            } else {
                $insertAbsence = $pdo->prepare("INSERT INTO Absences (staff_id, date, reason) VALUES (?, ?, ?)");
                if ($insertAbsence->execute([$absentStaffId, $absenceDate, $absenceReason !== '' ? $absenceReason : 'Unplanned Absence'])) {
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

// 2. Handle One-Click Cover Allocation POST Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['allocate_submit'])) {
    $timetable_id = (int)($_POST['timetable_id'] ?? 0);
    $cover_staff_id = (int)($_POST['cover_staff_id'] ?? 0);

    if ($timetable_id <= 0 || $cover_staff_id <= 0) {
        $errorMsg = "Please select both an uncovered lesson and an available teacher.";
    } else {
        $checkAlloc = $pdo->prepare("SELECT allocation_id FROM Allocation WHERE timetable_id = ? AND date = CURRENT_DATE");
        $checkAlloc->execute([$timetable_id]);

        if ($checkAlloc->fetch()) {
            $errorMsg = "This lesson has already been allocated cover for today.";
        } else {
            $lessonInfoStmt = $pdo->prepare("SELECT period, Room, subject, year_group FROM Timetable WHERE timetable_id = ?");
            $lessonInfoStmt->execute([$timetable_id]);
            $lessonInfo = $lessonInfoStmt->fetch();

            $insertAlloc = $pdo->prepare("INSERT INTO Allocation (timetable_id, staff_id, date) VALUES (?, ?, CURRENT_DATE)");
            
            if ($insertAlloc->execute([$timetable_id, $cover_staff_id])) {
                $updateHours = $pdo->prepare("UPDATE Staff SET hours = GREATEST(hours - 1, 0) WHERE staff_id = ?");
                $updateHours->execute([$cover_staff_id]);

                if ($lessonInfo) {
                    $notifMessage = "Cover Assigned: P" . $lessonInfo['period'] . " " . $lessonInfo['subject'] . " (" . ($lessonInfo['year_group'] ?? 'Y9') . ") in " . $lessonInfo['Room'] . " today.";
                    $insertNotif = $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)");
                    $insertNotif->execute([$cover_staff_id, $notifMessage]);
                }

                $successMsg = "Cover successfully allocated and teacher notified!";
            } else {
                $errorMsg = "Failed to allocate cover. Please try again.";
            }
        }
    }
}

// 3. Notifications strictly for the logged-in staff member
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

// 4. Fetch uncovered lessons for today's weekday
$uncoveredStmt = $pdo->prepare("
    SELECT 
        t.timetable_id,
        t.period,
        t.Room,
        t.subject,
        COALESCE(t.year_group, 'Y9') AS year_group,
        s.staff_id AS absent_staff_id,
        s.first_Name,
        s.last_name
    FROM Timetable t
    INNER JOIN Absences a ON t.staff_id = a.staff_id AND a.date = CURRENT_DATE
    INNER JOIN Staff s ON t.staff_id = s.staff_id
    LEFT JOIN Allocation al ON t.timetable_id = al.timetable_id AND al.date = CURRENT_DATE
    WHERE al.allocation_id IS NULL
      AND t.day_of_week = ?
    ORDER BY t.period ASC
");
$uncoveredStmt->execute([$activeDay]);
$uncoveredLessons = $uncoveredStmt->fetchAll();

$selectedLessonId = isset($_GET['lesson_id']) ? (int)$_GET['lesson_id'] : ($uncoveredLessons[0]['timetable_id'] ?? 0);
$selectedLesson = null;

foreach ($uncoveredLessons as $lesson) {
    if ((int)$lesson['timetable_id'] === $selectedLessonId) {
        $selectedLesson = $lesson;
        break;
    }
}
if (!$selectedLesson && !empty($uncoveredLessons)) {
    $selectedLesson = $uncoveredLessons[0];
    $selectedLessonId = (int)$selectedLesson['timetable_id'];
}

$highlightStaffId = isset($_GET['highlight_staff']) ? (int)$_GET['highlight_staff'] : 0;

// 5. Fetch active teachers not absent today
$teachersStmt = $pdo->query("
    SELECT s.staff_id, s.first_Name, s.last_name, s.subject, s.hours
    FROM Staff s
    WHERE s.is_active = 1
      AND s.role = 'Teacher'
      AND s.staff_id NOT IN (SELECT staff_id FROM Absences WHERE date = CURRENT_DATE)
");
$rawTeachers = $teachersStmt->fetchAll();

$rankedTeachers = [];
foreach ($rawTeachers as $teacher) {
    $compatScore = 50;
    $clashStatus = 'None';
    $hasClash = false;

    if ($selectedLesson) {
        if (strcasecmp(trim($teacher['subject']), trim($selectedLesson['subject'])) === 0) {
            $compatScore += 35;
        }
        $compatScore += min((int)$teacher['hours'], 15);

        $ttClash = $pdo->prepare("SELECT timetable_id FROM Timetable WHERE staff_id = ? AND day_of_week = ? AND period = ?");
        $ttClash->execute([$teacher['staff_id'], $activeDay, $selectedLesson['period']]);

        $alClash = $pdo->prepare("
            SELECT al.allocation_id 
            FROM Allocation al
            INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
            WHERE al.staff_id = ? AND al.date = CURRENT_DATE AND t.period = ?
        ");
        $alClash->execute([$teacher['staff_id'], $selectedLesson['period']]);

        if ($ttClash->fetch() || $alClash->fetch()) {
            $clashStatus = "P" . $selectedLesson['period'] . " Busy";
            $hasClash = true;
        }
    }

    $teacher['compatibility'] = min($compatScore, 100);
    $teacher['clash_status'] = $clashStatus;
    $teacher['has_clash'] = $hasClash;
    $teacher['is_highlighted'] = ((int)$teacher['staff_id'] === $highlightStaffId);
    $rankedTeachers[] = $teacher;
}

usort($rankedTeachers, function ($a, $b) {
    if ($a['is_highlighted'] !== $b['is_highlighted']) {
        return $b['is_highlighted'] <=> $a['is_highlighted'];
    }
    if ($a['has_clash'] !== $b['has_clash']) {
        return $a['has_clash'] <=> $b['has_clash'];
    }
    return $b['compatibility'] <=> $a['compatibility'];
});

// Active teaching staff for the Cover Supervisor absence modal
$allActiveStaff = [];
if ($isCoverSupervisor) {
    $allActiveStaff = $pdo->query("
        SELECT staff_id, first_Name, last_name, subject
        FROM Staff
        WHERE is_active = 1 AND role = 'Teacher'
        ORDER BY first_Name ASC, last_name ASC
    ")->fetchAll();
}

function getUrgencyBadge(int $period): array {
    if ($period <= 2) {
        return ['label' => 'Urgent', 'class' => 'urgency-urgent'];
    } elseif ($period <= 4) {
        return ['label' => 'Medium', 'class' => 'urgency-medium'];
    } else {
        return ['label' => 'Good', 'class' => 'urgency-good'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Cover - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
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
                <a href="#" class="nav-link">
                    <img src="../assets/Folder-256.png" alt="Resources" class="nav-icon">
                    <span class="nav-text">Resources</span>
                </a>
                <a href="#" class="nav-link">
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
            
            <!-- Top Header -->
            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" id="teacherSearch" data-filter-target="#teachersTable" placeholder="Search...">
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

                    <a href="logout.php" class="header-icon-link" title="Log Out">
                        <img src="../assets/orange_profile.png" alt="Profile" class="header-icon">
                    </a>
                </div>
            </header>

            <!-- Greeting Banner + Urgency Key -->
            <section class="welcome-banner allocate-banner">
                <div>
                    <h1>Hello <?= htmlspecialchars($_SESSION['user_name']); ?>!</h1>
                </div>
                <div class="banner-controls-row">
                    <div class="urgency-key-group">
                        <img src="../assets/key.png" alt="Urgency Key" class="key-icon-img">
                        <span class="urgency-pill urgency-urgent">Urgent</span>
                        <span class="urgency-pill urgency-medium">Medium</span>
                        <span class="urgency-pill urgency-good">Good</span>
                    </div>
                    <?php if ($isCoverSupervisor): ?>
                        <button type="button" class="btn-new-issue" data-open-absence-modal>+ New Issue</button>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($successMsg): ?>
                <div class="alert-banner alert-success"><?= htmlspecialchars($successMsg) ?></div>
            <?php endif; ?>

            <?php if ($errorMsg): ?>
                <div class="alert-banner alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <!-- Two-Column Allocation Split -->
            <section class="allocate-grid">
                
                <!-- Left Card: Uncovered Lessons -->
                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Uncovered Lessons (<?= htmlspecialchars($activeDay) ?>)</h2>
                        <span class="panel-subtext"><?= count($uncoveredLessons) ?> remaining today</span>
                    </div>

                    <?php if (empty($uncoveredLessons)): ?>
                        <div class="empty-state">All lessons for today are covered!</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Lesson</th>
                                        <th>Year group</th>
                                        <th>Urgency</th>
                                        <th>Period</th>
                                        <th>Room</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($uncoveredLessons as $lesson): 
                                        $urgency = getUrgencyBadge((int)$lesson['period']);
                                        $isSelected = ((int)$lesson['timetable_id'] === $selectedLessonId);
                                        $rowHref = 'allocate.php?lesson_id=' . (int)$lesson['timetable_id'] . ($highlightStaffId ? '&highlight_staff=' . $highlightStaffId : '');
                                    ?>
                                        <tr class="lesson-row <?= $isSelected ? 'active-lesson-row' : '' ?>" data-href="<?= htmlspecialchars($rowHref) ?>">
                                            <td>
                                                <strong><?= htmlspecialchars($lesson['subject']) ?></strong>
                                                <div class="sub-detail">Absent: <?= htmlspecialchars(trim($lesson['first_Name'] . ' ' . $lesson['last_name'])) ?></div>
                                            </td>
                                            <td><?= htmlspecialchars($lesson['year_group']) ?></td>
                                            <td><span class="urgency-pill <?= $urgency['class'] ?>"><?= $urgency['label'] ?></span></td>
                                            <td>P<?= (int)$lesson['period'] ?></td>
                                            <td><?= htmlspecialchars($lesson['Room']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Right Card: Available Teachers -->
                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Available teachers</h2>
                        <?php if ($selectedLesson): ?>
                            <span class="panel-subtext">
                                Matching for <strong>P<?= (int)$selectedLesson['period'] ?> <?= htmlspecialchars($selectedLesson['subject']) ?></strong>
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="table-responsive">
                        <table class="data-table" id="teachersTable">
                            <thead>
                                <tr>
                                    <th>Teachers</th>
                                    <th>Compatibility</th>
                                    <th>Clashes</th>
                                    <th>Allocate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rankedTeachers as $teacher): 
                                    $score = $teacher['compatibility'];
                                    $badgeClass = $score >= 80 ? 'compat-high' : ($score >= 60 ? 'compat-med' : 'compat-low');
                                ?>
                                    <tr class="<?= $teacher['is_highlighted'] ? 'highlighted-teacher-row' : '' ?>">
                                        <td>
                                            <strong><?= htmlspecialchars(trim($teacher['first_Name'] . ' ' . $teacher['last_name'])) ?></strong>
                                            <div class="sub-detail"><?= htmlspecialchars($teacher['subject']) ?> &bull; <?= (int)$teacher['hours'] ?>h left</div>
                                        </td>
                                        <td>
                                            <span class="compat-badge <?= $badgeClass ?>"><?= $score ?>%</span>
                                        </td>
                                        <td>
                                            <span class="<?= $teacher['has_clash'] ? 'clash-warning' : 'clash-none' ?>">
                                                <?= htmlspecialchars($teacher['clash_status']) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($selectedLesson && !$teacher['has_clash']): ?>
                                                <form method="POST" action="allocate.php" class="inline-form">
                                                    <input type="hidden" name="timetable_id" value="<?= (int)$selectedLesson['timetable_id'] ?>">
                                                    <input type="hidden" name="cover_staff_id" value="<?= (int)$teacher['staff_id'] ?>">
                                                    <button type="submit" name="allocate_submit" class="btn-allocate">Allocate</button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" class="btn-allocate btn-disabled" disabled>
                                                    <?= $teacher['has_clash'] ? 'Clash' : 'Allocate' ?>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </section>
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
                <form method="POST" action="allocate.php" class="modal-body">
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

                    <div class="modal-footer">
                        <button type="button" class="btn-modal-cancel" id="cancelAbsenceModal">Cancel</button>
                        <button type="submit" name="log_absence_submit" class="btn-modal-submit">Log Absence</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <script src="script.js?v=8"></script>
</body>
</html>