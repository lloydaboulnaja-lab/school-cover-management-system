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
$canManageResources = ($isCoverSupervisor || $isSLT);

// Ensure Resources table exists (starts empty until SLT or Cover Supervisor adds items)
$pdo->exec("
    CREATE TABLE IF NOT EXISTS Resources (
        resource_id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(150) NOT NULL,
        subject VARCHAR(80) NOT NULL DEFAULT 'General',
        year_group VARCHAR(30) NOT NULL DEFAULT 'All Years',
        instructions TEXT NULL,
        file_name VARCHAR(255) NULL,
        stored_path VARCHAR(255) NULL,
        file_ext VARCHAR(16) NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        external_url VARCHAR(255) NULL,
        uploaded_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_resources_staff FOREIGN KEY (uploaded_by) REFERENCES Staff(staff_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$successMsg = '';
$errorMsg = '';

$allowedExtensions = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt'];
$maxFileBytes = 10 * 1024 * 1024; // 10 MB

// =========================================================================
// POST HANDLER: ADD RESOURCE (SLT MEMBER & COVER SUPERVISOR ONLY)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_resource_submit'])) {
    if (!$canManageResources) {
        $errorMsg = "Only SLT Members or Cover Supervisors can upload cover resources.";
    } else {
        $title = trim($_POST['resource_title'] ?? '');
        $subject = trim($_POST['resource_subject'] ?? 'General');
        $yearGroup = trim($_POST['resource_year_group'] ?? 'All Years');
        $instructions = trim($_POST['resource_instructions'] ?? '');
        $externalUrl = trim($_POST['resource_url'] ?? '');

        if ($title === '') {
            $errorMsg = "Please enter a title for the cover resource.";
        } elseif ($externalUrl !== '' && !filter_var($externalUrl, FILTER_VALIDATE_URL)) {
            $errorMsg = "Please enter a valid URL starting with http:// or https://.";
        } else {
            $hasFile = isset($_FILES['resource_file']) && ($_FILES['resource_file']['error'] !== UPLOAD_ERR_NO_FILE);

            if (!$hasFile && $instructions === '' && $externalUrl === '') {
                $errorMsg = "Please attach a document (PDF, DOCX, XLSX, PPTX), enter cover instructions, or provide a link.";
            } else {
                $origFileName = null;
                $storedRelPath = null;
                $fileExt = null;
                $fileSize = 0;

                if ($hasFile) {
                    $fileErr = $_FILES['resource_file']['error'];
                    if ($fileErr !== UPLOAD_ERR_OK) {
                        $errorMsg = "File upload failed (error code " . (int)$fileErr . "). Please try a smaller file.";
                    } else {
                        $origFileName = basename($_FILES['resource_file']['name']);
                        $fileSize = (int)$_FILES['resource_file']['size'];
                        $fileExt = strtolower(pathinfo($origFileName, PATHINFO_EXTENSION));

                        if (!in_array($fileExt, $allowedExtensions, true)) {
                            $errorMsg = "Unsupported file type. Allowed formats: PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX, CSV, TXT.";
                        } elseif ($fileSize <= 0 || $fileSize > $maxFileBytes) {
                            $errorMsg = "File must be between 1 byte and 10 MB.";
                        } else {
                            $uploadDir = dirname(__DIR__) . '/uploads/resources';
                            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true)) {
                                $errorMsg = "Server could not create the uploads/resources directory.";
                            } else {
                                $safeDiskName = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $fileExt;
                                $destFullPath = $uploadDir . '/' . $safeDiskName;

                                if (move_uploaded_file($_FILES['resource_file']['tmp_name'], $destFullPath)) {
                                    $storedRelPath = 'uploads/resources/' . $safeDiskName;
                                } else {
                                    $errorMsg = "Unable to save uploaded file to disk.";
                                }
                            }
                        }
                    }
                }

                if ($errorMsg === '') {
                    $insertStmt = $pdo->prepare("
                        INSERT INTO Resources (title, subject, year_group, instructions, file_name, stored_path, file_ext, file_size, external_url, uploaded_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $inserted = $insertStmt->execute([
                        $title,
                        $subject !== '' ? $subject : 'General',
                        $yearGroup !== '' ? $yearGroup : 'All Years',
                        $instructions !== '' ? $instructions : null,
                        $origFileName,
                        $storedRelPath,
                        $fileExt,
                        $fileSize,
                        $externalUrl !== '' ? $externalUrl : null,
                        $currentStaffId
                    ]);

                    if ($inserted) {
                        $successMsg = "Resource \"" . $title . "\" added to Cover Resources.";
                    } else {
                        $errorMsg = "Database error while saving resource.";
                    }
                }
            }
        }
    }
}

// =========================================================================
// POST HANDLER: DELETE RESOURCE (SLT MEMBER & COVER SUPERVISOR ONLY)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_resource_id'])) {
    if (!$canManageResources) {
        $errorMsg = "Only SLT Members or Cover Supervisors can remove resources.";
    } else {
        $delId = (int)$_POST['delete_resource_id'];
        $findStmt = $pdo->prepare("SELECT title, stored_path FROM Resources WHERE resource_id = ? LIMIT 1");
        $findStmt->execute([$delId]);
        $targetRes = $findStmt->fetch();

        if ($targetRes) {
            if (!empty($targetRes['stored_path'])) {
                $fullDiskPath = dirname(__DIR__) . '/' . ltrim($targetRes['stored_path'], '/\\');
                if (is_file($fullDiskPath)) {
                    @unlink($fullDiskPath);
                }
            }
            $pdo->prepare("DELETE FROM Resources WHERE resource_id = ?")->execute([$delId]);
            $successMsg = "Removed resource \"" . $targetRes['title'] . "\".";
        }
    }
}

// =========================================================================
// FETCH NOTIFICATIONS FOR HEADER BELL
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
// FETCH DEPARTMENTS & RESOURCES LIST
// =========================================================================
$subjectsList = $pdo->query("
    SELECT DISTINCT subject
    FROM Timetable
    ORDER BY subject ASC
")->fetchAll(PDO::FETCH_COLUMN);

$filterSubject = trim($_GET['subject'] ?? '');

$resSql = "
    SELECT 
        r.resource_id,
        r.title,
        r.subject,
        r.year_group,
        r.instructions,
        r.file_name,
        r.stored_path,
        r.file_ext,
        r.file_size,
        r.external_url,
        r.created_at,
        s.first_Name,
        s.last_name,
        s.role AS uploader_role
    FROM Resources r
    INNER JOIN Staff s ON r.uploaded_by = s.staff_id
";
$resParams = [];
if ($filterSubject !== '') {
    $resSql .= " WHERE r.subject = ?";
    $resParams[] = $filterSubject;
}
$resSql .= " ORDER BY r.created_at DESC, r.resource_id DESC";

$resStmt = $pdo->prepare($resSql);
$resStmt->execute($resParams);
$resources = $resStmt->fetchAll();

$totalResourcesCount = (int)$pdo->query("SELECT COUNT(*) FROM Resources")->fetchColumn();
$documentCount = (int)$pdo->query("SELECT COUNT(*) FROM Resources WHERE stored_path IS NOT NULL AND stored_path != ''")->fetchColumn();
$deptCoveredCount = (int)$pdo->query("SELECT COUNT(DISTINCT subject) FROM Resources")->fetchColumn();

function formatResourceBytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '';
    }
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }
    return max(1, (int)round($bytes / 1024)) . ' KB';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cover Resources &amp; Lesson Plans - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
    <style>
        .file-type-pill {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            background-color: #2F444C;
            color: #FFFFFF;
            letter-spacing: 0.4px;
        }
        .file-type-pill.ext-pdf {
            background-color: #E31919;
        }
        .file-type-pill.ext-doc,
        .file-type-pill.ext-docx {
            background-color: #1C98ED;
        }
        .file-type-pill.ext-xls,
        .file-type-pill.ext-xlsx,
        .file-type-pill.ext-csv {
            background-color: #457A00;
        }
        .file-type-pill.ext-ppt,
        .file-type-pill.ext-pptx {
            background-color: #FF8C00;
            color: #FFFFFF;
        }
        .resource-actions-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .btn-delete-res {
            background-color: transparent;
            color: #E31919;
            border: 1px solid #E31919;
            border-radius: 16px;
            padding: 5px 12px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.2s ease, color 0.2s ease;
        }
        .btn-delete-res:hover {
            background-color: #E31919;
            color: #FFFFFF;
        }
        .empty-resources-box {
            text-align: center;
            padding: 42px 20px;
            color: var(--text-secondary);
        }
        .empty-resources-box h3 {
            color: var(--text-primary);
            font-size: 18px;
            margin-bottom: 8px;
        }
        .empty-resources-box p {
            max-width: 480px;
            margin: 0 auto 18px auto;
            font-size: 14px;
            line-height: 1.5;
        }
    </style>
