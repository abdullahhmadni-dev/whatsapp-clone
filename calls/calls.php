
<?php
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function callResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function callInput(string $key, $default = '')
{
    return $_POST[$key] ?? $default;
}

function callParticipant(PDO $conn, int $callId, int $userId): bool
{
    $stmt = $conn->prepare(
        "SELECT id FROM call_participants
         WHERE call_id = ? AND user_id = ?
         LIMIT 1"
    );
    $stmt->execute([$callId, $userId]);

    return (bool) $stmt->fetchColumn();
}

if (empty($_SESSION['user_id'])) {
    callResponse([
        'success' => false,
        'message' => 'Please log in again.'
    ], 401);
}

$currentUserId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    callResponse([
        'success' => false,
        'message' => 'Invalid request method.'
    ], 405);
}

try {
    verify_csrf();

    $action = trim((string) callInput('action'));

    /*
    |--------------------------------------------------------------------------
    | START CALL
    |--------------------------------------------------------------------------
    */

    if ($action === 'start') {
        $chatId = (int) callInput('chat_id');
        $callType = (string) callInput('call_type');

        if ($chatId <= 0 || !in_array($callType, ['voice', 'video'], true)) {
            callResponse([
                'success' => false,
                'message' => 'Invalid chat or call type.'
            ], 422);
        }

        // Confirm that the current user belongs to this private chat.
        $stmt = $conn->prepare(
            "SELECT other_member.user_id
             FROM chats c
             INNER JOIN chat_members me
                ON me.chat_id = c.id
               AND me.user_id = ?
               AND me.left_at IS NULL
             INNER JOIN chat_members other_member
                ON other_member.chat_id = c.id
               AND other_member.user_id != ?
               AND other_member.left_at IS NULL
             WHERE c.id = ?
               AND c.chat_type = 'private'
             LIMIT 1"
        );

        $stmt->execute([
            $currentUserId,
            $currentUserId,
            $chatId
        ]);

        $receiverId = (int) $stmt->fetchColumn();

        if ($receiverId <= 0) {
            callResponse([
                'success' => false,
                'message' => 'Chat not found or access denied.'
            ], 403);
        }

        // Do not create another call while either user is already in a call.
        $stmt = $conn->prepare(
            "SELECT cp.call_id
             FROM call_participants cp
             INNER JOIN calls c ON c.id = cp.call_id
             WHERE cp.user_id IN (?, ?)
               AND c.call_status IN ('initiated', 'ringing', 'answered')
             LIMIT 1"
        );
        $stmt->execute([$currentUserId, $receiverId]);

        if ($stmt->fetchColumn()) {
            callResponse([
                'success' => false,
                'message' => 'One of these users is already in a call.'
            ], 409);
        }

        $conn->beginTransaction();

        try {
            $stmt = $conn->prepare(
                "INSERT INTO calls
                    (caller_id, chat_id, call_type, call_status, started_at)
                 VALUES (?, ?, ?, 'ringing', NOW())"
            );

            $stmt->execute([
                $currentUserId,
                $chatId,
                $callType
            ]);

            $callId = (int) $conn->lastInsertId();

            $stmt = $conn->prepare(
                "INSERT INTO call_participants
                    (call_id, user_id, participant_status, joined_at)
                 VALUES (?, ?, 'answered', NOW()), (?, ?, 'ringing', NULL)"
            );

            $stmt->execute([
                $callId,
                $currentUserId,
                $callId,
                $receiverId
            ]);

            $conn->commit();

            callResponse([
                'success' => true,
                'call_id' => $callId,
                'receiver_id' => $receiverId,
                'call_type' => $callType,
                'message' => 'Calling...'
            ]);
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | POLL FOR INCOMING CALLS AND WEBRTC SIGNALS
    |--------------------------------------------------------------------------
    */

    if ($action === 'poll') {
        $callId = (int) callInput('call_id', 0);

        // Incoming calls for this user.
        $stmt = $conn->prepare(
            "SELECT
                c.id AS call_id,
                c.caller_id,
                c.chat_id,
                c.call_type,
                c.call_status,
                c.created_at,
                u.username,
                u.display_name,
                u.profile_picture
             FROM call_participants cp
             INNER JOIN calls c ON c.id = cp.call_id
             INNER JOIN users u ON u.id = c.caller_id
             WHERE cp.user_id = ?
               AND cp.participant_status = 'ringing'
               AND c.call_status = 'ringing'
               AND c.caller_id != ?
             ORDER BY c.id DESC
             LIMIT 1"
        );

        $stmt->execute([$currentUserId, $currentUserId]);
        $incomingCall = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $signals = [];
        $callStatus = null;

        if ($callId > 0 && callParticipant($conn, $callId, $currentUserId)) {
            $stmt = $conn->prepare(
                "SELECT call_status
                 FROM calls
                 WHERE id = ?
                 LIMIT 1"
            );
            $stmt->execute([$callId]);
            $callStatus = $stmt->fetchColumn() ?: null;

            if ($callStatus !== null) {
                $stmt = $conn->prepare(
                    "SELECT id, sender_id, signal_type, signal_data
                     FROM call_signals
                     WHERE call_id = ?
                       AND receiver_id = ?
                       AND consumed_at IS NULL
                     ORDER BY id ASC
                     LIMIT 100"
                );

                $stmt->execute([$callId, $currentUserId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $row) {
                    $signals[] = [
                        'id' => (int) $row['id'],
                        'sender_id' => (int) $row['sender_id'],
                        'signal_type' => $row['signal_type'],
                        'signal_data' => json_decode(
                            $row['signal_data'],
                            true
                        )
                    ];
                }

                if ($rows) {
                    $ids = array_map(
                        static fn($row) => (int) $row['id'],
                        $rows
                    );

                    $placeholders = implode(',', array_fill(0, count($ids), '?'));

                    $stmt = $conn->prepare(
                        "UPDATE call_signals
                         SET consumed_at = NOW()
                         WHERE id IN ($placeholders)
                           AND receiver_id = ?"
                    );

                    $stmt->execute([...$ids, $currentUserId]);
                }
            }
        }

        callResponse([
            'success' => true,
            'incoming_call' => $incomingCall,
            'signals' => $signals,
            'call_status' => $callStatus
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | SEND WEBRTC SIGNAL
    |--------------------------------------------------------------------------
    */

    if ($action === 'signal') {
        $callId = (int) callInput('call_id');
        $receiverId = (int) callInput('receiver_id');
        $signalType = (string) callInput('signal_type');
        $signalJson = (string) callInput('signal_data');

        if (
            $callId <= 0 ||
            $receiverId <= 0 ||
            !in_array($signalType, ['offer', 'answer', 'candidate'], true)
        ) {
            callResponse([
                'success' => false,
                'message' => 'Invalid signaling request.'
            ], 422);
        }

        $signalData = json_decode($signalJson, true);

        if (!is_array($signalData) || json_last_error() !== JSON_ERROR_NONE) {
            callResponse([
                'success' => false,
                'message' => 'Invalid signal data.'
            ], 422);
        }

        if (
            !callParticipant($conn, $callId, $currentUserId) ||
            !callParticipant($conn, $callId, $receiverId)
        ) {
            callResponse([
                'success' => false,
                'message' => 'You are not a participant in this call.'
            ], 403);
        }

        $stmt = $conn->prepare(
            "SELECT call_status FROM calls WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$callId]);
        $status = $stmt->fetchColumn();

        if (!in_array($status, ['ringing', 'answered'], true)) {
            callResponse([
                'success' => false,
                'message' => 'This call is no longer active.'
            ], 409);
        }

        $stmt = $conn->prepare(
            "INSERT INTO call_signals
                (call_id, sender_id, receiver_id, signal_type, signal_data)
             VALUES (?, ?, ?, ?, ?)"
        );

        $stmt->execute([
            $callId,
            $currentUserId,
            $receiverId,
            $signalType,
            json_encode($signalData, JSON_INVALID_UTF8_SUBSTITUTE)
        ]);

        callResponse([
            'success' => true,
            'message' => 'Signal sent.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ACCEPT CALL
    |--------------------------------------------------------------------------
    */

    if ($action === 'answer') {
        $callId = (int) callInput('call_id');

        if ($callId <= 0 || !callParticipant($conn, $callId, $currentUserId)) {
            callResponse([
                'success' => false,
                'message' => 'Call not found.'
            ], 404);
        }

        $stmt = $conn->prepare(
            "UPDATE calls
             SET call_status = 'answered',
                 answered_at = NOW()
             WHERE id = ?
               AND call_status = 'ringing'
               AND caller_id != ?"
        );
        $stmt->execute([$callId, $currentUserId]);

        if ($stmt->rowCount() === 0) {
            callResponse([
                'success' => false,
                'message' => 'This call is no longer available.'
            ], 409);
        }

        $stmt = $conn->prepare(
            "UPDATE call_participants
             SET participant_status = 'answered',
                 joined_at = NOW()
             WHERE call_id = ?
               AND user_id = ?"
        );
        $stmt->execute([$callId, $currentUserId]);

        callResponse([
            'success' => true,
            'message' => 'Call accepted.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | REJECT CALL
    |--------------------------------------------------------------------------
    */

    if ($action === 'reject') {
        $callId = (int) callInput('call_id');

        if ($callId <= 0 || !callParticipant($conn, $callId, $currentUserId)) {
            callResponse([
                'success' => false,
                'message' => 'Call not found.'
            ], 404);
        }

        $stmt = $conn->prepare(
            "UPDATE calls
             SET call_status = 'rejected',
                 ended_at = NOW()
             WHERE id = ?
               AND call_status = 'ringing'
               AND caller_id != ?"
        );
        $stmt->execute([$callId, $currentUserId]);

        if ($stmt->rowCount() === 0) {
            callResponse([
                'success' => false,
                'message' => 'This call is no longer ringing.'
            ], 409);
        }

        $stmt = $conn->prepare(
            "UPDATE call_participants
             SET participant_status = CASE
                    WHEN user_id = ? THEN 'rejected'
                    ELSE 'left'
                 END,
                 left_at = NOW()
             WHERE call_id = ?"
        );
        $stmt->execute([$currentUserId, $callId]);

        callResponse([
            'success' => true,
            'message' => 'Call rejected.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | END CALL
    |--------------------------------------------------------------------------
    */

    if ($action === 'end') {
        $callId = (int) callInput('call_id');

        if ($callId <= 0 || !callParticipant($conn, $callId, $currentUserId)) {
            callResponse([
                'success' => false,
                'message' => 'Call not found.'
            ], 404);
        }

        $stmt = $conn->prepare(
            "UPDATE calls
             SET call_status = 'ended',
                 ended_at = NOW(),
                 duration_seconds = CASE
                    WHEN answered_at IS NOT NULL
                    THEN TIMESTAMPDIFF(SECOND, answered_at, NOW())
                    ELSE 0
                 END
             WHERE id = ?
               AND call_status IN ('initiated', 'ringing', 'answered')"
        );
        $stmt->execute([$callId]);

        $stmt = $conn->prepare(
            "UPDATE call_participants
             SET participant_status = 'left',
                 left_at = COALESCE(left_at, NOW())
             WHERE call_id = ?"
        );
        $stmt->execute([$callId]);

        callResponse([
            'success' => true,
            'message' => 'Call ended.'
        ]);
    }

    callResponse([
        'success' => false,
        'message' => 'Unknown call action.'
    ], 400);

} catch (Throwable $e) {
    error_log('Calling API error: ' . $e->getMessage());

    callResponse([
        'success' => false,
        'message' => 'A server error occurred while processing the call.'
    ], 500);
}
