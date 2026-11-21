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

$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
$todayName = date('l');
$activeDay = in_array($todayName, $validDays, true) ? $todayName : 'Monday';

$selectedDay = $_GET['day'] ?? $activeDay;
if (!in_array($selectedDay, $validDays, true)) {
    $selectedDay = $activeDay;
}

$selectedSubject = trim($_GET['subject'] ?? '');
$selectedPeriod = isset($_GET['period']) && $_GET['period'] !== '' ? (int)$_GET['period'] : 0;
if ($selectedPeriod < 1 || $selectedPeriod > 6) {
    $selectedPeriod = 0;
}

// 1. Notifications strictly for the logged-in staff member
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

// 2. Distinct subjects for filter dropdown
$subjectsList = $pdo->query("
    SELECT DISTINCT subject
    FROM Timetable
    ORDER BY subject ASC
")->fetchAll(PDO::FETCH_COLUMN);

// 3. Query timetable slots for selected day, department, and period
$sql = "
    SELECT 
        t.timetable_id,
        t.day_of_week,
        t.period,
        t.Room,
        t.subject,
        t.year_group,
        t.class_code,
        s.staff_id,
        s.first_Name,
        s.last_name,
        a.absence_id,
        al.allocation_id,
        al.status AS allocation_status,
        cs.first_Name AS cover_first,
        cs.last_name AS cover_last
    FROM Timetable t
    INNER JOIN Staff s ON t.staff_id = s.staff_id
    LEFT JOIN Absences a ON t.staff_id = a.staff_id AND a.date = CURRENT_DATE
    LEFT JOIN Allocation al ON t.timetable_id = al.timetable_id AND al.date = CURRENT_DATE
    LEFT JOIN Staff cs ON al.staff_id = cs.staff_id
    WHERE t.day_of_week = ?
";

$params = [$selectedDay];

if ($selectedSubject !== '') {
    $sql .= " AND t.subject = ?";
    $params[] = $selectedSubject;
}

if ($selectedPeriod > 0) {
    $sql .= " AND t.period = ?";
    $params[] = $selectedPeriod;
}

$sql .= " ORDER BY t.period ASC, s.first_Name ASC";

$ttStmt = $pdo->prepare($sql);
$ttStmt->execute($params);
$timetableRows = $ttStmt->fetchAll();

// 4. Summary stats for the selected day/filter
$distinctTeachers = [];
$coveredTodayOnView = 0;

foreach ($timetableRows as $r) {
    $distinctTeachers[(int)$r['staff_id']] = true;
    if ($selectedDay === $activeDay && $r['allocation_id']) {
        $coveredTodayOnView++;
    }
}

$initialPageSize = 15;
$totalRowsCount = count($timetableRows);
$initialVisibleCount = min($initialPageSize, $totalRowsCount);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Timetable - Hivemind ED</title>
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
                <?php if (!$isTeacher): ?>
                    <a href="allocate.php" class="nav-link">
                        <img src="../assets/User-Add-256.png" alt="Assign Cover" class="nav-icon">
                        <span class="nav-text">Assign cover</span>
                    </a>
                <?php endif; ?>
                <a href="timetable.php" class="nav-link active">
                    <img src="../assets/Calendar-Date-04-256.png" alt="Timetable" class="nav-icon">
                    <span class="nav-text">Timetable</span>
                </a>
                <?php if ($isTeacher): ?>
                    <a href="history.php" class="nav-link">
                        <img src="../assets/history.png" alt="History" class="nav-icon">
                        <span class="nav-text">History</span>
                    </a>
                <?php endif; ?>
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
                        <input type="text" id="timetableSearch" data-filter-target="#timetableGridTable" placeholder="Filter teacher, class, room...">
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

            <!-- Banner + Day / Period / Department Filters -->
            <section class="welcome-banner allocate-banner">
                <div>
                    <h1>School Timetable</h1>
                    <p>Showing <?= htmlspecialchars($selectedDay) ?><?= $selectedPeriod > 0 ? ' &bull; Period ' . $selectedPeriod : '' ?> schedule<?= $selectedDay === $activeDay ? ' (Active Today)' : '' ?></p>
                </div>

                <form method="GET" action="timetable.php" class="banner-controls-row">
                    <div class="urgency-key-group">
                        <?php foreach ($validDays as $dayOption): 
                            $dayQuery = ['day' => $dayOption];
                            if ($selectedSubject !== '') {
                                $dayQuery['subject'] = $selectedSubject;
                            }
                            if ($selectedPeriod > 0) {
                                $dayQuery['period'] = $selectedPeriod;
                            }
                            $dayUrl = 'timetable.php?' . http_build_query($dayQuery);
                            $isCurrentDay = ($dayOption === $selectedDay);
                        ?>
                            <a href="<?= htmlspecialchars($dayUrl) ?>" class="btn-allocate <?= $isCurrentDay ? '' : 'btn-disabled' ?>">
                                <?= htmlspecialchars(substr($dayOption, 0, 3)) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <div class="urgency-key-group">
                        <input type="hidden" name="day" value="<?= htmlspecialchars($selectedDay) ?>">

                        <select name="period" class="module-dropdown" onchange="this.form.submit()" aria-label="Filter by Period">
                            <option value="">All Periods (P1–P6)</option>
                            <?php for ($p = 1; $p <= 6; $p++): ?>
                                <option value="<?= $p ?>" <?= $selectedPeriod === $p ? 'selected' : '' ?>>
                                    Period <?= $p ?> (P<?= $p ?>)
                                </option>
                            <?php endfor; ?>
                        </select>

                        <select name="subject" class="module-dropdown" onchange="this.form.submit()" aria-label="Filter by Subject">
                            <option value="">All Departments (<?= count($subjectsList) ?>)</option>
                            <?php foreach ($subjectsList as $subj): ?>
                                <option value="<?= htmlspecialchars($subj) ?>" <?= $selectedSubject === $subj ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($subj) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
            </section>

            <!-- 4 Stat Cards -->
            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-title">Selected Day</span>
                    <span class="stat-value"><?= htmlspecialchars($selectedDay) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Scheduled Lessons</span>
                    <span class="stat-value"><?= $totalRowsCount ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Teaching Staff</span>
                    <span class="stat-value"><?= count($distinctTeachers) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Covered Today</span>
                    <span class="stat-value"><?= $selectedDay === $activeDay ? $coveredTodayOnView : '—' ?></span>
                </div>
            </section>

            <!-- Full-Width Timetable Panel -->
            <section class="panel-card">
                <div class="panel-header">
                    <h2><?= htmlspecialchars($selectedDay) ?> <?= $selectedPeriod > 0 ? 'Period ' . $selectedPeriod : 'Periods (P1 &ndash; P6)' ?></h2>
                    <span class="panel-subtext"><?= $totalRowsCount ?> lessons found</span>
                </div>

                <?php if (empty($timetableRows)): ?>
                    <div class="empty-state">No lessons scheduled for this filter.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table" id="timetableGridTable">
                            <thead>
                                <tr>
                                    <th>PERIOD</th>
                                    <th>TEACHER</th>
                                    <th>SUBJECT &amp; CLASS</th>
                                    <th>YEAR GROUP</th>
                                    <th>ROOM</th>
                                    <th>STATUS</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($timetableRows as $idx => $row): 
                                    $teacherName = trim($row['first_Name'] . ' ' . $row['last_name']);
                                    $coverTeacherName = trim(($row['cover_first'] ?? '') . ' ' . ($row['cover_last'] ?? ''));
                                    $isHiddenInitially = ($idx >= $initialPageSize);
                                ?>
                                    <tr class="<?= $isHiddenInitially ? 'tt-row-hidden' : '' ?>" data-row-index="<?= $idx ?>">
                                        <td><strong>P<?= (int)$row['period'] ?></strong></td>
                                        <td><strong><?= htmlspecialchars($teacherName) ?></strong></td>
                                        <td>
                                            <strong><?= htmlspecialchars($row['subject']) ?></strong>
                                            <?php if (!empty($row['class_code'])): ?>
                                                <div class="sub-detail"><?= htmlspecialchars($row['class_code']) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($row['year_group']) ?></td>
                                        <td><?= htmlspecialchars($row['Room']) ?></td>
                                        <td>
                                            <?php if ($selectedDay === $activeDay && $row['allocation_id']): ?>
                                                <span class="status-covered"><?= htmlspecialchars($row['allocation_status'] ?? 'Covered') ?> (<?= htmlspecialchars($coverTeacherName) ?>)</span>
                                            <?php elseif ($selectedDay === $activeDay && $row['absence_id']): ?>
                                                <?php if (!$isTeacher): ?>
                                                    <a href="allocate.php?lesson_id=<?= (int)$row['timetable_id'] ?>" class="status-uncovered">Needs Cover</a>
                                                <?php else: ?>
                                                    <span class="status-uncovered">Needs Cover</span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="clash-none">Scheduled</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($totalRowsCount > $initialPageSize): ?>
                        <div class="pagination-bar" id="ttPaginationBar">
                            <span class="pagination-info">
                                Showing <strong id="ttShownCount"><?= $initialVisibleCount ?></strong> of <strong><?= $totalRowsCount ?></strong> lessons
                            </span>
                            <div class="pagination-actions">
                                <button type="button" class="btn-allocate" id="ttShowMoreBtn">Show More (+<?= min($initialPageSize, $totalRowsCount - $initialVisibleCount) ?>)</button>
                                <button type="button" class="btn-secondary-pill" id="ttShowAllBtn">Show All (<?= $totalRowsCount ?>)</button>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

        </main>
    </div>

    <script src="script.js?v=8"></script>
    <script>
        (function () {
            const pageSize = <?= (int)$initialPageSize ?>;
            const table = document.getElementById('timetableGridTable');
            const paginationBar = document.getElementById('ttPaginationBar');
            const shownCountEl = document.getElementById('ttShownCount');
            const showMoreBtn = document.getElementById('ttShowMoreBtn');
            const showAllBtn = document.getElementById('ttShowAllBtn');
            const searchInput = document.getElementById('timetableSearch');

            if (!table) return;

            const rows = Array.from(table.querySelectorAll('tbody tr'));
            let visibleLimit = pageSize;

            function applyPagination() {
                const total = rows.length;
                rows.forEach(function (row, index) {
                    if (index < visibleLimit) {
                        row.classList.remove('tt-row-hidden');
                    } else {
                        row.classList.add('tt-row-hidden');
                    }
                });

                const currentShown = Math.min(visibleLimit, total);
                if (shownCountEl) {
                    shownCountEl.textContent = currentShown;
                }

                if (paginationBar) {
                    if (currentShown >= total) {
                        paginationBar.style.display = 'none';
                    } else {
                        paginationBar.style.display = 'flex';
                        const nextBatch = Math.min(pageSize, total - currentShown);
                        if (showMoreBtn) {
                            showMoreBtn.textContent = 'Show More (+' + nextBatch + ')';
                        }
                    }
                }
            }

            if (showMoreBtn) {
                showMoreBtn.addEventListener('click', function () {
                    visibleLimit += pageSize;
                    applyPagination();
                });
            }

            if (showAllBtn) {
                showAllBtn.addEventListener('click', function () {
                    visibleLimit = rows.length;
                    applyPagination();
                });
            }

            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    const query = searchInput.value.trim();
                    if (query !== '') {
                        rows.forEach(function (row) {
                            row.classList.remove('tt-row-hidden');
                        });
                        if (paginationBar) {
                            paginationBar.style.display = 'none';
                        }
                    } else {
                        applyPagination();
                    }
                });
            }
        })();
    </script>
</body>
</html>