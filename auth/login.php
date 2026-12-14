<?php

require_once __DIR__ . '/../config/database.php';

if (!empty($_SESSION['user_id'])) {
    redirect('index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($phone === '' || $password === '') {

        $error = 'Please enter your phone number and password.';

    } else {

        try {

            $stmt = $conn->prepare(
                "SELECT id, phone, password_hash, is_verified
                 FROM users
                 WHERE phone = ?
                 LIMIT 1"
            );

            $stmt->execute([$phone]);

            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {

                $error = 'Invalid phone number or password.';

            } elseif (!(int) $user['is_verified']) {

                $_SESSION['pending_user_id'] = (int) $user['id'];

                redirect('verify_otp.php');

            } else {

                session_regenerate_id(true);

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['phone'] = $user['phone'];

                redirect('index.php');
            }

        } catch (PDOException $e) {

            error_log($e->getMessage());
            $error = 'Something went wrong. Please try again.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f0f2f5;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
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
            color: #075e54;
            margin-bottom: 8px;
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

        .password-wrapper {
            position: relative;
        }

        .password-wrapper input {
            padding-right: 65px;
        }

        .toggle-password {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #075e54;
            padding: 5px;
            margin: 0;
            width: auto;
            font-size: 13px;
            cursor: pointer;
        }
    </style>
</head>

<body>

<div class="container">

    <h2>Welcome Back</h2>

    <p class="subtitle">Login to your account</p>

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="POST" action="">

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

        <div class="password-wrapper">

            <input
                type="password"
                name="password"
                id="password"
                placeholder="Enter your password"
                required
            >

            <button
                type="button"
                class="toggle-password"
                onclick="togglePassword()"
            >
                Show
            </button>

        </div>

        <button type="submit">Login</button>

    </form>

    <div class="bottom">
        Don't have an account?
        <a href="register.php">Create Account</a>
    </div>

</div>

<script>
    function togglePassword() {

        const password = document.getElementById('password');
        const button = document.querySelector('.toggle-password');

        if (password.type === 'password') {
            password.type = 'text';
            button.textContent = 'Hide';
        } else {
            password.type = 'password';
            button.textContent = 'Show';
        }
    }
</script>

</body>
</html>