
<?php

require_once __DIR__ . '/config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('auth/login.php');
}

$userId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

// Fetch current user.
try {
    $stmt = $conn->prepare(
        "SELECT id, phone_number, display_name, profile_picture
         FROM users
         WHERE id = ? AND is_verified = 1
         LIMIT 1"
    );

    $stmt->execute([$userId]);
    $currentUser = $stmt->fetch();

    if (!$currentUser) {
        $_SESSION = [];
        session_destroy();
        redirect('auth/login.php');
    }

} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('Unable to load your account.');
}

// Handle contact actions.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? '';

    try {

        // ADD CONTACT
        if ($action === 'add_contact') {

            $phone = trim($_POST['phone'] ?? '');
            $contactName = trim($_POST['contact_name'] ?? '');

            if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $phone)) {

                $error = 'Enter a valid phone number with country code.';

            } elseif (strlen($contactName) > 100) {

                $error = 'Contact name must not exceed 100 characters.';

            } else {

                $findUser = $conn->prepare(
                    "SELECT id, phone_number, display_name
                     FROM users
                     WHERE phone_number = ?
                       AND is_verified = 1
                     LIMIT 1"
                );

                $findUser->execute([$phone]);
                $contactUser = $findUser->fetch();

                if (!$contactUser) {

                    $error = 'This number is not registered on WhatsApp Clone.';

                } elseif ((int) $contactUser['id'] === $userId) {

                    $error = 'You cannot add your own number.';

                } else {

                    $check = $conn->prepare(
                        "SELECT id FROM contacts
                         WHERE user_id = ?
                           AND contact_user_id = ?
                         LIMIT 1"
                    );

                    $check->execute([
                        $userId,
                        $contactUser['id']
                    ]);

                    if ($check->fetch()) {

                        $error = 'This contact is already saved.';

                    } else {

                        $savedName = $contactName !== ''
                            ? $contactName
                            : ($contactUser['display_name'] ?: $contactUser['phone_number']);

                        $insert = $conn->prepare(
                            "INSERT INTO contacts
                            (user_id, contact_user_id, contact_name)
                            VALUES (?, ?, ?)"
                        );

                        $insert->execute([
                            $userId,
                            $contactUser['id'],
                            $savedName
                        ]);

                        redirect('index.php?contact_added=1');
                    }
                }
            }

        // REMOVE CONTACT
        } elseif ($action === 'remove_contact') {

            $contactId = (int) ($_POST['contact_id'] ?? 0);

            if ($contactId <= 0) {

                $error = 'Invalid contact selected.';

            } else {

                $delete = $conn->prepare(
                    "DELETE FROM contacts
                     WHERE id = ? AND user_id = ?"
                );

                $delete->execute([
                    $contactId,
                    $userId
                ]);

                redirect('index.php?contact_removed=1');
            }
        }

    } catch (PDOException $e) {

        error_log($e->getMessage());

        if ($e->getCode() === '23000') {
            $error = 'This contact is already saved.';
        } else {
            $error = 'Something went wrong. Please try again.';
        }
    }
}

if (isset($_GET['contact_added'])) {
    $success = 'Contact added successfully.';
}

if (isset($_GET['contact_removed'])) {
    $success = 'Contact removed successfully.';
}

// Fetch saved contacts.
try {

    $contactsStmt = $conn->prepare(
        "SELECT
            c.id AS contact_id,
            c.contact_name,
            u.id AS user_id,
            u.phone_number,
            u.display_name,
            u.profile_picture,
            u.is_online,
            u.last_seen
         FROM contacts c
         INNER JOIN users u
            ON u.id = c.contact_user_id
         WHERE c.user_id = ?
         ORDER BY COALESCE(c.contact_name, u.display_name, u.phone_number) ASC"
    );

    $contactsStmt->execute([$userId]);
    $contacts = $contactsStmt->fetchAll();

} catch (PDOException $e) {

    error_log($e->getMessage());
    exit('Unable to load contacts.');
}

$userName = !empty($currentUser['display_name'])
    ? $currentUser['display_name']
    : $currentUser['phone_number'];

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>WhatsApp Clone</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
    background: #d1d7db;
    height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
}

.app {
    width: 95%;
    height: 95vh;
    background: white;
    display: flex;
    overflow: hidden;
    border-radius: 8px;
    box-shadow: 0 4px 20px rgba(0,0,0,.15);
}

.sidebar {
    width: 380px;
    max-width: 40%;
    min-width: 290px;
    border-right: 1px solid #ddd;
    display: flex;
    flex-direction: column;
    flex-shrink: 0;
}

