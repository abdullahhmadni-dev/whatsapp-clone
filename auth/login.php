
<?php

session_start();

require_once __DIR__ . '/../config/database.php';

if (!empty($_SESSION['user_id'])) {
    redirect('../index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';

    if (
        !preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) ||
        $password === ''
    ) {

        $error = 'Please enter a valid phone number and password.';

    } else {

        try {

            $stmt = $conn->prepare(
                "SELECT id, phone_number, password_hash
                 FROM users
                 WHERE phone_number = ?
                 LIMIT 1"
            );

            $stmt->execute([$phone]);

            $user = $stmt->fetch();

            if (
                !$user ||
                !password_verify($password, $user['password_hash'])
            ) {

                $error = 'Invalid phone number or password.';

            } else {

                session_regenerate_id(true);

                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['phone'] = $user['phone_number'];

                redirect('../index.php');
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

<title>Login | WhatsApp Clone</title>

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
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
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
    color: #075e54;
    margin-bottom: 8px;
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

/* Password */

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

/* Buttons */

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

</style>

</head>

<body>

<div class="container">

    <div class="logo">
        <i class="fa-brands fa-whatsapp"></i>
    </div>

    <h2>Welcome Back</h2>

    <p class="subtitle">Login to your account</p>

    <?php if ($error): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <form method="POST" id="loginForm">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= e(csrf_token()) ?>"
        >

        <!-- Complete international number -->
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

        <div class="password-wrapper">

            <input
                type="password"
                name="password"
                id="password"
                placeholder="Enter your password"
                autocomplete="current-password"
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

        <button type="submit" class="submit-btn">
            Login
        </button>

    </form>

    <div class="bottom">
        Don't have an account?
        <a href="register.php">Create Account</a>
    </div>

</div>

<!-- International Telephone Input JS -->
<script src="https://cdn.jsdelivr.net/npm/intl-tel-input@25.3.1/build/js/intlTelInput.min.js"></script>

<script>

const phoneInput = document.getElementById('phoneInput');
const fullPhone = document.getElementById('fullPhone');
const phoneError = document.getElementById('phoneError');
const loginForm = document.getElementById('loginForm');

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

// Restore previous number after login validation error.
const previousPhone = <?= json_encode(
    $_POST['phone'] ?? '',
    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
) ?>;

if (previousPhone) {
    iti.setNumber(previousPhone);
}

loginForm.addEventListener('submit', async function(event) {

    event.preventDefault();

    phoneError.style.display = 'none';

    await iti.promise;

    if (!iti.isValidNumber()) {

        phoneError.style.display = 'block';
        phoneInput.focus();

        return;
    }

    // Convert selected country and phone to E.164.
    fullPhone.value = iti.getNumber();

    loginForm.submit();

});

// Show / Hide password.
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

<!-- Font Awesome -->
<script
    src="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/js/all.min.js">
</script>

</body>
</html>