</head>
<body>
    <div class="dashboard-wrapper">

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
                <a href="resources.php" class="nav-link active">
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
                        <input type="text" id="resourcesSearch" data-filter-target="#resourcesTable" placeholder="Search lesson plans, worksheets, subjects...">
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

            <!-- Banner -->
            <section class="welcome-banner allocate-banner">
                <div>
                    <h1>Cover Resources &amp; Lesson Plans</h1>
                    <p>Emergency cover packs, worksheets (PDF, DOCX, XLSX, PPTX), and lesson instructions</p>
                </div>

                <div class="banner-controls-row">
                    <form method="GET" action="resources.php" class="inline-form">
                        <select name="subject" class="module-dropdown" onchange="this.form.submit()" aria-label="Filter by Subject">
                            <option value="">All Departments</option>
                            <option value="General" <?= $filterSubject === 'General' ? 'selected' : '' ?>>General / Whole School</option>
                            <?php foreach ($subjectsList as $subj): ?>
                                <option value="<?= htmlspecialchars($subj) ?>" <?= $filterSubject === $subj ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($subj) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>

                    <?php if ($canManageResources): ?>
                        <button type="button" class="btn-new-issue" id="openResourceModal">+ Add Resource</button>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($successMsg): ?>
                <div class="alert-banner alert-success"><?= htmlspecialchars($successMsg) ?></div>
            <?php endif; ?>

            <?php if ($errorMsg): ?>
                <div class="alert-banner alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <!-- 4 KPI Cards -->
            <section class="stats-grid">
                <div class="stat-card">
                    <span class="stat-title">Total Resources</span>
                    <span class="stat-value"><?= $totalResourcesCount ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Attached Files</span>
                    <span class="stat-value"><?= $documentCount ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Departments Covered</span>
                    <span class="stat-value"><?= $deptCoveredCount ?></span>
                </div>
                <div class="stat-card">
                    <span class="stat-title">Access Level</span>
                    <span class="stat-value"><?= $canManageResources ? 'Manage' : 'Read-Only' ?></span>
                </div>
            </section>

            <!-- Resources Repository Panel -->
            <section class="panel-card">
                <div class="panel-header">
                    <h2>Shared Cover Materials<?= $filterSubject !== '' ? ' &mdash; ' . htmlspecialchars($filterSubject) : '' ?></h2>
                    <span class="panel-subtext"><?= count($resources) ?> item(s)</span>
                </div>

                <?php if (empty($resources)): ?>
                    <div class="empty-resources-box">
                        <h3>Nothing available yet</h3>
                        <p>
                            <?php if ($filterSubject !== ''): ?>
                                No cover resources have been uploaded for <strong><?= htmlspecialchars($filterSubject) ?></strong> yet.
                            <?php elseif ($canManageResources): ?>
                                No cover lesson plans, worksheets, or spreadsheets have been added yet. Click <strong>+ Add Resource</strong> to upload a PDF, DOCX, XLSX, or cover guide.
                            <?php else: ?>
                                No cover lesson plans or emergency worksheets have been uploaded yet. Resources added by a Cover Supervisor or SLT Member will appear here.
                            <?php endif; ?>
                        </p>
                        <?php if ($canManageResources): ?>
                            <button type="button" class="btn-new-issue" id="openResourceModalEmpty">+ Add Resource</button>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table" id="resourcesTable">
                            <thead>
                                <tr>
                                    <th>RESOURCE &amp; INSTRUCTIONS</th>
                                    <th>DEPARTMENT</th>
                                    <th>YEAR GROUP</th>
                                    <th>FORMAT</th>
                                    <th>UPLOADED BY</th>
                                    <th>ACTION</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($resources as $res): 
                                    $uploaderName = trim($res['first_Name'] . ' ' . $res['last_name']);
                                    $ext = strtolower($res['file_ext'] ?? '');
                                    $sizeLabel = formatResourceBytes((int)$res['file_size']);
                                    $downloadHref = !empty($res['stored_path']) ? '../' . ltrim($res['stored_path'], '/\\') : '';
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($res['title']) ?></strong>
                                            <?php if (!empty($res['instructions'])): ?>
                                                <div class="sub-detail"><?= nl2br(htmlspecialchars($res['instructions'])) ?></div>
                                            <?php endif; ?>
                                            <?php if (!empty($res['file_name'])): ?>
                                                <div class="sub-detail">File: <?= htmlspecialchars($res['file_name']) ?><?= $sizeLabel !== '' ? ' (' . htmlspecialchars($sizeLabel) . ')' : '' ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($res['subject']) ?></td>
                                        <td><?= htmlspecialchars($res['year_group']) ?></td>
                                        <td>
                                            <?php if ($ext !== ''): ?>
                                                <span class="file-type-pill ext-<?= htmlspecialchars($ext) ?>"><?= htmlspecialchars($ext) ?></span>
                                            <?php elseif (!empty($res['external_url'])): ?>
                                                <span class="file-type-pill">LINK</span>
                                            <?php else: ?>
                                                <span class="file-type-pill">NOTE</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <strong><?= htmlspecialchars($uploaderName) ?></strong>
                                            <div class="sub-detail"><?= htmlspecialchars(date('d M Y', strtotime($res['created_at']))) ?></div>
                                        </td>
                                        <td>
                                            <div class="resource-actions-row">
                                                <?php if ($downloadHref !== ''): ?>
                                                    <a href="<?= htmlspecialchars($downloadHref) ?>" download="<?= htmlspecialchars($res['file_name']) ?>" class="btn-allocate">Download</a>
                                                <?php endif; ?>
                                                <?php if (!empty($res['external_url'])): ?>
                                                    <a href="<?= htmlspecialchars($res['external_url']) ?>" target="_blank" rel="noopener noreferrer" class="btn-secondary-pill">Open Link</a>
                                                <?php endif; ?>
                                                <?php if ($canManageResources): ?>
                                                    <form method="POST" action="resources.php" class="inline-form" onsubmit="return confirm('Remove this resource?');">
                                                        <input type="hidden" name="delete_resource_id" value="<?= (int)$res['resource_id'] ?>">
                                                        <button type="submit" class="btn-delete-res">Delete</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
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

    <?php if ($canManageResources): ?>
        <!-- Add Cover Resource Modal -->
        <div class="modal-backdrop" id="resourceModal" aria-hidden="true">
            <div class="modal-card" role="dialog" aria-modal="true" aria-labelledby="resourceModalTitle">
                <div class="modal-header">
                    <h3 id="resourceModalTitle">Add Cover Resource</h3>
                    <button type="button" class="modal-close-btn" id="closeResourceModal" aria-label="Close modal">&times;</button>
                </div>
                <form method="POST" action="resources.php" enctype="multipart/form-data" class="modal-body">
                    <div class="form-group">
                        <label for="resource_title" class="form-label">Resource Title</label>
                        <input type="text" name="resource_title" id="resource_title" class="form-input" maxlength="150" placeholder="e.g. Year 9 Algebra Cover Worksheet" required>
                    </div>

                    <div class="form-group">
                        <label for="resource_subject" class="form-label">Department / Subject</label>
                        <select name="resource_subject" id="resource_subject" class="form-input" required>
                            <option value="General">General / Whole School</option>
                            <?php foreach ($subjectsList as $subj): ?>
                                <option value="<?= htmlspecialchars($subj) ?>"><?= htmlspecialchars($subj) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="resource_year_group" class="form-label">Year Group</label>
                        <select name="resource_year_group" id="resource_year_group" class="form-input" required>
                            <option value="All Years">All Years</option>
                            <option value="Y7">Year 7 (Y7)</option>
                            <option value="Y8">Year 8 (Y8)</option>
                            <option value="Y9">Year 9 (Y9)</option>
                            <option value="Y10">Year 10 (Y10)</option>
                            <option value="Y11">Year 11 (Y11)</option>
                            <option value="Y12">Year 12 (Y12)</option>
                            <option value="Y13">Year 13 (Y13)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="resource_file" class="form-label">Attach Document (PDF, DOCX, XLSX, PPTX &mdash; Max 10 MB)</label>
                        <input type="file" name="resource_file" id="resource_file" class="form-input" accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.csv,.txt">
                    </div>

                    <div class="form-group">
                        <label for="resource_url" class="form-label">External Link (Optional)</label>
                        <input type="url" name="resource_url" id="resource_url" class="form-input" placeholder="https://...">
                    </div>

                    <div class="form-group">
                        <label for="resource_instructions" class="form-label">Cover Instructions / Notes</label>
                        <textarea name="resource_instructions" id="resource_instructions" class="form-input" rows="3" placeholder="Brief instructions for the covering teacher..."></textarea>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn-modal-cancel" id="cancelResourceModal">Cancel</button>
                        <button type="submit" name="add_resource_submit" value="1" class="btn-modal-submit">Save Resource</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <script src="script.js?v=8"></script>
    <script>
        (function () {
            const modal = document.getElementById('resourceModal');
            const openBtn = document.getElementById('openResourceModal');
            const openEmptyBtn = document.getElementById('openResourceModalEmpty');
            const closeBtn = document.getElementById('closeResourceModal');
            const cancelBtn = document.getElementById('cancelResourceModal');

            if (!modal) return;

            function openModal() {
                modal.classList.add('open');
                modal.setAttribute('aria-hidden', 'false');
            }

            function closeModal() {
                modal.classList.remove('open');
                modal.setAttribute('aria-hidden', 'true');
            }

            if (openBtn) openBtn.addEventListener('click', openModal);
            if (openEmptyBtn) openEmptyBtn.addEventListener('click', openModal);
            if (closeBtn) closeBtn.addEventListener('click', closeModal);
            if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

            modal.addEventListener('click', function (e) {
                if (e.target === modal) closeModal();
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && modal.classList.contains('open')) {
                    closeModal();
                }
            });
        })();
    </script>
</body>
</html>