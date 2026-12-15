
<?php

require_once __DIR__ . '/../config/database.php';

if (!empty($_SESSION['user_id'])) {
    redirect('../index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    // This value is submitted in international E.164 format.
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {

        $error = 'Please select a country and enter a valid phone number.';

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

<title>Create Account | WhatsApp Clone</title>

<!-- International Telephone Input CSS -->
<link
    rel="stylesheet"
    href="https://cdn.jsdelivr.net/npm/intl-tel-input@25.3.1/build/css/intlTelInput.css"
>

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
    max-width: 430px;
    background: white;
    padding: 35px;
    border-radius: 14px;
    box-shadow: 0 4px 25px rgba(0,0,0,.08);
}

.logo {
    text-align: center;
    color: #00a884;
    font-size: 36px;
    margin-bottom: 12px;
}

h2 {
    text-align: center;
    margin-bottom: 8px;
    color: #075e54;
}

.subtitle {
    text-align: center;
    color: #667781;
    margin-bottom: 28px;
    font-size: 14px;
}

label {
    display: block;
    margin: 17px 0 8px;
    font-weight: 600;
    font-size: 14px;
    color: #263238;
}

input {
    width: 100%;
    padding: 13px;
    border: 1px solid #ccd0d5;
    border-radius: 7px;
    font-size: 14px;
    outline: none;
}

input:focus {
    border-color: #00a884;
    box-shadow: 0 0 0 3px rgba(0,168,132,.08);
}

/* Phone selector */

.iti {
    width: 100%;
}

.iti input {
    width: 100%;
    padding-top: 13px;
    padding-bottom: 13px;
    padding-left: 90px !important;
}

.iti__dropdown-content {
    z-index: 100;
}

.iti__search-input {
    padding: 10px;
}

/* Button */

.submit-btn {
    width: 100%;
    margin-top: 24px;
    padding: 14px;
    border: none;
    border-radius: 8px;
    background: #075e54;
    color: white;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
    transition: .2s;
}

.submit-btn:hover {
    background: #064c44;
}

.error {
    background: #ffe5e5;
    color: #b42318;
    padding: 12px;
    border-radius: 7px;
    margin-bottom: 15px;
    font-size: 13px;
    line-height: 1.5;
}

.phone-error {
    color: #b42318;
    font-size: 12px;
    margin-top: 7px;
    display: none;
}

.bottom {
    text-align: center;
    margin-top: 23px;
    color: #667781;
    font-size: 14px;
}

a {
    color: #075e54;
    text-decoration: none;
    font-weight: bold;
}

@media(max-width: 450px) {
    .container {
        padding: 25px 20px;
    }
}

</style>

</head>

<body>

<div class="container">

    <div class="logo">
        <i class="fa-brands fa-whatsapp"></i>
    </div>

    <h2>Create Account</h2>

    <p class="subtitle">Join WhatsApp Clone</p>

    <?php if ($error): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <form method="POST" id="registerForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e(csrf_token()) ?>"
        >

        <!-- Actual international number sent to PHP -->
        <input
            type="hidden"
            name="phone"
            id="fullPhone"
        >

        <label>Phone Number</label>

        <input
            type="tel"
            id="phoneInput"
            placeholder="Enter phone number"
            autocomplete="tel"
            required
        >

        <div class="phone-error" id="phoneError">
            Please enter a valid phone number.
        </div>

        <label>Password</label>

        <input
            type="password"
            name="password"
            placeholder="Minimum 8 characters"
            minlength="8"
            autocomplete="new-password"
            required
        >

        <label>Confirm Password</label>

        <input
            type="password"
            name="confirm_password"
            placeholder="Enter password again"
            minlength="8"
            autocomplete="new-password"
            required
        >

        <button type="submit" class="submit-btn">
            Create Account
        </button>

    </form>

    <div class="bottom">
        Already have an account?
        <a href="login.php">Login</a>
    </div>

</div>

<!-- International Telephone Input JS -->
<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@25.3.1/build/js/intlTelInput.min.js"></script>

<script>

const phoneInput = document.getElementById('phoneInput');
const fullPhone = document.getElementById('fullPhone');
const phoneError = document.getElementById('phoneError');
const registerForm = document.getElementById('registerForm');

const iti = window.intlTelInput(phoneInput, {

    initialCountry: 'pk',

    separateDialCode: true,

    nationalMode: true,

    countrySearch: true,

    strictMode: true,

    loadUtils: () => import(
        'https://cdn.jsdelivr.net/npm/intl-tel-input@25.3.1/build/js/utils.js'
    )

});

// Restore phone input if server validation fails.
const previousPhone = <?= json_encode(
    $_POST['phone'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

if (previousPhone) {
    iti.setNumber(previousPhone);
}

registerForm.addEventListener('submit', async function(event) {

    event.preventDefault();

    phoneError.style.display = 'none';

    await iti.promise;

    if (!iti.isValidNumber()) {

        phoneError.style.display = 'block';
        phoneInput.focus();

        return;
    }

    // Save complete international number.
    fullPhone.value = iti.getNumber();

    registerForm.submit();

});

</script>

<!-- Font Awesome -->
<script
    src="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/js/all.min.js">
</script>

</body>
</html>
