
<?php

require_once __DIR__ . '/../config/database.php';

if (!empty($_SESSION['user_id'])) {
    redirect('../index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {

        $error = 'Enter a valid phone number. Example: +923001234567';

    } elseif (strlen($password) < 8) {

        $error = 'Password must contain at least 8 characters.';

    } elseif ($password !== $confirmPassword) {

        $error = 'Passwords do not match.';

    } else {

        try {

            $checkUser = $conn->prepare(
                "SELECT id FROM users
                 WHERE phone_number = ?
                 LIMIT 1"
            );

            $checkUser->execute([$phone]);

            if ($checkUser->fetch()) {

                $error = 'This phone number is already registered. Please login.';

            } else {

                $username = $phone;

                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $stmt = $conn->prepare(
                    "INSERT INTO users
                    (phone_number, username, password_hash, is_verified)
                    VALUES (?, ?, ?, 1)"
                );

                $stmt->execute([
                    $phone,
                    $username,
                    $passwordHash
                ]);

                $userId = (int) $conn->lastInsertId();

                session_regenerate_id(true);

                $_SESSION['user_id'] = $userId;
                $_SESSION['phone'] = $phone;

                redirect('../index.php');
            }

        } catch (PDOException $e) {

            error_log($e->getMessage());

            $error = 'Registration failed. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Account</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f0f2f5;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }

        .container {
            width: 100%;
            max-width: 420px;
            background: white;
            padding: 35px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,.08);
        }

        h2 {
            text-align: center;
            margin-bottom: 8px;
            color: #075e54;
        }

        .subtitle {
            text-align: center;
            color: #667781;
            margin-bottom: 25px;
        }

        label {
            display: block;
            margin: 15px 0 7px;
            font-weight: 600;
        }

        input {
            width: 100%;
            padding: 13px;
            border: 1px solid #ccd0d5;
            border-radius: 7px;
            font-size: 15px;
        }

        button {
            width: 100%;
            margin-top: 22px;
            padding: 13px;
            border: none;
            border-radius: 7px;
            background: #075e54;
            color: white;
            font-size: 16px;
            cursor: pointer;
        }

        button:hover {
            background: #064c44;
        }

        .error {
            background: #ffe5e5;
            color: #b42318;
            padding: 12px;
            border-radius: 7px;
            margin-bottom: 15px;
            font-size: 14px;
        }

        .bottom {
            text-align: center;
            margin-top: 20px;
            color: #667781;
        }

        a {
            color: #075e54;
            text-decoration: none;
            font-weight: bold;
        }
    </style>
</head>

<body>

<div class="container">

    <h2>Create Account</h2>

    <p class="subtitle">Join WhatsApp Clone</p>

    <?php if ($error): ?>
        <div class="error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e(csrf_token()) ?>"
        >

        <label>Phone Number</label>

        <input
            type="tel"
            name="phone"
            placeholder="+923001234567"
            value="<?= e($_POST['phone'] ?? '') ?>"
            required
        >

        <label>Password</label>

        <input
            type="password"
            name="password"
            placeholder="Minimum 8 characters"
            minlength="8"
            required
        >

        <label>Confirm Password</label>

        <input
            type="password"
            name="confirm_password"
            placeholder="Enter password again"
            minlength="8"
            required
        >

        <button type="submit">Create Account</button>

    </form>

    <div class="bottom">
        Already have an account?
        <a href="login.php">Login</a>
    </div>

</div>

</body>
</html>
