
<?php

require_once __DIR__ . '/config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('auth/login.php');
}

$userId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

// FETCH CURRENT USER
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


// HANDLE CONTACT ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();

    $action = $_POST['action'] ?? '';

    try {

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

                    $check->execute([$userId, $contactUser['id']]);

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

        } elseif ($action === 'remove_contact') {

            $contactId = (int) ($_POST['contact_id'] ?? 0);

            if ($contactId <= 0) {
                $error = 'Invalid contact selected.';

            } else {

                $delete = $conn->prepare(
                    "DELETE FROM contacts
                     WHERE id = ? AND user_id = ?"
                );

                $delete->execute([$contactId, $userId]);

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


// SUCCESS MESSAGES
if (isset($_GET['contact_added'])) {
    $success = 'Contact added successfully.';
}

if (isset($_GET['contact_removed'])) {
    $success = 'Contact removed successfully.';
}


// FETCH SAVED CONTACTS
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

$userInitial = strtoupper(substr($userName, 0, 1));

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>WhatsApp Clone</title>

    <link rel="stylesheet" href="assests/css/style.css">
    <link rel="stylesheet" href="assests/css/chat.css">
    <link rel="stylesheet" href="assests/css/responsive.css">

    <style>

        /* GENERAL NAVIGATION */

        .nav-sidebar {
            overflow-y: auto;
        }

        .nav-top {
            overflow-y: auto;
            scrollbar-width: none;
        }

        .nav-top::-webkit-scrollbar {
            display: none;
        }

        .nav-item {
            flex-shrink: 0;
        }

        .nav-bottom {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 12px;
            padding-bottom: 12px;
        }

        .nav-bottom .nav-item {
            border: none;
            cursor: pointer;
        }

        .nav-bottom .profile {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            overflow: hidden;
            background: #202c33;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #00a884;
            font-size: 16px;
        }

        .nav-bottom .profile img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }


        /* SECTION PANELS */

        .section-panel {
            width: 100%;
            height: 100%;
            flex-direction: column;
            background: #0b141a;
            color: #e9edef;
            overflow-y: auto;
        }

        .section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 25px 30px;
            border-bottom: 1px solid #202c33;
        }

        .section-header h2 {
            color: #e9edef;
            font-size: 22px;
        }

        .section-content {
            padding: 25px 30px;
        }

        .section-empty {
            text-align: center;
            padding: 65px 20px;
            background: #111b21;
            border-radius: 12px;
            margin-top: 20px;
        }

        .section-empty p {
            color: #8696a0;
            font-size: 14px;
        }

        .section-empty h3 {
            color: #e9edef;
            margin-bottom: 10px;
        }


        /* PROFILE */

        .profile-card {
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 35px 20px;
        }

        .profile-large {
            width: 130px;
            height: 130px;
            border-radius: 50%;
            overflow: hidden;
            background: #202c33;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #00a884;
            font-size: 48px;
            margin-bottom: 20px;
        }

        .profile-large img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .profile-name {
            color: #e9edef;
            font-size: 22px;
            margin-bottom: 8px;
        }

        .profile-phone {
            color: #8696a0;
            font-size: 14px;
        }

        .profile-details {
            background: #111b21;
            border-radius: 12px;
            padding: 22px;
            margin-top: 15px;
        }

        .profile-detail {
            padding: 12px 0;
        }

        .profile-detail:not(:last-child) {
            border-bottom: 1px solid #202c33;
        }

        .profile-detail small {
            display: block;
            color: #8696a0;
            font-size: 12px;
            margin-bottom: 9px;
        }

        .profile-detail h3 {
            color: #e9edef;
            font-size: 15px;
            font-weight: 500;
        }


        /* SETTINGS */

        .settings-item {
            display: flex;
            align-items: center;
            gap: 18px;
            padding: 18px;
            background: #111b21;
            border-radius: 12px;
            margin-bottom: 12px;
            transition: background 0.2s;
        }

        .settings-item:hover {
            background: #202c33;
        }

        .settings-icon {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: #202c33;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .settings-item h3 {
            color: #e9edef;
            font-size: 15px;
            margin-bottom: 5px;
        }

        .settings-item p {
            color: #8696a0;
            font-size: 12px;
        }

        .logout-setting button {
            background: none;
            border: none;
            color: #f15c6d;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            padding: 0;
        }


        @media (max-height: 600px) {
            .nav-top {
                gap: 6px;
            }
        }

        @media (max-width: 600px) {
            .section-header {
                padding: 20px;
            }

            .section-content {
                padding: 18px;
            }
        }

    </style>