.header {
    min-height: 65px;
    background: #f0f2f5;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 15px;
}

.header h2 {
    color: #075e54;
    font-size: 21px;
}

.account-menu {
    display: flex;
    align-items: center;
    gap: 10px;
}

.profile {
    width: 40px;
    height: 40px;
    background: #d9e7e5;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
    color: #075e54;
    overflow: hidden;
    flex-shrink: 0;
}

.profile img,
.avatar img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.logout-btn {
    background: #075e54;
    color: white;
    border: none;
    padding: 9px 12px;
    border-radius: 6px;
    cursor: pointer;
}

.add-contact {
    padding: 15px;
    background: white;
    border-bottom: 1px solid #eee;
}

.add-contact h3 {
    font-size: 16px;
    color: #075e54;
    margin-bottom: 12px;
}

.add-contact input {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccd0d5;
    border-radius: 7px;
    margin-bottom: 9px;
    font-size: 14px;
}

.add-contact button {
    width: 100%;
    padding: 11px;
    border: none;
    background: #075e54;
    color: white;
    border-radius: 7px;
    cursor: pointer;
    font-size: 14px;
}

.add-contact button:hover,
.logout-btn:hover {
    background: #064c44;
}

.notice {
    margin: 10px 15px 0;
    padding: 11px;
    border-radius: 7px;
    font-size: 13px;
}

.error {
    background: #ffe5e5;
    color: #b42318;
}

.success {
    background: #e2f7e9;
    color: #18794e;
}

.search {
    padding: 12px;
}

.search input {
    width: 100%;
    padding: 12px;
    border: none;
    outline: none;
    border-radius: 8px;
    background: #f0f2f5;
    font-size: 14px;
}

.contact-heading {
    padding: 10px 15px;
    color: #075e54;
    font-size: 14px;
    font-weight: bold;
    background: #fafafa;
}

.chat-list {
    overflow-y: auto;
    flex: 1;
    min-height: 0;
}

.chat-item {
    display: flex;
    align-items: center;
    width: 100%;
    min-width: 0;
    padding: 13px;
    gap: 12px;
    border-bottom: 1px solid #f0f0f0;
}

.chat-item:hover {
    background: #f0f2f5;
}

.open-chat-form {
    flex: 1;
    min-width: 0;
    margin: 0;
}

.open-chat-btn {
    width: 100%;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0;
    border: none;
    background: transparent;
    text-align: left;
    cursor: pointer;
    font: inherit;
    min-width: 0;
}

.open-chat-btn:hover .chat-info h4 {
    color: #075e54;
}

.avatar {
    width: 47px;
    height: 47px;
    border-radius: 50%;
    background: #dce8e5;
    color: #075e54;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
    flex-shrink: 0;
    overflow: hidden;
}

.chat-info {
    flex: 1;
    min-width: 0;
}

.chat-info h4 {
    font-size: 14px;
    margin-bottom: 5px;
}

.chat-info p {
    font-size: 12px;
    color: #667781;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.remove-form {
    margin-left: auto;
    flex-shrink: 0;
}

.remove-btn {
    background: transparent;
    border: none;
    color: #b42318;
    padding: 7px;
    cursor: pointer;
    font-size: 12px;
}

.remove-btn:hover {
    text-decoration: underline;
}

.empty {
    text-align: center;
    color: #667781;
    padding: 35px 20px;
    font-size: 14px;
    line-height: 1.6;
}

.chat-area {
    flex: 1;
    display: flex;
    flex-direction: column;
    background: #efeae2;
    min-width: 0;
}

.chat-header {
    min-height: 65px;
    background: #f0f2f5;
    display: flex;
    align-items: center;
    padding: 10px 18px;
    gap: 12px;
}

.chat-header h4 {
    font-size: 15px;
}

.chat-header p {
    font-size: 12px;
    color: #667781;
    margin-top: 4px;
}

.welcome {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 30px;
    color: #667781;
}

.welcome h2 {
    color: #075e54;
    margin-bottom: 12px;
    font-weight: normal;
}

.welcome p {
    line-height: 1.7;
    max-width: 420px;
}

@media(max-width: 700px) {

    body {
        display: block;
    }

    .app {
        width: 100%;
        height: 100vh;
        border-radius: 0;
    }

    .sidebar {
        width: 100%;
        max-width: 100%;
        min-width: 0;
    }

    .chat-area {
        display: none;
    }
}

</style>

</head>

<body>

