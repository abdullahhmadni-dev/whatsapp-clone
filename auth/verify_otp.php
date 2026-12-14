<?php

require_once 'config/database.php';
require_once 'config/sms.php';

if (empty($_SESSION['pending_user_id'])) {
    redirect('register.php');
}

$userId = (int) $_SESSION['pending_user_id'];

$error = '';
$success = '';

function getOtpRecord($conn, $userId)
{
    $stmt = $conn->prepare(
        "SELECT * FROM otp_verifications
         WHERE user_id = ?
         ORDER BY id DESC
         LIMIT 1"
    );

    $stmt->execute([$userId]);

    return $stmt->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? 'verify';
    $otpRecord = getOtpRecord($conn, $userId);

    if (!$otpRecord) {

        $error = 'Verification request not found. Please register again.';

    } elseif ($action === 'resend') {

        $resendTime = strtotime($otpRecord['resend_after'] . ' UTC');

        if (time() < $resendTime) {

            $remaining = $resendTime - time();
            $error = "Please wait $remaining seconds before requesting another OTP.";

        } else {

            try {

                $userStmt = $conn->prepare(
                    "SELECT phone FROM users WHERE id = ? LIMIT 1"
                );

                $userStmt->execute([$userId]);
                $user = $userStmt->fetch();

                if (!$user) {
                    throw new Exception('User not found.');
                }

                $otp = (string) random_int(100000, 999999);
                $otpHash = password_hash($otp, PASSWORD_DEFAULT);

                $expiresAt = gmdate('Y-m-d H:i:s', time() + 300);
                $resendAfter = gmdate('Y-m-d H:i:s', time() + 60);

                $message = "Your WhatsApp Clone verification code is: $otp";

                if (!sendSms($user['phone'], $message)) {
                    throw new Exception('OTP could not be saved.');
                }

                $updateOtp = $conn->prepare(
                    "UPDATE otp_verifications
                     SET otp_hash = ?,
                         expires_at = ?,
                         attempts = 0,
                         resend_after = ?
                     WHERE id = ?"
                );

                $updateOtp->execute([
                    $otpHash,
                    $expiresAt,
                    $resendAfter,
                    $otpRecord['id']
                ]);

                $success = 'A new verification code has been generated.';

            } catch (Exception $e) {

                error_log($e->getMessage());
                $error = 'Unable to resend OTP. Please try again.';
            }
        }

    } else {

        $otp = trim($_POST['otp'] ?? '');

        if (!preg_match('/^[0-9]{6}$/', $otp)) {

            $error = 'Please enter a valid 6-digit OTP.';

        } elseif ((int) $otpRecord['attempts'] >= 5) {

            $error = 'Maximum verification attempts reached. Please request a new OTP after the cooldown.';

        } elseif (strtotime($otpRecord['expires_at'] . ' UTC') < time()) {

            $error = 'OTP has expired. Please request a new one.';

        } elseif (password_verify($otp, $otpRecord['otp_hash'])) {

            try {

                $conn->beginTransaction();

                $updateUser = $conn->prepare(
                    "UPDATE users SET is_verified = 1 WHERE id = ?"
                );

                $updateUser->execute([$userId]);

                $deleteOtp = $conn->prepare(
                    "DELETE FROM otp_verifications WHERE user_id = ?"
                );

                $deleteOtp->execute([$userId]);

                $userStmt = $conn->prepare(
                    "SELECT id, phone FROM users WHERE id = ? LIMIT 1"
                );

                $userStmt->execute([$userId]);
                $user = $userStmt->fetch();

                if (!$user) {
                    throw new Exception('User not found.');
                }

                $conn->commit();

                session_regenerate_id(true);

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['phone'] = $user['phone'];

                unset($_SESSION['pending_user_id']);

                redirect('index.php');

            } catch (Exception $e) {

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }

                error_log($e->getMessage());
                $error = 'Verification failed. Please try again.';
            }

        } else {

            $updateAttempts = $conn->prepare(
                "UPDATE otp_verifications
                 SET attempts = attempts + 1
                 WHERE id = ?"
            );

            $updateAttempts->execute([$otpRecord['id']]);

            $remainingAttempts = 4 - (int) $otpRecord['attempts'];

            $error = $remainingAttempts > 0
                ? "Incorrect OTP. $remainingAttempts attempts remaining."
                : 'Incorrect OTP. Maximum attempts reached.';
        }
    }
}

$otpRecord = getOtpRecord($conn, $userId);

if (!$otpRecord) {
    redirect('register.php');
}

$remainingSeconds = max(
    0,
    strtotime($otpRecord['resend_after'] . ' UTC') - time()
);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify OTP</title>

    <style>
        * { box-sizing: border-box; }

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
            background: white;
            width: 100%;
            max-width: 400px;
            padding: 35px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,.08);
            text-align: center;
        }

        h2 { color: #075e54; }

        p {
            color: #667781;
            line-height: 1.5;
        }

        input {
            width: 100%;
            padding: 14px;
            border: 1px solid #ccd0d5;
            border-radius: 7px;
            font-size: 22px;
            text-align: center;
            letter-spacing: 8px;
            margin-top: 15px;
        }

        button {
            width: 100%;
            padding: 13px;
            margin-top: 18px;
            border: none;
            border-radius: 7px;
            background: #075e54;
            color: white;
            font-size: 16px;
            cursor: pointer;
        }

        button:disabled {
            background: #a0aaa8;
            cursor: not-allowed;
        }

        .error, .success {
            padding: 12px;
            border-radius: 7px;
            margin-bottom: 15px;
        }

        .error {
            background: #ffe5e5;
            color: #b42318;
        }

        .success {
            background: #e2f7e9;
            color: #18794e;
        }

        .resend {
            background: transparent;
            color: #075e54;
            border: 1px solid #075e54;
        }
    </style>
</head>

<body>

<div class="container">

    <h2>Verify Your Number</h2>

    <p>Enter the 6-digit verification code generated for your account.</p>

    <?php if ($error): ?>
        <div class="error"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="success"><?= e($success) ?></div>
    <?php endif; ?>

    <form method="POST">

        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

        <input
            type="text"
            name="otp"
            placeholder="000000"
            maxlength="6"
            inputmode="numeric"
            pattern="[0-9]{6}"
            autocomplete="one-time-code"
            required
        >

        <button type="submit" name="action" value="verify">
            Verify OTP
        </button>

    </form>

    <form method="POST">

        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

        <button
            type="submit"
            name="action"
            value="resend"
            class="resend"
            id="resendButton"
            <?= $remainingSeconds > 0 ? 'disabled' : '' ?>
        >
            <span id="resendText">
                <?= $remainingSeconds > 0
                    ? "Resend OTP ($remainingSeconds)"
                    : 'Resend OTP' ?>
            </span>
        </button>

    </form>

</div>

<script>
    let remaining = <?= (int) $remainingSeconds ?>;

    const resendButton = document.getElementById('resendButton');
    const resendText = document.getElementById('resendText');

    if (remaining > 0) {
        const timer = setInterval(() => {
            remaining--;

            if (remaining <= 0) {
                clearInterval(timer);
                resendButton.disabled = false;
                resendText.textContent = 'Resend OTP';
                return;
            }

            resendText.textContent = `Resend OTP (${remaining})`;
        }, 1000);
    }
</script>

</body>
</html>