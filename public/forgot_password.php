<?php
session_start();
require_once '../config/db.php';

if (isset($_SESSION['staff_id'])) {
    header("Location: index.php");
    exit;
}

// Ensure reset columns exist on Staff table without requiring a manual DB wipe
try {
    $pdo->exec("ALTER TABLE Staff ADD COLUMN reset_token VARCHAR(64) NULL DEFAULT NULL");
} catch (PDOException $e) {
    // Column already exists
}

try {
    $pdo->exec("ALTER TABLE Staff ADD COLUMN reset_expires DATETIME NULL DEFAULT NULL");
} catch (PDOException $e) {
    // Column already exists
}

$errorMsg = '';
$sandboxResetLink = '';
$targetEmail = '';
$targetName = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = "Please enter a valid school email address.";
    } else {
        $stmt = $pdo->prepare("
            SELECT staff_id, first_Name, last_name, email
            FROM Staff
            WHERE email = ? AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            $errorMsg = "No active staff account found with that email address.";
        } else {
            $token = bin2hex(random_bytes(32));

            $updateStmt = $pdo->prepare("
                UPDATE Staff
                SET reset_token = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                WHERE staff_id = ?
            ");
            $updateStmt->execute([$token, (int)$user['staff_id']]);

            $sandboxResetLink = "reset_password.php?token=" . urlencode($token);
            $targetEmail = $user['email'];
            $targetName = $user['first_Name'] . ' ' . $user['last_name'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
</head>
<body class="login-body">
    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <img src="../assets/logo.png" alt="Hivemind ED" class="login-logo">
            </div>

            <h1 class="login-title">Reset Password</h1>
            <p class="auth-helper-text">
                Enter your registered school email address to generate a one-time password reset link.
            </p>

            <?php if ($errorMsg): ?>
                <div class="form-alert form-alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <?php if ($sandboxResetLink !== ''): ?>
                <div class="form-alert form-alert-success">
                    Reset link generated! Because this is an offline sandbox environment, open your reset link below:
                    <div class="sandbox-email-box">
                        <div class="sandbox-email-meta">
                            <div><strong>To:</strong> <?= htmlspecialchars($targetName) ?> &lt;<?= htmlspecialchars($targetEmail) ?>&gt;</div>
                            <div><strong>Subject:</strong> Hivemind ED Password Reset</div>
                            <div><strong>Expires:</strong> In 15 minutes</div>
                        </div>
                        <a href="<?= htmlspecialchars($sandboxResetLink) ?>" class="btn-sandbox-reset">Open Password Reset Page</a>
                    </div>
                </div>
            <?php endif; ?>

            <form method="POST" action="forgot_password.php" class="login-form">
                <div class="form-group">
                    <label for="email" class="form-label">School Email</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        class="form-input"
                        placeholder="e.g. alice.smith@hivemind.ed"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        required
                    >
                </div>

                <button type="submit" class="btn-signin">Generate Reset Link</button>
            </form>

            <div class="register-section">
                <a href="login.php" class="register-link">Back to Sign In</a>
            </div>
        </div>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>