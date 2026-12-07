<?php
session_start();
require_once '../config/db.php';

if (!isset($_SESSION['staff_id'])) {
    header("Location: login.php");
    exit;
}

$currentStaffId = (int)$_SESSION['staff_id'];
$userRole = $_SESSION['role'] ?? 'Teacher';
$isSLT = ($userRole === 'SLT Member');

if (!$isSLT) {
    header("Location: index.php");
    exit;
}

try {
    $pdo->exec("ALTER TABLE Absences ADD COLUMN payment DECIMAL(10,2) NOT NULL DEFAULT 0.00");
    $pdo->exec("UPDATE Absences SET payment = 78.24 WHERE payment = 0");
} catch (PDOException $e) {
    // Column already exists
}

try {
    $pdo->exec("ALTER TABLE Allocation ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'Assigned'");
} catch (PDOException $e) {
    // Column already exists
}

$stream = strtolower(trim($_GET['stream'] ?? 'weekly'));
if (!in_array($stream, ['weekly', 'monthly', 'termly'], true)) {
    $stream = 'weekly';
}

$intervalDays = $stream === 'monthly' ? 30 : ($stream === 'termly' ? 90 : 7);
$streamLabel = $stream === 'monthly' ? 'This Month (30 Days)' : ($stream === 'termly' ? 'This Term (90 Days)' : 'This Week (7 Days)');
$shortPeriodLabel = $stream === 'monthly' ? 'this month' : ($stream === 'termly' ? 'this term' : 'this week');

// 1. Fetch Allocation History for selected stream
$allocStmt = $pdo->prepare("
    SELECT 
        al.allocation_id,
        al.date,
        al.status,
        t.period,
        t.subject,
        t.Room,
        COALESCE(t.year_group, 'Y10') AS year_group,
        t.class_code,
        cs.staff_id AS cover_staff_id,
        cs.first_Name AS cover_first,
        cs.last_name AS cover_last,
        cs.subject AS cover_dept,
        ab.first_Name AS absent_first,
        ab.last_name AS absent_last
    FROM Allocation al
    INNER JOIN Timetable t ON al.timetable_id = t.timetable_id
    INNER JOIN Staff cs ON al.staff_id = cs.staff_id
    INNER JOIN Staff ab ON t.staff_id = ab.staff_id
    WHERE al.date >= DATE_SUB(CURRENT_DATE, INTERVAL ? DAY)
    ORDER BY al.date DESC, t.period ASC, al.allocation_id DESC
");
$allocStmt->execute([$intervalDays]);
$allocationRows = $allocStmt->fetchAll();

// 2. CSV Export Handler
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $filename = 'hivemind_slt_cover_report_' . $stream . '_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Allocation ID', 'Date', 'Period', 'Subject', 'Year Group', 'Room', 'Absent Teacher', 'Covering Teacher', 'Department', 'Status']);

    foreach ($allocationRows as $row) {
        fputcsv($output, [
            $row['allocation_id'],
            $row['date'],
            'P' . (int)$row['period'],
            $row['subject'],
            $row['year_group'],
            $row['Room'],
            trim($row['absent_first'] . ' ' . $row['absent_last']),
            trim($row['cover_first'] . ' ' . $row['cover_last']),
            $row['cover_dept'],
            $row['status']
        ]);
    }
    fclose($output);
    exit;
}

