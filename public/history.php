<?php
session_start();
require_once '../config/db.php';

if (!isset($_SESSION['staff_id'])) {
    header("Location: login.php");
    exit;
}

$currentStaffId = (int)$_SESSION['staff_id'];
$userRole = $_SESSION['role'] ?? 'Teacher';
$isTeacher = ($userRole === 'Teacher');

$successMsg = '';
$errorMsg = '';

// Handle Acknowledge / Complete actions directly from History
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cover_action'], $_POST['allocation_id']) && $isTeacher) {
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

    if ($allocRow) {
        $teacherDisplay = trim($_SESSION['user_name'] ?? 'Teacher');
        $lessonSummary = "P" . (int)$allocRow['period'] . " " . $allocRow['subject'] . " (" . $allocRow['year_group'] . ") in " . $allocRow['Room'];
        $supervisors = $pdo->query("SELECT staff_id FROM Staff WHERE role = 'Cover Supervisor' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        $notifInsert = $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)");

        if ($action === 'acknowledge' && $allocRow['status'] === 'Assigned') {
            $pdo->prepare("UPDATE Allocation SET status = 'Acknowledged', acknowledged_at = NOW() WHERE allocation_id = ? AND staff_id = ?")
                ->execute([$allocationId, $currentStaffId]);
            $msg = $teacherDisplay . " acknowledged cover for " . $lessonSummary . ".";
            foreach ($supervisors as $supId) {
                $notifInsert->execute([(int)$supId, $msg]);
            }
            $successMsg = "Cover acknowledged for " . $lessonSummary . ".";
        } elseif ($action === 'complete' && in_array($allocRow['status'], ['Assigned', 'Acknowledged'], true)) {
            $pdo->prepare("UPDATE Allocation SET status = 'Completed', acknowledged_at = COALESCE(acknowledged_at, NOW()), completed_at = NOW() WHERE allocation_id = ? AND staff_id = ?")
                ->execute([$allocationId, $currentStaffId]);
            $msg = $teacherDisplay . " marked cover as completed for " . $lessonSummary . ".";
            foreach ($supervisors as $supId) {
                $notifInsert->execute([(int)$supId, $msg]);
            }
            $successMsg = "Cover marked as completed for " . $lessonSummary . ".";
        }
    }
}

// Notifications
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

// Remaining hours
$hoursStmt = $pdo->prepare("SELECT hours FROM Staff WHERE staff_id = ? LIMIT 1");
$hoursStmt->execute([$currentStaffId]);
$hoursLeft = (int)$hoursStmt->fetchColumn();

// Full cover allocation history for this teacher
$histStmt = $pdo->prepare("
    SELECT 
        al.allocation_id,
        al.date,
        al.status,
        t.period,
        t.subject,
        COALESCE(t.year_group, 'Y9') AS year_group,
        t.class_code,
        t.Room,
        ab.first_Name AS absent_first,
        ab.last_name AS absent_last
    FROM Allocation al
    INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
    INNER JOIN Staff ab ON t.staff_id = ab.staff_id
    WHERE al.staff_id = ?
    ORDER BY al.date DESC, t.period ASC
");
$histStmt->execute([$currentStaffId]);
$historyRows = $histStmt->fetchAll();

$acknowledgedTotal = 0;
$completedTotal = 0;
foreach ($historyRows as $hr) {
    if ($hr['status'] === 'Acknowledged') {
        $acknowledgedTotal++;
    } elseif ($hr['status'] === 'Completed') {
        $completedTotal++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cover History - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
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
                <?php if (!$isTeacher): ?>
                    <a href="allocate.php" class="nav-link">
                        <img src="../assets/User-Add-256.png" alt="Assign Cover" class="nav-icon">
                        <span class="nav-text">Assign cover</span>
                    </a>
                <?php endif; ?>
                <a href="timetable.php" class="nav-link">
                    <img src="../assets/Calendar-Date-04-256.png" alt="Timetable" class="nav-icon">
                    <span class="nav-text">Timetable</span>
                </a>
                <a href="history.php" class="nav-link active">
    <img src="../assets/history.png" alt="History" class="nav-icon">
    <span class="nav-text">History</span>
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

        <main class="main-content">
            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" id="historySearch" data-filter-target="#historyTable" placeholder="Search history...">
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

            <section class="welcome-banner allocate-banner">
                <div>
                    <h1>Cover History</h1>
                    <p>Record of cover lessons assigned to <?= htmlspecialchars(trim($_SESSION['user_name'])) ?></p>
                </div>
                <div class="banner-controls-row">
                    <a href="index.php" class="btn-allocate">Back to Today</a>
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
                    <span class="stat-title">Total Cover Assigned</span>
                    <span class="stat-value"><?= count($historyRows) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Acknowledged</span>
                    <span class="stat-value"><?= $acknowledgedTotal ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Completed</span>
                    <span class="stat-value"><?= $completedTotal ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Cover Hours Left</span>
                    <span class="stat-value"><?= $hoursLeft ?></span>
                </div>
            </section>

            <section class="panel-card">
                <div class="panel-header">
                    <h2>Allocation Log</h2>
                    <span class="panel-subtext"><?= count($historyRows) ?> record(s)</span>
                </div>

                <?php if (empty($historyRows)): ?>
                    <div class="empty-state">No cover allocations recorded for your account yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table" id="historyTable">
                            <thead>
                                <tr>
                                    <th>DATE</th>
                                    <th>PERIOD</th>
                                    <th>SUBJECT &amp; CLASS</th>
                                    <th>ROOM</th>
                                    <th>COVERED FOR</th>
                                    <th>STATUS</th>
                                    <th>ACTION</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($historyRows as $hr): 
                                    $st = $hr['status'];
                                    $stClass = $st === 'Completed'
                                        ? 'status-covered'
                                        : ($st === 'Acknowledged' ? 'status-acknowledged' : 'status-assigned');
                                ?>
                                    <tr>
                                        <td><?= htmlspecialchars($hr['date']) ?></td>
                                        <td><strong>P<?= (int)$hr['period'] ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($hr['subject']) ?> (<?= htmlspecialchars($hr['year_group']) ?>)</strong>
                                            <?php if (!empty($hr['class_code'])): ?>
                                                <div class="sub-detail"><?= htmlspecialchars($hr['class_code']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($hr['Room']) ?></td>
                                        <td><?= htmlspecialchars(trim($hr['absent_first'] . ' ' . $hr['absent_last'])) ?></td>
                                        <td><span class="<?= $stClass ?>"><?= htmlspecialchars($st) ?></span></td>
                                        <td>
                                            <?php if ($st === 'Assigned'): ?>
                                                <form method="POST" action="history.php" class="inline-form">
                                                    <input type="hidden" name="allocation_id" value="<?= (int)$hr['allocation_id'] ?>">
                                                    <input type="hidden" name="cover_action" value="acknowledge">
                                                    <button type="submit" class="btn-acknowledge">Acknowledge</button>
                                                </form>
                                            <?php elseif ($st === 'Acknowledged'): ?>
                                                <form method="POST" action="history.php" class="inline-form">
                                                    <input type="hidden" name="allocation_id" value="<?= (int)$hr['allocation_id'] ?>">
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
            </section>
        </main>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>