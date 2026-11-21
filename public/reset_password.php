<?php
session_start();
require_once '../config/db.php';

if (isset($_SESSION['staff_id'])) {
    header("Location: index.php");
    exit;
}

$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$errorMsg = '';
$validUser = null;

if ($token !== '') {
    try {
        $stmt = $pdo->prepare("
            SELECT staff_id, first_Name, last_name, email
            FROM Staff
            WHERE reset_token = ?
              AND reset_expires > NOW()
              AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $validUser = $stmt->fetch();
    } catch (PDOException $e) {
        $validUser = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $validUser) {
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (strlen($newPassword) < 6) {
        $errorMsg = "New password must be at least 6 characters long.";
    } elseif ($newPassword !== $confirmPassword) {
        $errorMsg = "Passwords do not match. Please try again.";
    } else {
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

        $updateStmt = $pdo->prepare("
            UPDATE Staff
            SET password = ?, reset_token = NULL, reset_expires = NULL
            WHERE staff_id = ?
        ");
        $updateStmt->execute([$hashedPassword, (int)$validUser['staff_id']]);

        header("Location: login.php?reset=success");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose New Password - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
</head>
<body class="login-body">
    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <img src="../assets/logo.png" alt="Hivemind ED" class="login-logo">
            </div>

            <h1 class="login-title">Choose New Password</h1>

            <?php if (!$validUser): ?>
                <div class="form-alert form-alert-error">
                    This password reset link is invalid or has expired. Please request a new one.
                </div>
                <div class="register-section">
                    <a href="forgot_password.php" class="register-link">Request New Reset Link</a>
                </div>
            <?php else: ?>
                <p class="auth-helper-text">
                    Setting a new password for <strong><?= htmlspecialchars($validUser['first_Name'] . ' ' . $validUser['last_name']) ?></strong> (<?= htmlspecialchars($validUser['email']) ?>).
                </p>

                <?php if ($errorMsg): ?>
                    <div class="form-alert form-alert-error"><?= htmlspecialchars($errorMsg) ?></div>
                <?php endif; ?>

                <form method="POST" action="reset_password.php?token=<?= urlencode($token) ?>" class="login-form">
                    <input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">

                    <div class="form-group">
                        <label for="new_password" class="form-label">New Password</label>
                        <input
                            type="password"
                            id="new_password"
                            name="new_password"
                            class="form-input"
                            placeholder="Minimum 6 characters"
                            minlength="6"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="confirm_password" class="form-label">Confirm New Password</label>
                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            class="form-input"
                            placeholder="Re-enter new password"
                            minlength="6"
                            required
                        >
                    </div>

                    <button type="submit" class="btn-signin">Update Password</button>
                </form>

                <div class="register-section">
                    <a href="login.php" class="register-link">Back to Sign In</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>