// 3. KPI Metrics & Chart Data
$absenceStatsStmt = $pdo->prepare("
    SELECT 
        COUNT(DISTINCT staff_id) AS absent_staff_count,
        COALESCE(SUM(payment), 0) AS total_supply_spend
    FROM Absences
    WHERE date >= DATE_SUB(CURRENT_DATE, INTERVAL ? DAY)
");
$absenceStatsStmt->execute([$intervalDays]);
$absenceStats = $absenceStatsStmt->fetch() ?: ['absent_staff_count' => 0, 'total_supply_spend' => 0];
$absentStaffCount = (int)$absenceStats['absent_staff_count'];
$supplySpending = (float)$absenceStats['total_supply_spend'];

$assignedCount = 0;
$acknowledgedCount = 0;
$completedCount = 0;
$deptDistribution = [];
$dateTrendMap = [];

foreach ($allocationRows as $ar) {
    $st = $ar['status'] ?? 'Assigned';
    if ($st === 'Completed') {
        $completedCount++;
    } elseif ($st === 'Acknowledged') {
        $acknowledgedCount++;
    } else {
        $assignedCount++;
    }

    $dept = $ar['cover_dept'] ?: 'General';
    $deptDistribution[$dept] = ($deptDistribution[$dept] ?? 0) + 1;

    $dKey = date('d M', strtotime($ar['date']));
    $dateTrendMap[$dKey] = ($dateTrendMap[$dKey] ?? 0) + 1;
}

$totalAllocations = count($allocationRows);
$compliantAllocations = $acknowledgedCount + $completedCount;
$complianceRate = $totalAllocations > 0 ? round(($compliantAllocations / $totalAllocations) * 100) : 100;

$equityStmt = $pdo->prepare("
    SELECT 
        s.staff_id,
        s.first_Name,
        s.last_name,
        s.subject,
        s.hours AS hours_remaining,
        COUNT(al.allocation_id) AS periods_covered
    FROM Staff s
    LEFT JOIN Allocation al 
        ON s.staff_id = al.staff_id 
        AND al.date >= DATE_SUB(CURRENT_DATE, INTERVAL ? DAY)
    WHERE s.is_active = 1 AND s.role = 'Teacher'
    GROUP BY s.staff_id, s.first_Name, s.last_name, s.subject, s.hours
    ORDER BY periods_covered DESC, s.first_Name ASC
");
$equityStmt->execute([$intervalDays]);
$teacherEquityRows = $equityStmt->fetchAll();

$coverLoads = array_map(static fn($r) => (int)$r['periods_covered'], $teacherEquityRows);
$equityScore = 100;
if (count($coverLoads) > 1 && array_sum($coverLoads) > 0) {
    $spread = max($coverLoads) - min($coverLoads);
    $equityScore = max(0, min(100, 100 - ($spread * 12)));
}

$hivemindPalette = ['#2F444C', '#FF8C00', '#1C98ED', '#457A00', '#E31919', '#000000'];
$pieSlices = [];
$totalDeptCount = array_sum($deptDistribution);

if ($totalDeptCount > 0) {
    $cumAngle = -90.0;
    $colorIdx = 0;
    foreach ($deptDistribution as $dName => $dCount) {
        $fraction = $dCount / $totalDeptCount;
        $sweep = $fraction * 360.0;
        $startRad = deg2rad($cumAngle);
        $endRad = deg2rad($cumAngle + $sweep);
        $cx = 65;
        $cy = 65;
        $r = 56;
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

$dateTrendMap = array_reverse($dateTrendMap, true);
if (empty($dateTrendMap)) {
    $dateTrendMap = [
        date('d M', strtotime('-3 days')) => 0,
        date('d M', strtotime('-2 days')) => 0,
        date('d M', strtotime('-1 day')) => 0,
        date('d M') => 0
    ];
} elseif (count($dateTrendMap) === 1) {
    $onlyKey = array_key_first($dateTrendMap);
    $onlyVal = $dateTrendMap[$onlyKey];
    $dateTrendMap = [
        date('d M', strtotime('-1 day')) => 0,
        $onlyKey => $onlyVal
    ];
}

$trendLabels = array_keys($dateTrendMap);
$trendValues = array_values($dateTrendMap);
$maxTrendVal = max(max($trendValues), 4);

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SLT Reports &amp; Analytics - Hivemind ED</title>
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
        .reports-charts-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
            margin-bottom: 24px;
        }
        .slt-panel-visual {
            display: flex;
            align-items: center;
            justify-content: space-around;
            gap: 14px;
            min-height: 190px;
        }
        .slt-legend-list {
            display: flex;
            flex-direction: column;
            gap: 7px;
            font-size: 12px;
            font-weight: 600;
            color: var(--text-primary);
        }
        .slt-legend-item {
            display: flex;
            align-items: center;
            gap: 7px;
        }
        .slt-legend-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            flex-shrink: 0;
        }
        .slt-line-svg {
            width: 100%;
            height: 190px;
            display: block;
        }
        @media (max-width: 1100px) {
            .reports-charts-grid {
                grid-template-columns: 1fr;
            }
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
                <a href="reports.php" class="nav-link active">
                    <img src="../assets/reports.png" alt="Reports" class="nav-icon">
                    <span class="nav-text">Reports</span>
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
                        <input type="text" id="reportsSearch" data-filter-target="#reportsHistoryTable" placeholder="Filter allocation history...">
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

            <section class="welcome-banner slt-banner">
                <h1>SLT Cover Analytics &amp; Reports &mdash; <?= htmlspecialchars($streamLabel) ?></h1>
                <div class="slt-banner-bottom">
                    <form method="GET" action="reports.php" class="slt-stream-bar">
                        <label for="streamSelect" class="slt-stream-label">Stream</label>
                        <select name="stream" id="streamSelect" class="slt-select" onchange="this.form.submit()">
                            <option value="weekly" <?= $stream === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                            <option value="monthly" <?= $stream === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                            <option value="termly" <?= $stream === 'termly' ? 'selected' : '' ?>>Termly</option>
                        </select>
                    </form>

                    <a href="reports.php?stream=<?= urlencode($stream) ?>&amp;export=csv" class="btn-export-csv">&#8681; Export CSV</a>
                </div>
            </section>

            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-title">Absent Staff <?= htmlspecialchars($shortPeriodLabel) ?></span>
                    <span class="stat-value"><?= $absentStaffCount ?> Teachers</span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Supply Spending</span>
                    <span class="stat-value">&pound;<?= number_format($supplySpending, 2) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Cover Equity</span>
                    <span class="stat-value"><?= $equityScore ?>%</span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Compliance Rate</span>
                    <span class="stat-value"><?= $complianceRate ?>%</span>
                </div>
            </section>

            <section class="reports-charts-grid">
                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Cover Equity Graphs</h2>
                        <span class="panel-subtext">By Department</span>
                    </div>
                    <div class="slt-panel-visual">
                        <svg width="130" height="130" viewBox="0 0 130 130" aria-label="Cover Equity Chart">
                            <?php if (empty($pieSlices)): ?>
                                <circle cx="65" cy="65" r="56" fill="#E6DFD3" stroke="#2F444C" stroke-width="2" />
                                <text x="65" y="70" text-anchor="middle" font-size="12" font-weight="700" fill="#2F444C">0 Cover</text>
                            <?php else: ?>
                                <?php foreach ($pieSlices as $sl): ?>
                                    <?php if ($sl['is_full']): ?>
                                        <circle cx="65" cy="65" r="56" fill="<?= htmlspecialchars($sl['color']) ?>" />
                                    <?php else: ?>
                                        <path d="<?= htmlspecialchars($sl['d']) ?>" fill="<?= htmlspecialchars($sl['color']) ?>" stroke="#FFFFFF" stroke-width="2" />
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
                                <?php foreach ($pieSlices as $sl): ?>
                                    <div class="slt-legend-item">
                                        <span class="slt-legend-dot" style="background:<?= htmlspecialchars($sl['color']) ?>;"></span>
                                        <span><?= htmlspecialchars($sl['label']) ?>: <?= (int)$sl['count'] ?> (<?= (int)$sl['pct'] ?>%)</span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Compliance</h2>
                        <span class="panel-subtext"><?= $compliantAllocations ?>/<?= $totalAllocations ?> on track</span>
                    </div>
                    <?php
                        $maxBarVal = max($completedCount, $acknowledgedCount, $assignedCount, 1);
                        $hComp = max(8, (int)round(($completedCount / $maxBarVal) * 110));
                        $hAck  = max(8, (int)round(($acknowledgedCount / $maxBarVal) * 110));
                        $hOpen = max(8, (int)round(($assignedCount / $maxBarVal) * 110));
                    ?>
                    <div class="slt-panel-visual">
                        <svg width="175" height="165" viewBox="0 0 180 165" aria-label="Compliance Bar Chart">
                            <line x1="16" y1="135" x2="166" y2="135" stroke="#2F444C" stroke-width="2" />

                            <rect x="28" y="<?= 135 - $hComp ?>" width="30" height="<?= $hComp ?>" rx="4" fill="#457A00" />
                            <text x="43" y="<?= 129 - $hComp ?>" text-anchor="middle" font-size="12" font-weight="700" fill="#2F444C"><?= $completedCount ?></text>
                            <text x="43" y="152" text-anchor="middle" font-size="11" font-weight="600" fill="#2F444C">Done</text>

                            <rect x="76" y="<?= 135 - $hAck ?>" width="30" height="<?= $hAck ?>" rx="4" fill="#1C98ED" />
                            <text x="91" y="<?= 129 - $hAck ?>" text-anchor="middle" font-size="12" font-weight="700" fill="#2F444C"><?= $acknowledgedCount ?></text>
                            <text x="91" y="152" text-anchor="middle" font-size="11" font-weight="600" fill="#2F444C">Ack</text>

                            <rect x="124" y="<?= 135 - $hOpen ?>" width="30" height="<?= $hOpen ?>" rx="4" fill="#E31919" />
                            <text x="139" y="<?= 129 - $hOpen ?>" text-anchor="middle" font-size="12" font-weight="700" fill="#2F444C"><?= $assignedCount ?></text>
                            <text x="139" y="152" text-anchor="middle" font-size="11" font-weight="600" fill="#2F444C">Open</text>
                        </svg>

                        <div class="slt-legend-list">
                            <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#457A00;"></span><span>Completed (<?= $completedCount ?>)</span></div>
                            <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#1C98ED;"></span><span>Acknowledged (<?= $acknowledgedCount ?>)</span></div>
                            <div class="slt-legend-item"><span class="slt-legend-dot" style="background:#E31919;"></span><span>Assigned (<?= $assignedCount ?>)</span></div>
                        </div>
                    </div>
                </div>

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Recurring Teacher Use</h2>
                        <span class="panel-subtext">Allocations over time</span>
                    </div>
                    <?php
                        $svgW = 340;
                        $svgH = 190;
                        $padL = 32;
                        $padR = 18;
                        $padT = 20;
                        $padB = 30;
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
                    <svg class="slt-line-svg" viewBox="0 0 <?= $svgW ?> <?= $svgH ?>" preserveAspectRatio="none" aria-label="Recurring Teacher Use Line Chart">
                        <?php for ($g = 0; $g <= 4; $g++):
                            $gy = round($padT + ($plotH * ($g / 4)), 1);
                            $gVal = (int)round($maxTrendVal * (1 - ($g / 4)));
                        ?>
                            <line x1="<?= $padL ?>" y1="<?= $gy ?>" x2="<?= $svgW - $padR ?>" y2="<?= $gy ?>" stroke="#E6DFD3" stroke-width="1" />
                            <text x="<?= $padL - 6 ?>" y="<?= $gy + 4 ?>" text-anchor="end" font-size="10" font-weight="600" fill="#2F444C"><?= $gVal ?></text>
                        <?php endfor; ?>

                        <polygon points="<?= htmlspecialchars($areaPoints) ?>" fill="rgba(255, 140, 0, 0.14)" />
                        <polyline fill="none" stroke="#FF8C00" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="<?= htmlspecialchars($polyPoints) ?>" />

                        <?php foreach ($coords as $pt): ?>
                            <circle cx="<?= $pt['x'] ?>" cy="<?= $pt['y'] ?>" r="4.5" fill="#2F444C" stroke="#FF8C00" stroke-width="2" />
                            <text x="<?= $pt['x'] ?>" y="<?= $pt['y'] - 8 ?>" text-anchor="middle" font-size="10" font-weight="700" fill="#2F444C"><?= (int)$pt['val'] ?></text>
                            <text x="<?= $pt['x'] ?>" y="<?= $svgH - 8 ?>" text-anchor="middle" font-size="10" font-weight="600" fill="#2F444C"><?= htmlspecialchars($pt['lbl']) ?></text>
                        <?php endforeach; ?>
                    </svg>
                </div>
            </section>

            <section class="panels-grid">
                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Allocation History</h2>
                        <span class="panel-subtext"><?= $totalAllocations ?> record(s)</span>
                    </div>

                    <?php if (empty($allocationRows)): ?>
                        <div class="empty-state">No cover allocations recorded in this reporting window.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table" id="reportsHistoryTable">
                                <thead>
                                    <tr>
                                        <th>TEACHER</th>
                                        <th>PERIOD</th>
                                        <th>LESSON</th>
                                        <th>ROOM</th>
                                        <th>Y GROUP</th>
                                        <th>STATUS</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($allocationRows as $row): 
                                        $st = $row['status'] ?? 'Assigned';
                                        $stClass = $st === 'Completed'
                                            ? 'status-covered'
                                            : ($st === 'Acknowledged' ? 'status-acknowledged' : 'status-assigned');
                                    ?>
                                        <tr>
                                            <td>
                                                <strong><?= htmlspecialchars(trim($row['cover_first'] . ' ' . $row['cover_last'])) ?></strong>
                                                <div class="sub-detail"><?= htmlspecialchars(date('d M Y', strtotime($row['date']))) ?></div>
                                            </td>
                                            <td><strong>P<?= (int)$row['period'] ?></strong></td>
                                            <td><?= htmlspecialchars($row['subject']) ?></td>
                                            <td><?= htmlspecialchars($row['Room']) ?></td>
                                            <td><?= htmlspecialchars($row['year_group']) ?></td>
                                            <td><span class="<?= $stClass ?>"><?= htmlspecialchars($st) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Teacher Cover Workload</h2>
                        <span class="panel-subtext">Periods covered vs. quota</span>
                    </div>

                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>TEACHER</th>
                                    <th>DEPARTMENT</th>
                                    <th>COVERED</th>
                                    <th>HOURS LEFT</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teacherEquityRows as $eq): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars(trim($eq['first_Name'] . ' ' . $eq['last_name'])) ?></strong></td>
                                        <td><?= htmlspecialchars($eq['subject']) ?></td>
                                        <td><span class="status-assigned"><?= (int)$eq['periods_covered'] ?> period(s)</span></td>
                                        <td><?= (int)$eq['hours_remaining'] ?> hrs</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

        </main>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>