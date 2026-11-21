<?php
require_once '../config/db.php';

$error = '';
$allowedRoles = ['Teacher', 'Cover Supervisor', 'SLT Member'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $role = trim($_POST['role'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $hours = (int)($_POST['hours'] ?? 0);
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($first_name) || empty($last_name) || empty($email) || empty($role) || empty($subject) || empty($password)) {
        $error = "All fields are required.";
    } elseif (!in_array($role, $allowedRoles, true)) {
        $error = "Please select a valid role.";
    } elseif ($password !== $confirm_password) {
        $error = "Passwords do not match.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Invalid email format.";
    } else {
        $stmt = $pdo->prepare("SELECT staff_id FROM Staff WHERE email = ?");
        $stmt->execute([$email]);
        
        if ($stmt->fetch()) {
            $error = "An account with this email already exists.";
        } else {
            $insertStmt = $pdo->prepare("
                INSERT INTO Staff (first_Name, last_name, email, subject, role, password, hours) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            
            if ($insertStmt->execute([$first_name, $last_name, $email, $subject, $role, $password, $hours])) {
                header("Location: login.php?registered=success");
                exit;
            } else {
                $error = "A database error occurred. Please try again.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - Hivemind ED</title>
    <link rel="stylesheet" href="style.css">
    <link rel="icon" href="fav.png">
    <script src="script.js" defer></script>
</head>
<body class="login-body">
    <div class="login-container">
        <div class="login-card">
            
            <div class="login-header">
                <img src="../assets/logo.png" alt="HIVEMIND ED" class="login-logo">
            </div>

            <h2 class="login-title">Create Account</h2>

            <?php if ($error): ?>
                <p class="form-alert form-alert-error"><?= htmlspecialchars($error) ?></p>
            <?php endif; ?>

            <form action="register.php" method="POST" class="login-form">
                <div class="form-row">
                    <div class="form-group flex-1">
                        <label for="first_name" class="form-label">First Name</label>
                        <input type="text" id="first_name" name="first_name" class="form-input" maxlength="50" required>
                    </div>
                    <div class="form-group flex-1">
                        <label for="last_name" class="form-label">Last Name</label>
                        <input type="text" id="last_name" name="last_name" class="form-input" maxlength="50" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="email" class="form-label">Email</label>
                    <input type="email" id="email" name="email" class="form-input" maxlength="100" required>
                </div>

                <div class="form-group">
                    <label for="role" class="form-label">Role</label>
                    <select id="role" name="role" class="form-input" required>
                        <option value="" disabled selected>Select your role...</option>
                        <option value="Teacher">Teacher</option>
                        <option value="Cover Supervisor">Cover Supervisor</option>
                        <option value="SLT Member">SLT Member</option>
                    </select>
                </div>

                <div class="form-row">
                    <div class="form-group flex-2">
                        <label for="subject" class="form-label">Subject Specialty</label>
                        <input type="text" id="subject" name="subject" class="form-input" maxlength="50" required>
                    </div>
                    <div class="form-group flex-1">
                        <label for="hours" class="form-label">Cover Hours</label>
                        <input type="number" id="hours" name="hours" class="form-input" min="0" max="50" value="20" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" id="password" name="password" class="form-input" required>
                </div>

                <div class="form-group">
                    <label for="confirm_password" class="form-label">Confirm Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-input" required>
                </div>

                <button type="submit" class="btn-signin btn-submit-spaced">Register</button>
            </form>

            <div class="register-section">
                <span class="register-text">Already have an account?</span>
                <a href="login.php" class="register-link">Return to Login</a>
            </div>
        </div>
    </div>
</body>
</html>