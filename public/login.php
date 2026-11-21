<?php
session_start();
require_once '../config/db.php';

if (isset($_SESSION['staff_id'])) {
    header("Location: index.php");
    exit;
}

$errorMsg = '';
$successMsg = '';

if (isset($_GET['reset']) && $_GET['reset'] === 'success') {
    $successMsg = "Password updated! You can now sign in with your new password.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $errorMsg = "Please enter both your email address and password.";
    } else {
        $stmt = $pdo->prepare("
            SELECT staff_id, first_Name, last_name, email, role, password, is_active
            FROM Staff
            WHERE email = ?
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && (int)$user['is_active'] === 1 && (password_verify($password, $user['password']) || $password === $user['password'])) {
            $_SESSION['staff_id'] = (int)$user['staff_id'];
            $_SESSION['user_name'] = $user['first_Name'] . ' ' . $user['last_name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['email'] = $user['email'];

            header("Location: index.php");
            exit;
        } else {
            $errorMsg = "Invalid email address or password.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In - Hivemind ED</title>
    <link rel="stylesheet" href="style.css?v=8">
    <link rel="icon" href="fav.png">
</head>
<body class="login-body">
    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <img src="../assets/logo.png" alt="Hivemind ED" class="login-logo">
            </div>

            <h1 class="login-title">Sign In</h1>

            <?php if ($successMsg): ?>
                <div class="form-alert form-alert-success"><?= htmlspecialchars($successMsg) ?></div>
            <?php endif; ?>

            <?php if ($errorMsg): ?>
                <div class="form-alert form-alert-error"><?= htmlspecialchars($errorMsg) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="login-form">
                <div class="form-group">
                    <label for="email" class="form-label">School Email</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        class="form-input"
                        placeholder="name@hivemind.ed"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        required
                    >
                </div>

                <div class="form-group">
                    <label for="password" class="form-label">Password</label>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-input"
                        placeholder="Enter your password"
                        required
                    >
                </div>

                <a href="forgot_password.php" class="forgot-password">Forgot Password?</a>

                <button type="submit" class="btn-signin">Sign In</button>
            </form>

            <div class="register-section">
                <span class="register-text">Don't have an account?</span>
                <a href="register.php" class="register-link">Create Account</a>
            </div>
        </div>
    </div>

    <script src="script.js?v=8"></script>
</body>
</html>