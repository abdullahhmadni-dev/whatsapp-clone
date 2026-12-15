
<?php

require_once __DIR__ . '/../config/database.php';

if (empty($_SESSION['user_id'])) {
    redirect('../auth/login.php');
}

$userId = (int) $_SESSION['user_id'];

$stmt = $conn->prepare(
    "SELECT
        c.id AS chat_id,
        u.id AS contact_id,
        COALESCE(ct.contact_name, u.display_name, u.phone_number) AS contact_name,
        u.phone_number,
        u.profile_picture
     FROM chat_members mine
     INNER JOIN chats c ON c.id = mine.chat_id
     INNER JOIN chat_members other
        ON other.chat_id = c.id
        AND other.user_id != mine.user_id
     INNER JOIN users u ON u.id = other.user_id
     LEFT JOIN contacts ct
        ON ct.user_id = mine.user_id
        AND ct.contact_user_id = u.id
     WHERE mine.user_id = ?
       AND mine.left_at IS NULL
       AND c.chat_type = 'private'
       AND other.left_at IS NULL
     ORDER BY c.updated_at DESC"
);

$stmt->execute([$userId]);
$chats = $stmt->fetchAll();

$contactsStmt = $conn->prepare(
    "SELECT
        c.contact_user_id,
        COALESCE(c.contact_name, u.display_name, u.phone_number) AS contact_name,
        u.phone_number
     FROM contacts c
     INNER JOIN users u ON u.id = c.contact_user_id
     WHERE c.user_id = ?
     ORDER BY contact_name ASC"
);

$contactsStmt->execute([$userId]);
$contacts = $contactsStmt->fetchAll();

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Chats</title>

<style>
* {
    box-sizing: border-box;
    font-family: Arial, sans-serif;
}

body {
    margin: 0;
    background: #f0f2f5;
    color: #222;
}

.container {
    max-width: 850px;
    margin: 35px auto;
    padding: 20px;
}

h2 {
    color: #075e54;
}

.section {
    background: white;
    padding: 20px;
    margin-top: 20px;
    border-radius: 10px;
}

.item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 14px 5px;
    border-bottom: 1px solid #eee;
    gap: 12px;
}

.item:last-child {
    border-bottom: none;
}

.info {
    min-width: 0;
}

.info strong {
    display: block;
    margin-bottom: 5px;
}

.info small {
    color: #667781;
}

button {
    border: none;
    background: #075e54;
    color: white;
    padding: 10px 15px;
    border-radius: 6px;
    cursor: pointer;
}

button:hover {
    background: #064c44;
}

.empty {
    color: #667781;
    padding: 15px 0;
}

.back {
    color: #075e54;
    text-decoration: none;
}
</style>
</head>

<body>

<div class="container">

    <a class="back" href="../index.php">← Back to Home</a>

    <h2>My Chats</h2>

    <div class="section">

        <h3>Existing Conversations</h3>

        <?php if (empty($chats)): ?>

            <p class="empty">You haven't started any conversations yet.</p>

        <?php else: ?>

            <?php foreach ($chats as $chat): ?>

                <div class="item">

                    <div class="info">
                        <strong><?= e($chat['contact_name']) ?></strong>
                        <small><?= e($chat['phone_number']) ?></small>
                    </div>

                    <a href="chat.php?id=<?= (int) $chat['chat_id'] ?>">
                        <button type="button">Open Chat</button>
                    </a>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

    <div class="section">

        <h3>Start a New Conversation</h3>

        <?php if (empty($contacts)): ?>

            <p class="empty">Add contacts before starting a conversation.</p>

        <?php else: ?>

            <?php foreach ($contacts as $contact): ?>

                <div class="item">

                    <div class="info">
                        <strong><?= e($contact['contact_name']) ?></strong>
                        <small><?= e($contact['phone_number']) ?></small>
                    </div>

                    <form method="POST" action="open_chat.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="contact_id"
                            value="<?= (int) $contact['contact_user_id'] ?>"
                        >

                        <button type="submit">Open Chat</button>

                    </form>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
