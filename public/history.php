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

if (!$isTeacher) {
    header("Location: index.php");
    exit;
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

$historyStmt = $pdo->prepare("
    SELECT 
        al.allocation_id,
        al.date,
        al.status,
        al.acknowledged_at,
        al.completed_at,
        t.period,
        t.Room,
        t.subject,
        COALESCE(t.year_group, 'Y9') AS year_group,
        t.class_code,
        ab.first_Name AS absent_first,
        ab.last_name AS absent_last
    FROM Allocation al
    INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
    INNER JOIN Staff ab ON t.staff_id = ab.staff_id
    WHERE al.staff_id = ?
    ORDER BY al.date DESC, t.period ASC, al.allocation_id DESC
");
$historyStmt->execute([$currentStaffId]);
$coverHistory = $historyStmt->fetchAll();

$completedTotal = 0;
$acknowledgedTotal = 0;
$assignedTotal = 0;

foreach ($coverHistory as $item) {
    $st = $item['status'] ?? 'Assigned';
    if ($st === 'Completed') {
        $completedTotal++;
    } elseif ($st === 'Acknowledged') {
        $acknowledgedTotal++;
    } else {
        $assignedTotal++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Cover History - Hivemind ED</title>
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
                <a href="timetable.php" class="nav-link">
                    <img src="../assets/Calendar-Date-04-256.png" alt="Timetable" class="nav-icon">
                    <span class="nav-text">Timetable</span>
                </a>
                <a href="history.php" class="nav-link active">
                    <img src="../assets/history.png" alt="History" class="nav-icon">
                    <span class="nav-text">History</span>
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
                        <input type="text" id="historySearch" data-filter-target="#teacherHistoryTable" placeholder="Search cover history by subject, room, date...">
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
                    <h1>My Cover History</h1>
                    <p>Full log of cover lessons assigned to <?= htmlspecialchars(trim($_SESSION['user_name'])) ?></p>
                </div>
                <div class="banner-controls-row">
                    <a href="index.php" class="btn-allocate">Back to Dashboard</a>
                </div>
            </section>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-title">Total Cover Lessons</span>
                    <span class="stat-value"><?= count($coverHistory) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Completed</span>
                    <span class="stat-value"><?= $completedTotal ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Acknowledged</span>
                    <span class="stat-value"><?= $acknowledgedTotal ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Pending Action</span>
                    <span class="stat-value"><?= $assignedTotal ?></span>
                </div>
            </section>

            <section class="panel-card">
                <div class="panel-header">
                    <h2>Assigned Cover Log</h2>
                    <span class="panel-subtext"><?= count($coverHistory) ?> record(s)</span>
                </div>

                <?php if (empty($coverHistory)): ?>
                    <div class="empty-state">No cover allocations have been assigned to you yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table" id="teacherHistoryTable">
                            <thead>
                                <tr>
                                    <th>DATE</th>
                                    <th>PERIOD</th>
                                    <th>SUBJECT &amp; CLASS</th>
                                    <th>ROOM</th>
                                    <th>COVERING FOR</th>
                                    <th>STATUS</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($coverHistory as $row): 
                                    $st = $row['status'] ?? 'Assigned';
                                    $statusClass = $st === 'Completed'
                                        ? 'status-covered'
                                        : ($st === 'Acknowledged' ? 'status-acknowledged' : 'status-assigned');
                                    $absentName = trim($row['absent_first'] . ' ' . $row['absent_last']);
                                ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars(date('D, d M Y', strtotime($row['date']))) ?></strong></td>
                                        <td><strong>P<?= (int)$row['period'] ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($row['subject']) ?> (<?= htmlspecialchars($row['year_group']) ?>)</strong>
                                            <?php if (!empty($row['class_code'])): ?>
                                                <div class="sub-detail"><?= htmlspecialchars($row['class_code']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($row['Room']) ?></td>
                                        <td><?= htmlspecialchars($absentName) ?></td>
                                        <td>
                                            <span class="<?= $statusClass ?>"><?= htmlspecialchars($st) ?></span>
                                            <?php if (!empty($row['completed_at'])): ?>
                                                <div class="sub-detail">Done <?= htmlspecialchars(date('H:i', strtotime($row['completed_at']))) ?></div>
                                            <?php elseif (!empty($row['acknowledged_at'])): ?>
                                                <div class="sub-detail">Ack <?= htmlspecialchars(date('H:i', strtotime($row['acknowledged_at']))) ?></div>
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