<div class="app">

    <div class="sidebar">

        <div class="header">

            <h2>WhatsApp</h2>

            <div class="account-menu">

                <div class="profile" title="<?= e($userName) ?>">

                    <?php if (!empty($currentUser['profile_picture'])): ?>

                        <img src="<?= e($currentUser['profile_picture']) ?>" alt="Profile">

                    <?php else: ?>

                        <?= e(strtoupper(substr($userName, 0, 1))) ?>

                    <?php endif; ?>

                </div>

                <form action="auth/logout.php" method="POST">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrf_token()) ?>"
                    >

                    <button class="logout-btn" type="submit">
                        Logout
                    </button>

                </form>

            </div>

        </div>

        <?php if ($error): ?>
            <div class="notice error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="notice success">
                <?= e($success) ?>
            </div>
        <?php endif; ?>

        <div class="add-contact">

            <h3>+ Add New Contact</h3>

            <form method="POST" action="index.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrf_token()) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="add_contact"
                >

                <input
                    type="tel"
                    name="phone"
                    placeholder="Phone number e.g. +923001234567"
                    required
                >

                <input
                    type="text"
                    name="contact_name"
                    placeholder="Contact name (optional)"
                    maxlength="100"
                >

                <button type="submit">
                    Add Contact
                </button>

            </form>

        </div>

        <div class="search">

            <input
                type="text"
                id="searchContact"
                placeholder="Search saved contacts..."
            >

        </div>

        <div class="contact-heading">
            MY CONTACTS (<?= count($contacts) ?>)
        </div>

        <div class="chat-list" id="contactList">

            <?php if (empty($contacts)): ?>

                <div class="empty">
                    You haven't saved any contacts yet.
                    <br><br>
                    Add a registered phone number to get started.
                </div>

            <?php else: ?>

                <?php foreach ($contacts as $contact): ?>

                    <?php
                        $name = !empty($contact['contact_name'])
                            ? $contact['contact_name']
                            : (!empty($contact['display_name'])
                                ? $contact['display_name']
                                : $contact['phone_number']);

                        $initial = strtoupper(substr($name, 0, 1));
                    ?>

                    <div
                        class="chat-item"
                        data-name="<?= e(strtolower($name)) ?>"
                        data-phone="<?= e($contact['phone_number']) ?>"
                    >

                        <!-- Click contact to open chat -->
                        <form
                            method="POST"
                            action="chats/open_chat.php"
                            class="open-chat-form"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="contact_user_id"
                                value="<?= (int) $contact['user_id'] ?>"
                            >

                            <button type="submit" class="open-chat-btn">

                                <div class="avatar">

                                    <?php if (!empty($contact['profile_picture'])): ?>

                                        <img
                                            src="<?= e($contact['profile_picture']) ?>"
                                            alt=""
                                        >

                                    <?php else: ?>

                                        <?= e($initial) ?>

                                    <?php endif; ?>

                                </div>

                                <div class="chat-info">

                                    <h4><?= e($name) ?></h4>

                                    <p><?= e($contact['phone_number']) ?></p>

                                </div>

                            </button>

                        </form>

                        <!-- Remove contact -->
                        <form
                            method="POST"
                            action="index.php"
                            class="remove-form"
                            onsubmit="return confirm('Remove this contact?');"
                        >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= e(csrf_token()) ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="remove_contact"
                            >

                            <input
                                type="hidden"
                                name="contact_id"
                                value="<?= (int) $contact['contact_id'] ?>"
                            >

                            <button class="remove-btn" type="submit">
                                Remove
                            </button>

                        </form>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </div>

    <div class="chat-area">

        <div class="chat-header">

            <div class="avatar">
                <?= e(strtoupper(substr($userName, 0, 1))) ?>
            </div>

            <div>
                <h4><?= e($userName) ?></h4>
                <p>Your WhatsApp Clone account</p>
            </div>

        </div>

        <div class="welcome">

            <h2>WhatsApp Clone</h2>

            <p>
                Your contacts will appear on the left side.
                <br>
                Add a registered phone number to start building your contact list.
                <br><br>
                Messaging will be connected in the next development stage.
            </p>

        </div>

    </div>

</div>

<script>

const searchInput = document.getElementById('searchContact');

searchInput.addEventListener('input', function () {

    const search = this.value.toLowerCase().trim();

    document.querySelectorAll('.chat-item').forEach(function (item) {

        const name = item.dataset.name || '';
        const phone = item.dataset.phone || '';

        item.style.display =
            name.includes(search) || phone.includes(search)
                ? 'flex'
                : 'none';

    });

});

</script>

</body>
</html>
