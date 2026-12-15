
<?php

require_once __DIR__ . '/config/database.php';

// Check login session.
if (empty($_SESSION['user_id'])) {
    redirect('auth/login.php');
}

// Fetch logged-in user.
try {

    $stmt = $conn->prepare(
        "SELECT id, phone_number, display_name
         FROM users
         WHERE id = ? AND is_verified = 1
         LIMIT 1"
    );

    $stmt->execute([(int) $_SESSION['user_id']]);

    $currentUser = $stmt->fetch();

    if (!$currentUser) {
        $_SESSION = [];
        session_destroy();

        redirect('auth/login.php');
    }

} catch (PDOException $e) {

    error_log($e->getMessage());

    exit('Unable to load your account. Please try again.');
}

// Display name.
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

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="assets/css/auth.css">
    <link rel="stylesheet" href="assets/css/chat.css">
    <link rel="stylesheet" href="assets/css/responsive.css">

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
            justify-content: center;
            align-items: center;
        }

        .app {
            width: 95%;
            height: 95vh;
            background: white;
            display: flex;
            overflow: hidden;
            border-radius: 8px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.15);
        }

        .sidebar {
            width: 35%;
            min-width: 300px;
            border-right: 1px solid #ddd;
            display: flex;
            flex-direction: column;
        }

        .header {
            height: 65px;
            background: #f0f2f5;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 18px;
        }

        .header h2 {
            color: #075e54;
            font-size: 21px;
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
        }

        .search {
            padding: 12px;
            background: white;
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

        .chat-list {
            overflow-y: auto;
            flex: 1;
        }

        .chat-item {
            display: flex;
            align-items: center;
            padding: 14px;
            gap: 12px;
            cursor: pointer;
            border-bottom: 1px solid #f0f0f0;
        }

        .chat-item:hover,
        .chat-item.active {
            background: #f0f2f5;
        }

        .avatar {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: #dce8e5;
            color: #075e54;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            flex-shrink: 0;
        }

        .chat-info {
            flex: 1;
            min-width: 0;
        }

        .chat-info h4 {
            font-size: 15px;
            margin-bottom: 6px;
        }

        .chat-info p {
            font-size: 13px;
            color: #667781;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
        }

        .chat-area {
            flex: 1;
            display: flex;
            flex-direction: column;
            background: #efeae2;
            min-width: 0;
        }

        .chat-header {
            height: 65px;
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

        .messages {
            flex: 1;
            padding: 25px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .message {
            max-width: 70%;
            padding: 11px 14px;
            border-radius: 9px;
            font-size: 14px;
            line-height: 1.5;
            word-break: break-word;
        }

        .received {
            background: white;
            align-self: flex-start;
        }

        .sent {
            background: #d9fdd3;
            align-self: flex-end;
        }

        .message-time {
            display: block;
            font-size: 10px;
            color: #667781;
            text-align: right;
            margin-top: 5px;
        }

        .message-input {
            min-height: 65px;
            background: #f0f2f5;
            display: flex;
            align-items: center;
            padding: 10px 15px;
            gap: 10px;
        }

        .message-input input {
            flex: 1;
            padding: 13px;
            border: none;
            outline: none;
            border-radius: 8px;
            font-size: 14px;
        }

        .message-input button {
            border: none;
            background: #075e54;
            color: white;
            padding: 13px 19px;
            border-radius: 8px;
            cursor: pointer;
        }

        .message-input button:hover {
            background: #064c44;
        }

        .account-menu {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .account-menu form {
            margin: 0;
        }

        .logout-btn {
            background: #075e54;
            color: white;
            border: none;
            padding: 9px 12px;
            border-radius: 6px;
            cursor: pointer;
        }

        .logout-btn:hover {
            background: #064c44;
        }

        @media(max-width: 700px) {

            .app {
                width: 100%;
                height: 100vh;
                border-radius: 0;
            }

            .sidebar {
                width: 100%;
                min-width: 0;
            }

            .chat-area {
                display: none;
            }

            .logout-btn {
                font-size: 12px;
                padding: 8px;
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

                <div class="profile"
                     title="<?= e($userName) ?>">

                    <?= e(strtoupper(substr($userName, 0, 1))) ?>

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

        <div class="search">

            <input
                type="text"
                id="searchChat"
                placeholder="Search or start a new chat..."
            >

        </div>

        <div class="chat-list" id="chatList">

            <div class="chat-item active"
                 data-name="Ali Ahmed"
                 onclick="openChat('Ali Ahmed', 'A', this)">

                <div class="avatar">A</div>

                <div class="chat-info">
                    <h4>Ali Ahmed</h4>
                    <p>Hey! How are you?</p>
                </div>

            </div>

            <div class="chat-item"
                 data-name="Sara Khan"
                 onclick="openChat('Sara Khan', 'S', this)">

                <div class="avatar">S</div>

                <div class="chat-info">
                    <h4>Sara Khan</h4>
                    <p>See you tomorrow!</p>
                </div>

            </div>

            <div class="chat-item"
                 data-name="Ahmed Raza"
                 onclick="openChat('Ahmed Raza', 'A', this)">

                <div class="avatar">A</div>

                <div class="chat-info">
                    <h4>Ahmed Raza</h4>
                    <p>Thank you!</p>
                </div>

            </div>

        </div>

    </div>

    <div class="chat-area">

        <div class="chat-header">

            <div class="avatar" id="chatAvatar">A</div>

            <div>
                <h4 id="chatName">Ali Ahmed</h4>
                <p>Demo conversation</p>
            </div>

        </div>

        <div class="messages" id="messages">

            <div class="message received">
                Hey! How are you?
                <span class="message-time">10:30 AM</span>
            </div>

            <div class="message sent">
                I'm fine. What about you?
                <span class="message-time">10:31 AM</span>
            </div>

            <div class="message received">
                I'm doing great!
                <span class="message-time">10:32 AM</span>
            </div>

        </div>

        <div class="message-input">

            <input
                type="text"
                id="messageInput"
                placeholder="Type a message..."
            >

            <button onclick="sendMessage()">Send</button>

        </div>

    </div>

</div>

<script src="assets/js/app.js"></script>
<script src="assets/js/chat.js"></script>
<script src="assets/js/contacts.js"></script>
<script src="assets/js/notifications.js"></script>
<script src="assets/js/calls.js"></script>

<script>

// Open selected conversation.

function openChat(name, initial, element) {

    document.getElementById("chatName").textContent = name;

    document.getElementById("chatAvatar").textContent = initial;

    const messages = document.getElementById("messages");

    messages.innerHTML = "";

    document.querySelectorAll(".chat-item").forEach(item => {
        item.classList.remove("active");
    });

    element.classList.add("active");

    const message = document.createElement("div");

    message.className = "message received";

    message.textContent = "Start a conversation with " + name;

    messages.appendChild(message);
}


// Send message (frontend demo only).

function sendMessage() {

    const input = document.getElementById("messageInput");

    const text = input.value.trim();

    if (text === "") {
        return;
    }

    const message = document.createElement("div");

    message.className = "message sent";

    message.appendChild(document.createTextNode(text));

    const time = document.createElement("span");

    time.className = "message-time";

    time.textContent = new Date().toLocaleTimeString([], {
        hour: "2-digit",
        minute: "2-digit"
    });

    message.appendChild(time);

    const messages = document.getElementById("messages");

    messages.appendChild(message);

    input.value = "";

    messages.scrollTop = messages.scrollHeight;
}


// Enter key to send message.

document.getElementById("messageInput").addEventListener(
    "keydown",
    function(event) {

        if (event.key === "Enter") {
            sendMessage();
        }

    }
);


// Search conversations.

document.getElementById("searchChat").addEventListener(
    "input",
    function() {

        const search = this.value.toLowerCase();

        document.querySelectorAll(".chat-item").forEach(item => {

            const name = item.dataset.name.toLowerCase();

            item.style.display = name.includes(search) ? "flex" : "none";

        });

    }
);

</script>

</body>
</html>
