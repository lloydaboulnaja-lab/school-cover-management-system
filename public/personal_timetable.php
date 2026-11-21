<?php
require_once '../config/db.php';

$token = trim($_GET['token'] ?? '');
$teacher = null;

if ($token !== '') {
    try {
        $stmt = $pdo->prepare("
            SELECT staff_id, first_Name, last_name, email, subject, role, hours
            FROM Staff
            WHERE calendar_token = ? AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $teacher = $stmt->fetch();
    } catch (PDOException $e) {
        $teacher = null;
    }
}

$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$todayName = date('l');
$activeDay = in_array($todayName, $validDays, true) ? $todayName : 'Monday';

$lessonsByDay = [];
$todayCover = [];
$totalWeeklyLessons = 0;

if ($teacher) {
    $sid = (int)$teacher['staff_id'];

    $ttStmt = $pdo->prepare("
        SELECT day_of_week, period, Room, subject, year_group, class_code
        FROM Timetable
        WHERE staff_id = ?
        ORDER BY FIELD(day_of_week, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'), period ASC
    ");
    $ttStmt->execute([$sid]);
    foreach ($ttStmt->fetchAll() as $row) {
        $lessonsByDay[$row['day_of_week']][] = $row;
        $totalWeeklyLessons++;
    }

    $covStmt = $pdo->prepare("
        SELECT 
            al.status,
            t.period,
            t.Room,
            t.subject,
            COALESCE(t.year_group, 'Y9') AS year_group,
            ab.first_Name AS absent_first,
            ab.last_name AS absent_last
        FROM Allocation al
        INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
        INNER JOIN Staff ab ON t.staff_id = ab.staff_id
        WHERE al.staff_id = ? AND al.date = CURRENT_DATE
        ORDER BY t.period ASC
    ");
    $covStmt->execute([$sid]);
    $todayCover = $covStmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Personal Timetable - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
</head>
<body>
    <div class="dashboard-wrapper">

        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

        <!-- Sidebar -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-header">
                <a href="login.php" class="logo-box">
                    <img src="../assets/logo.png" alt="Hive Mind" class="logo-full">
                    <img src="../assets/hm_logo.png" alt="App Icon" class="logo-icon">
                </a>
            </div>

            <nav class="sidebar-nav">
                <a href="login.php" class="nav-link">
                    <img src="../assets/House-256.png" alt="Sign In" class="nav-icon">
                    <span class="nav-text">Full Portal Login</span>
                </a>
                <?php if ($teacher): ?>
                    <a href="personal_timetable.php?token=<?= urlencode($token) ?>" class="nav-link active">
                        <img src="../assets/Calendar-Date-04-256.png" alt="My Schedule" class="nav-icon">
                        <span class="nav-text">My Schedule</span>
                    </a>
                <?php endif; ?>
            </nav>

            <?php if ($teacher): ?>
                <div class="user-profile">
                    <img src="../assets/User-Profile-256.png" alt="Avatar" class="avatar-icon">
                    <div class="user-details">
                        <span class="username"><?= htmlspecialchars(trim($teacher['first_Name'] . ' ' . $teacher['last_name'])); ?></span>
                        <span class="role-badge">Personal Link</span>
                    </div>
                </div>
            <?php endif; ?>
        </aside>

        <!-- Main Content -->
        <main class="main-content">
            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" id="personalSearch" placeholder="Personal Read-Only Timetable" readonly>
                    </div>
                </div>

                <div class="header-actions">
                    <button type="button" class="header-action-btn" id="themeToggle" title="Theme: System Default">
                        <img src="../assets/sun.png" alt="Theme" class="header-action-icon" id="themeIcon">
                        <span class="theme-mode-badge" id="themeModeBadge">A</span>
                    </button>

                    <a href="login.php" class="btn-allocate">Sign In</a>
                </div>
            </header>

            <?php if (!$teacher): ?>
                <section class="welcome-banner">
                    <div>
                        <h1>Invalid Personal Timetable Link</h1>
                        <p>This personal schedule link is invalid or has expired. Sign in to copy your current link.</p>
                    </div>
                    <a href="login.php" class="btn-new-issue">Go to Sign In</a>
                </section>
            <?php else: ?>
                <section class="welcome-banner allocate-banner">
                    <div>
                        <h1><?= htmlspecialchars(trim($teacher['first_Name'] . ' ' . $teacher['last_name'])) ?> &mdash; Personal Timetable</h1>
                        <p><?= htmlspecialchars($teacher['subject']) ?> &bull; Read-Only Mobile &amp; Desktop Schedule</p>
                    </div>
                    <div class="banner-controls-row">
                        <a href="login.php" class="btn-allocate">Open Dashboard to Acknowledge Cover</a>
                    </div>
                </section>

                <section class="stats-grid">
                    <div class="stat-card">
                        <span class="stat-title">Weekly Lessons</span>
                        <span class="stat-value"><?= $totalWeeklyLessons ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Today (<?= htmlspecialchars($activeDay) ?>)</span>
                        <span class="stat-value"><?= count($lessonsByDay[$activeDay] ?? []) ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Cover Today</span>
                        <span class="stat-value"><?= count($todayCover) ?></span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-title">Cover Hours Left</span>
                        <span class="stat-value"><?= (int)$teacher['hours'] ?></span>
                    </div>
                </section>

                <?php if (!empty($todayCover)): ?>
                    <section class="panel-card" style="margin-bottom: 24px;">
                        <div class="panel-header">
                            <h2>Assigned Cover Today (<?= htmlspecialchars(date('d M Y')) ?>)</h2>
                            <span class="panel-subtext">Sign in to acknowledge or mark completed</span>
                        </div>
                        <div class="table-responsive">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>PERIOD</th>
                                        <th>SUBJECT</th>
                                        <th>ROOM</th>
                                        <th>COVERING FOR</th>
                                        <th>STATUS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($todayCover as $tc): ?>
                                        <tr>
                                            <td><strong>P<?= (int)$tc['period'] ?></strong></td>
                                            <td><strong><?= htmlspecialchars($tc['subject']) ?> (<?= htmlspecialchars($tc['year_group']) ?>)</strong></td>
                                            <td><?= htmlspecialchars($tc['Room']) ?></td>
                                            <td><?= htmlspecialchars(trim($tc['absent_first'] . ' ' . $tc['absent_last'])) ?></td>
                                            <td><span class="status-assigned"><?= htmlspecialchars($tc['status']) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>

                <section class="panel-card">
                    <div class="panel-header">
                        <h2>Weekly Schedule (Monday &ndash; Friday)</h2>
                        <span class="panel-subtext"><?= $totalWeeklyLessons ?> total lessons</span>
                    </div>

                    <?php foreach ($validDays as $dayName): 
                        $dayItems = $lessonsByDay[$dayName] ?? [];
                    ?>
                        <div class="day-section-block">
                            <h3 class="day-section-heading">
                                <?= htmlspecialchars($dayName) ?>
                                <?php if ($dayName === $activeDay): ?>
                                    <span class="status-covered">Today</span>
                                <?php endif; ?>
                            </h3>

                            <?php if (empty($dayItems)): ?>
                                <div class="empty-state">No scheduled classes on <?= htmlspecialchars($dayName) ?>.</div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="data-table">
                                        <thead>
                                            <tr>
                                                <th>PERIOD</th>
                                                <th>SUBJECT &amp; CLASS</th>
                                                <th>YEAR GROUP</th>
                                                <th>ROOM</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($dayItems as $item): ?>
                                                <tr>
                                                    <td><strong>P<?= (int)$item['period'] ?></strong></td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($item['subject']) ?></strong>
                                                        <?php if (!empty($item['class_code'])): ?>
                                                            <div class="sub-detail"><?= htmlspecialchars($item['class_code']) ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= htmlspecialchars($item['year_group']) ?></td>
                                                    <td><?= htmlspecialchars($item['Room']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </section>
            <?php endif; ?>
        </main>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>