</head>

<body>

<div class="app">


    <!-- VERTICAL NAVIGATION -->

    <nav class="nav-sidebar">

        <div class="nav-top">

            <button type="button" class="nav-item active"
                data-section="chats" title="Chats">
                💬
            </button>

            <button type="button" class="nav-item"
                data-section="updates" title="Updates">
                ◉
            </button>

            <button type="button" class="nav-item"
                data-section="calls" title="Calls">
                ☎
            </button>

            <button type="button" class="nav-item"
                data-section="channels" title="Channels">
                ◈
            </button>

            <button type="button" class="nav-item"
                data-section="communities" title="Communities">
                👥
            </button>

            <button type="button" class="nav-item"
                data-section="meta" title="Meta AI">
                ✦
            </button>

            <button type="button" class="nav-item"
                data-section="gallery" title="Gallery">
                ▧
            </button>

        </div>


        <!-- PROFILE AND SETTINGS NAVIGATION -->

        <div class="nav-bottom">

            <button type="button" class="nav-item"
                data-section="profile" title="Profile">

                <div class="profile">

                    <?php if (!empty($currentUser['profile_picture'])): ?>

                        <img src="<?= e($currentUser['profile_picture']) ?>" alt="Profile">

                    <?php else: ?>

                        <?= e($userInitial) ?>

                    <?php endif; ?>

                </div>

            </button>


            <button type="button" class="nav-item"
                data-section="settings" title="Settings">
                ⚙
            </button>

        </div>

    </nav>



    <!-- CONTACT SIDEBAR -->

    <div class="sidebar" id="chatSidebar">

        <div class="header">

            <h2>Chats</h2>

            <div class="account-menu">

                <form action="auth/logout.php" method="POST">

                    <input type="hidden" name="csrf_token"
                        value="<?= e(csrf_token()) ?>">

                    <button class="logout-btn" type="submit">
                        Logout
                    </button>

                </form>

            </div>

        </div>


        <?php if ($error): ?>
            <div class="notice error"><?= e($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="notice success"><?= e($success) ?></div>
        <?php endif; ?>


        <!-- ADD CONTACT -->

        <div class="add-contact">

            <h3>+ Add New Contact</h3>

            <form method="POST" action="index.php">

                <input type="hidden" name="csrf_token"
                    value="<?= e(csrf_token()) ?>">

                <input type="hidden" name="action" value="add_contact">

                <input type="tel" name="phone"
                    placeholder="Phone number e.g. +923001234567" required>

                <input type="text" name="contact_name"
                    placeholder="Contact name (optional)" maxlength="100">

                <button type="submit">Add Contact</button>

            </form>

        </div>


        <!-- SEARCH -->

        <div class="search">

            <input type="text" id="searchContact"
                placeholder="Search contacts...">

        </div>


        <div class="contact-heading">
            MY CONTACTS (<?= count($contacts) ?>)
        </div>


        <!-- CONTACT LIST -->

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

                    <div class="chat-item"
                        data-name="<?= e(strtolower($name)) ?>"
                        data-phone="<?= e($contact['phone_number']) ?>">

                        <form method="POST"
                            action="chats/open_chat.php"
                            class="open-chat-form">

                            <input type="hidden" name="csrf_token"
                                value="<?= e(csrf_token()) ?>">

                            <input type="hidden" name="contact_user_id"
                                value="<?= (int) $contact['user_id'] ?>">

                            <button type="submit" class="open-chat-btn">

                                <div class="avatar">

                                    <?php if (!empty($contact['profile_picture'])): ?>

                                        <img src="<?= e($contact['profile_picture']) ?>" alt="">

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


                        <form method="POST"
                            action="index.php"
                            class="remove-form"
                            onsubmit="return confirm('Remove this contact?');">

                            <input type="hidden" name="csrf_token"
                                value="<?= e(csrf_token()) ?>">

                            <input type="hidden" name="action"
                                value="remove_contact">

                            <input type="hidden" name="contact_id"
                                value="<?= (int) $contact['contact_id'] ?>">

                            <button class="remove-btn" type="submit">
                                Remove
                            </button>

                        </form>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </div>



    <!-- MAIN CONTENT AREA -->

    <div class="chat-area" id="mainPanel">


        <!-- DEFAULT CHAT SCREEN -->

        <div class="welcome" id="chatWelcome">

            <h2>WhatsApp Clone</h2>

            <p>
                Your contacts will appear on the left side.
                <br>
                Add a registered phone number to start building your contact list.
                <br><br>
                Select a contact to start chatting.
            </p>

        </div>



        <!-- UPDATES -->

        <div class="section-panel" id="updatesPanel" style="display:none;">

            <div class="section-header">
                <h2>Updates</h2>
                <span>◉</span>
            </div>

            <div class="section-content">

                <h3 style="margin-bottom:18px;">Status</h3>

                <div style="display:flex;align-items:center;gap:15px;padding:16px;background:#202c33;border-radius:12px;">

                    <div style="width:55px;height:55px;border:2px dashed #00a884;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:25px;color:#00a884;">
                        +
                    </div>

                    <div>
                        <h4>My Status</h4>
                        <p style="color:#8696a0;font-size:12px;margin-top:5px;">
                            Share a photo or text update
                        </p>
                    </div>

                </div>

                <h3 style="color:#8696a0;font-size:13px;margin:25px 0 15px;">
                    RECENT UPDATES
                </h3>

                <div class="section-empty">
                    <h3>No updates yet</h3>
                    <p>Your contacts' status updates will appear here.</p>
                </div>

            </div>

        </div>



        <!-- CALLS -->

        <div class="section-panel" id="callsPanel" style="display:none;">

            <div class="section-header">
                <h2>Calls</h2>
                <span>☎</span>
            </div>

            <div class="section-content">

                <h3 style="margin-bottom:18px;">Recent Calls</h3>

                <div style="display:flex;align-items:center;gap:15px;padding:16px;background:#202c33;border-radius:12px;">

                    <div style="width:48px;height:48px;background:#2a3942;border-radius:50%;display:flex;align-items:center;justify-content:center;color:#00a884;font-size:22px;">
                        ☎
                    </div>

                    <div>
                        <h4>Your recent calls</h4>
                        <p style="color:#8696a0;font-size:12px;margin-top:5px;">
                            Your call history will appear here.
                        </p>
                    </div>

                </div>

                <div class="section-empty">
                    <h3>No calls yet</h3>
                    <p>Your voice and video call history will appear here.</p>
                </div>

            </div>

        </div>



        <!-- CHANNELS -->

        <div class="section-panel" id="channelsPanel" style="display:none;">

            <div class="section-header">
                <h2>Channels</h2>
                <span>◈</span>
            </div>

            <div class="section-content">

                <div class="section-empty">
                    <h3>Stay updated with channels</h3>
                    <p>Follow channels to receive updates from people and organizations.</p>
                    <p style="margin-top:12px;">Channel functionality is not connected yet.</p>
                </div>

            </div>

        </div>



        <!-- COMMUNITIES -->

        <div class="section-panel" id="communitiesPanel" style="display:none;">

            <div class="section-header">
                <h2>Communities</h2>
                <span>👥</span>
            </div>

            <div class="section-content">

                <div class="section-empty">
                    <h3>Bring groups together</h3>
                    <p>Communities help organize related groups.</p>
                    <p style="margin-top:12px;">Community functionality is not connected yet.</p>
                </div>

            </div>

        </div>



        <!-- META AI -->

        <div class="section-panel" id="metaPanel" style="display:none;">

            <div class="section-header">
                <h2>Meta AI</h2>
                <span style="color:#00a884;">✦</span>
            </div>

            <div class="section-content">

                <div class="section-empty">
                    <h3 style="color:#00a884;">✦ Meta AI</h3>
                    <p>Your AI assistant section.</p>
                    <p style="margin-top:12px;">AI functionality is not connected yet.</p>
                </div>

            </div>

        </div>



        <!-- GALLERY -->

        <div class="section-panel" id="galleryPanel" style="display:none;">

            <div class="section-header">
                <h2>Gallery</h2>
                <span>▧</span>
            </div>

            <div class="section-content">

                <div class="section-empty">
                    <h3>Your media gallery</h3>
                    <p>Photos and videos shared in chats will appear here.</p>
                    <p style="margin-top:12px;">Gallery functionality is not connected yet.</p>
                </div>

            </div>

        </div>



        <!-- PROFILE PANEL -->

        <div class="section-panel" id="profilePanel" style="display:none;">

            <div class="section-header">
                <h2>Profile</h2>
                <span>👤</span>
            </div>

            <div class="section-content">

                <div class="profile-card">

                    <div class="profile-large">

                        <?php if (!empty($currentUser['profile_picture'])): ?>

                            <img src="<?= e($currentUser['profile_picture']) ?>"
                                 alt="Profile Picture">

                        <?php else: ?>

                            <?= e($userInitial) ?>

                        <?php endif; ?>

                    </div>

                    <h2 class="profile-name">
                        <?= e($userName) ?>
                    </h2>

                    <p class="profile-phone">
                        <?= e($currentUser['phone_number']) ?>
                    </p>

                </div>


                <div class="profile-details">

                    <div class="profile-detail">

                        <small>YOUR NAME</small>

                        <h3><?= e($userName) ?></h3>

                    </div>


                    <div class="profile-detail">

                        <small>PHONE NUMBER</small>

                        <h3><?= e($currentUser['phone_number']) ?></h3>

                    </div>


                    <div class="profile-detail">

                        <small>ABOUT</small>

                        <h3>Hey there! I am using WhatsApp.</h3>

                    </div>

                </div>

            </div>

        </div>



        <!-- SETTINGS PANEL -->

        <div class="section-panel" id="settingsPanel" style="display:none;">

            <div class="section-header">
                <h2>Settings</h2>
                <span>⚙</span>
            </div>

            <div class="section-content">


                <div class="settings-item">

                    <div class="settings-icon">👤</div>

                    <div>
                        <h3>Account</h3>
                        <p>Manage your account information</p>
                    </div>

                </div>


                <div class="settings-item">

                    <div class="settings-icon">🔒</div>

                    <div>
                        <h3>Privacy</h3>
                        <p>Control who can see your information</p>
                    </div>

                </div>


                <div class="settings-item">

                    <div class="settings-icon">💬</div>

                    <div>
                        <h3>Chats</h3>
                        <p>Chat settings and preferences</p>
                    </div>

                </div>


                <div class="settings-item">

                    <div class="settings-icon">🔔</div>

                    <div>
                        <h3>Notifications</h3>
                        <p>Manage message and call notifications</p>
                    </div>

                </div>


                <div class="settings-item">

                    <div class="settings-icon">📁</div>

                    <div>
                        <h3>Storage and Data</h3>
                        <p>Manage storage and data usage</p>
                    </div>

                </div>


                <div class="settings-item">

                    <div class="settings-icon">❔</div>

                    <div>
                        <h3>Help</h3>
                        <p>Help center and contact support</p>
                    </div>

                </div>


                <div class="settings-item logout-setting">

                    <div class="settings-icon">↪</div>

                    <div>

                        <form action="auth/logout.php" method="POST">

                            <input type="hidden" name="csrf_token"
                                value="<?= e(csrf_token()) ?>">

                            <button type="submit">
                                Logout
                            </button>

                        </form>

                        <p>Log out of your account</p>

                    </div>

                </div>

            </div>

        </div>


    </div>

</div>



<!-- JAVASCRIPT -->

<script>


// CONTACT SEARCH

const searchInput = document.getElementById('searchContact');

if (searchInput) {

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

}



// NAVIGATION

const navButtons = document.querySelectorAll('.nav-item');

const sidebar = document.getElementById('chatSidebar');
const mainPanel = document.getElementById('mainPanel');

const sections = {

    chats: document.getElementById('chatWelcome'),

    updates: document.getElementById('updatesPanel'),

    calls: document.getElementById('callsPanel'),

    channels: document.getElementById('channelsPanel'),

    communities: document.getElementById('communitiesPanel'),

    meta: document.getElementById('metaPanel'),

    gallery: document.getElementById('galleryPanel'),

    profile: document.getElementById('profilePanel'),

    settings: document.getElementById('settingsPanel')

};



function showSection(section) {

    // UPDATE ACTIVE NAVIGATION

    navButtons.forEach(function (button) {

        button.classList.toggle(
            'active',
            button.dataset.section === section
        );

    });


    // HIDE ALL CONTENT PANELS

    Object.values(sections).forEach(function (panel) {

        if (panel) {
            panel.style.display = 'none';
        }

    });


    // SHOW CONTACT SIDEBAR ONLY FOR CHATS

    sidebar.style.display = section === 'chats' ? 'flex' : 'none';


    // SHOW SELECTED PANEL

    mainPanel.style.display = 'flex';

    if (sections[section]) {
        sections[section].style.display = 'flex';
    }

}



// NAVIGATION BUTTON EVENTS

navButtons.forEach(function (button) {

    button.addEventListener('click', function () {

        showSection(this.dataset.section);

    });

});


</script>

</body>
</html>
