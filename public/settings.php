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

$successMsg = '';
$errorMsg = '';

$userStmt = $pdo->prepare("
    SELECT staff_id, first_Name, last_name, email, subject, role, hours, is_active, password, calendar_token
    FROM Staff
    WHERE staff_id = ?
    LIMIT 1
");
$userStmt->execute([$currentStaffId]);
$staffRecord = $userStmt->fetch();

if (!$staffRecord) {
    session_destroy();
    header("Location: login.php");
    exit;
}

if ($isTeacher && empty($staffRecord['calendar_token'])) {
    $generatedToken = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE Staff SET calendar_token = ? WHERE staff_id = ?")
        ->execute([$generatedToken, $currentStaffId]);
    $staffRecord['calendar_token'] = $generatedToken;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $newFirst = trim($_POST['first_name'] ?? '');
    $newLast = trim($_POST['last_name'] ?? '');

    if ($newFirst === '' || $newLast === '') {
        $errorMsg = "First name and last name cannot be empty.";
    } elseif (mb_strlen($newFirst) > 50 || mb_strlen($newLast) > 50) {
        $errorMsg = "First name and last name must be 50 characters or fewer.";
    } else {
        $updName = $pdo->prepare("
            UPDATE Staff
            SET first_Name = ?, last_name = ?
            WHERE staff_id = ?
        ");
        if ($updName->execute([$newFirst, $newLast, $currentStaffId])) {
            $staffRecord['first_Name'] = $newFirst;
            $staffRecord['last_name'] = $newLast;
            $_SESSION['user_name'] = $newFirst . ' ' . $newLast;
            $successMsg = "Profile name updated to " . $newFirst . " " . $newLast . ".";
        } else {
            $errorMsg = "Unable to update profile name. Please try again.";
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_password'])) {
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $errorMsg = "Please complete all three password fields.";
    } elseif (!password_verify($currentPassword, $staffRecord['password'])) {
        $errorMsg = "Your current password is incorrect.";
    } elseif ($newPassword !== $confirmPassword) {
        $errorMsg = "New password and confirmation password do not match.";
    } elseif (
        strlen($newPassword) < 8 ||
        !preg_match('/[A-Z]/', $newPassword) ||
        !preg_match('/[0-9]/', $newPassword) ||
        !preg_match('/[^a-zA-Z0-9]/', $newPassword)
    ) {
        $errorMsg = "New password must be at least 8 characters and include 1 uppercase letter, 1 number, and 1 special character.";
    } elseif (password_verify($newPassword, $staffRecord['password'])) {
        $errorMsg = "New password must be different from your current password.";
    } else {
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $updPass = $pdo->prepare("UPDATE Staff SET password = ? WHERE staff_id = ?");
        if ($updPass->execute([$hashedPassword, $currentStaffId])) {
            $staffRecord['password'] = $hashedPassword;
            $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)")
                ->execute([$currentStaffId, "Security alert: Your Hivemind ED account password was updated."]);
            $successMsg = "Password updated successfully.";
        } else {
            $errorMsg = "Failed to update password. Please try again.";
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['regenerate_token']) && $isTeacher) {
    $newToken = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE Staff SET calendar_token = ? WHERE staff_id = ?")
        ->execute([$newToken, $currentStaffId]);
    $staffRecord['calendar_token'] = $newToken;

    $pdo->prepare("INSERT INTO Notification (staff_id, message, is_read) VALUES (?, ?, 0)")
        ->execute([
            $currentStaffId,
            "New personal timetable access link generated — copy it from your Home or Settings page."
        ]);
    $successMsg = "A new personal timetable access link has been generated.";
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

$fullName = trim($staffRecord['first_Name'] . ' ' . $staffRecord['last_name']);
$personalTimetableUrl = '';
if ($isTeacher && !empty($staffRecord['calendar_token'])) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $personalTimetableUrl = $scheme . '://' . $host . $baseDir . '/personal_timetable.php?token=' . urlencode($staffRecord['calendar_token']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile &amp; Settings - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
    <style>
        .settings-form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .form-input[readonly] {
            background-color: var(--bg-surface-muted);
            color: var(--text-secondary);
            cursor: not-allowed;
        }
        .theme-pref-box {
            margin-top: 18px;
            padding: 14px 16px;
            border-radius: 12px;
            background-color: var(--bg-surface-muted);
            border: 1px solid var(--border-subtle);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        @media (max-width: 640px) {
            .settings-form-grid {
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
                <a href="settings.php" class="nav-link active">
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
                    <span class="username"><?= htmlspecialchars($fullName); ?></span>
                    <span class="role-badge"><?= htmlspecialchars($staffRecord['role']); ?></span>
                </div>
            </div>
        </aside>

        <main class="main-content">

            <header class="top-header">
                <div class="header-left">
                    <button type="button" id="sidebarToggle" class="toggle-btn" aria-label="Toggle Navigation" aria-expanded="false" title="Toggle Sidebar">&#9776;</button>
                    <div class="search-bar">
                        <img src="../assets/dark_search.png" alt="Search" class="search-icon-img">
                        <input type="text" placeholder="Account Profile & Settings" readonly>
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
                    <h1><?= htmlspecialchars($fullName) ?> &mdash; Profile &amp; Settings</h1>
                    <p><?= htmlspecialchars($staffRecord['email']) ?> &bull; <?= htmlspecialchars($staffRecord['role']) ?></p>
                </div>
                <div class="banner-controls-row">
                    <span class="status-covered"><?= (int)$staffRecord['is_active'] === 1 ? 'Account Active' : 'Inactive' ?></span>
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
                    <span class="stat-title">Account Role</span>
                    <span class="stat-value"><?= htmlspecialchars($staffRecord['role']) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Department</span>
                    <span class="stat-value"><?= htmlspecialchars($staffRecord['subject']) ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Cover Hours Left</span>
                    <span class="stat-value"><?= (int)$staffRecord['hours'] ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Unread Alerts</span>
                    <span class="stat-value"><?= $unreadCount ?></span>
                </div>
            </section>

            <section class="panels-grid">

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Staff Profile Details</h2>
                        <span class="panel-subtext">ID #<?= (int)$staffRecord['staff_id'] ?></span>
                    </div>

                    <div class="instruction-note">
                        You can update your display name below. Role, school email, department, and cover hour quotas are managed by school administration.
                    </div>

                    <form method="POST" action="settings.php" class="modal-body" style="padding: 0;">
                        <div class="settings-form-grid">
                            <div class="form-group">
                                <label for="first_name" class="form-label">First Name</label>
                                <input type="text" name="first_name" id="first_name" class="form-input" maxlength="50" value="<?= htmlspecialchars($staffRecord['first_Name']) ?>" required>
                            </div>

                            <div class="form-group">
                                <label for="last_name" class="form-label">Last Name</label>
                                <input type="text" name="last_name" id="last_name" class="form-input" maxlength="50" value="<?= htmlspecialchars($staffRecord['last_name']) ?>" required>
                            </div>
                        </div>

                        <div class="settings-form-grid">
                            <div class="form-group">
                                <label for="profile_email" class="form-label">School Email (Read-Only)</label>
                                <input type="email" id="profile_email" class="form-input" value="<?= htmlspecialchars($staffRecord['email']) ?>" readonly>
                            </div>

                            <div class="form-group">
                                <label for="profile_role" class="form-label">Assigned Role (Read-Only)</label>
                                <input type="text" id="profile_role" class="form-input" value="<?= htmlspecialchars($staffRecord['role']) ?>" readonly>
                            </div>
                        </div>

                        <div class="settings-form-grid">
                            <div class="form-group">
                                <label for="profile_subject" class="form-label">Department / Subject (Read-Only)</label>
                                <input type="text" id="profile_subject" class="form-input" value="<?= htmlspecialchars($staffRecord['subject']) ?>" readonly>
                            </div>

                            <div class="form-group">
                                <label for="profile_hours" class="form-label">Remaining Cover Hours (Read-Only)</label>
                                <input type="text" id="profile_hours" class="form-input" value="<?= (int)$staffRecord['hours'] ?> hours" readonly>
                            </div>
                        </div>

                        <div style="margin-top: 6px;">
                            <button type="submit" name="update_profile" value="1" class="btn-modal-submit">Save Profile Name</button>
                        </div>
                    </form>

                    <div class="theme-pref-box">
                        <div>
                            <div class="personal-link-title">Interface Appearance</div>
                            <div class="personal-link-sub" id="settingsThemeStatus">Current mode: System Default</div>
                        </div>
                        <button type="button" id="settingsSwitchThemeBtn" class="btn-allocate">Switch Theme</button>
                    </div>

                    <?php if ($isTeacher && $personalTimetableUrl !== ''): ?>
                        <div class="personal-link-box">
                            <div class="personal-link-header">
                                <span class="personal-link-title">Personal Timetable Access Link</span>
                                <span class="personal-link-sub">Read-only mobile schedule URL</span>
                            </div>
                            <div class="personal-link-row">
                                <input type="text" id="settingsPersonalInput" class="personal-link-input" value="<?= htmlspecialchars($personalTimetableUrl) ?>" readonly>
                                <button type="button" id="settingsCopyLinkBtn" class="btn-allocate">Copy Link</button>
                                <form method="POST" action="settings.php" class="inline-form">
                                    <button type="submit" name="regenerate_token" value="1" class="btn-secondary-pill">Regenerate</button>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="panel-card">
                    <div class="panel-header">
                        <h2>Account Security</h2>
                        <span class="panel-subtext">Password Management</span>
                    </div>

                    <div class="instruction-note">
                        <strong>Password requirements:</strong> Minimum <strong>8 characters</strong>, including at least <strong>1 uppercase letter</strong>, <strong>1 number</strong>, and <strong>1 special character</strong>.
                    </div>

                    <form method="POST" action="settings.php" class="modal-body" style="padding: 0;">
                        <div class="form-group">
                            <label for="current_password" class="form-label">Current Password</label>
                            <input type="password" name="current_password" id="current_password" class="form-input" placeholder="Enter your current password" required>
                        </div>

                        <div class="form-group">
                            <label for="new_password" class="form-label">New Password</label>
                            <input type="password" name="new_password" id="new_password" class="form-input" placeholder="Enter new password" minlength="8" required>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password" class="form-label">Confirm New Password</label>
                            <input type="password" name="confirm_password" id="confirm_password" class="form-input" placeholder="Re-enter new password" minlength="8" required>
                        </div>

                        <div style="margin-top: 6px;">
                            <button type="submit" name="update_password" value="1" class="btn-modal-submit">Update Password</button>
                        </div>
                    </form>
                </div>

            </section>
        </main>
    </div>

    <script src="script.js?v=8"></script>
    <script>
        (function () {
            const headerThemeBtn = document.getElementById('themeToggle');
            const settingsThemeBtn = document.getElementById('settingsSwitchThemeBtn');
            const settingsThemeStatus = document.getElementById('settingsThemeStatus');

            function syncThemeLabel() {
                if (headerThemeBtn && settingsThemeStatus) {
                    settingsThemeStatus.textContent = 'Current mode: ' + headerThemeBtn.title.replace(/^Theme:\s*/i, '');
                }
            }

            syncThemeLabel();

            if (settingsThemeBtn && headerThemeBtn) {
                settingsThemeBtn.addEventListener('click', function () {
                    headerThemeBtn.click();
                    setTimeout(syncThemeLabel, 30);
                });
            }

            if (headerThemeBtn) {
                headerThemeBtn.addEventListener('click', function () {
                    setTimeout(syncThemeLabel, 30);
                });
            }

            const copyBtn = document.getElementById('settingsCopyLinkBtn');
            const linkInput = document.getElementById('settingsPersonalInput');
            if (copyBtn && linkInput) {
                copyBtn.addEventListener('click', function () {
                    linkInput.select();
                    linkInput.setSelectionRange(0, 99999);
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(linkInput.value);
                    } else {
                        document.execCommand('copy');
                    }
                    const orig = copyBtn.textContent;
                    copyBtn.textContent = 'Copied!';
                    setTimeout(function () {
                        copyBtn.textContent = orig;
                    }, 1800);
                });
            }
        })();
    </script>
</body>
</html>