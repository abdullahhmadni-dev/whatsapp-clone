-- =====================================================
-- WHATSAPP CLONE - COMPLETE DATABASE
-- Database: whatsapp_clone
-- MySQL 8.0+
-- =====================================================

CREATE DATABASE IF NOT EXISTS whatsapp_clone
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE whatsapp_clone;

-- =====================================================
-- 1. USERS
-- =====================================================

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    phone_number VARCHAR(20) NOT NULL UNIQUE,
    username VARCHAR(50) NOT NULL,
    display_name VARCHAR(100),
    password_hash VARCHAR(255) NOT NULL,
    profile_picture VARCHAR(255) DEFAULT NULL,
    about TEXT,
    is_verified BOOLEAN DEFAULT FALSE,
    is_online BOOLEAN DEFAULT FALSE,
    last_seen DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- =====================================================
-- 2. OTP VERIFICATIONS
-- =====================================================

CREATE TABLE otp_verifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED DEFAULT NULL,
    phone_number VARCHAR(20) NOT NULL,
    otp_hash VARCHAR(255) NOT NULL,
    purpose ENUM('registration','login','recovery') NOT NULL,
    expires_at DATETIME NOT NULL,
    verified_at DATETIME DEFAULT NULL,
    attempts INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    INDEX idx_otp_phone (phone_number),
    INDEX idx_otp_expiry (expires_at)
) ENGINE=InnoDB;

-- =====================================================
-- 3. USER SESSIONS
-- =====================================================

CREATE TABLE user_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    session_token_hash VARCHAR(255) NOT NULL,
    device_name VARCHAR(150) DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    last_active DATETIME DEFAULT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    INDEX idx_session_user (user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 4. USER PRIVACY
-- =====================================================

CREATE TABLE user_privacy (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL UNIQUE,

    last_seen_visibility ENUM(
        'everyone','contacts','nobody'
    ) DEFAULT 'everyone',

    profile_photo_visibility ENUM(
        'everyone','contacts','nobody'
    ) DEFAULT 'everyone',

    about_visibility ENUM(
        'everyone','contacts','nobody'
    ) DEFAULT 'everyone',

    read_receipts BOOLEAN DEFAULT TRUE,

    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================
-- 5. CONTACTS
-- =====================================================

CREATE TABLE contacts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    contact_user_id BIGINT UNSIGNED NOT NULL,
    contact_name VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (contact_user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_contact (user_id, contact_user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 6. BLOCKED USERS
-- =====================================================

CREATE TABLE blocked_users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    blocker_id BIGINT UNSIGNED NOT NULL,
    blocked_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (blocker_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (blocked_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_block (blocker_id, blocked_id)
) ENGINE=InnoDB;

-- =====================================================
-- 7. CHATS
-- =====================================================

CREATE TABLE chats (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_type ENUM('private','group') DEFAULT 'private',
    created_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================
-- 8. CHAT MEMBERS
-- =====================================================

CREATE TABLE chat_members (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    role ENUM('member','admin','owner') DEFAULT 'member',

    joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    left_at DATETIME DEFAULT NULL,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_chat_member (chat_id, user_id),
    INDEX idx_member_user (user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 9. GROUP DETAILS
-- =====================================================

CREATE TABLE group_details (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL UNIQUE,
    group_name VARCHAR(100) NOT NULL,
    group_description TEXT,
    group_picture VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================
-- 10. MESSAGES
-- =====================================================

CREATE TABLE messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,

    message_type ENUM(
        'text','image','video','document',
        'audio','voice','system'
    ) DEFAULT 'text',

    message_body TEXT DEFAULT NULL,

    reply_to BIGINT UNSIGNED DEFAULT NULL,
    forwarded_from BIGINT UNSIGNED DEFAULT NULL,

    is_edited BOOLEAN DEFAULT FALSE,
    edited_at DATETIME DEFAULT NULL,

    is_deleted BOOLEAN DEFAULT FALSE,
    deleted_at DATETIME DEFAULT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE,

    FOREIGN KEY (sender_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (reply_to) REFERENCES messages(id)
        ON DELETE SET NULL,

    FOREIGN KEY (forwarded_from) REFERENCES messages(id)
        ON DELETE SET NULL,

    INDEX idx_chat_messages (chat_id, created_at),
    INDEX idx_sender (sender_id)
) ENGINE=InnoDB;

-- =====================================================
-- 11. MESSAGE RECEIPTS
-- =====================================================

CREATE TABLE message_receipts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    status ENUM('delivered','read') NOT NULL,
    delivered_at DATETIME DEFAULT NULL,
    read_at DATETIME DEFAULT NULL,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_message_receipt (message_id, user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 12. MESSAGE EDIT HISTORY
-- =====================================================

CREATE TABLE message_edits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    old_message_body TEXT NOT NULL,
    edited_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================
-- 13. STARRED MESSAGES
-- =====================================================

CREATE TABLE starred_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_star (user_id, message_id)
) ENGINE=InnoDB;

-- =====================================================
-- 14. PINNED MESSAGES
-- =====================================================

CREATE TABLE pinned_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NOT NULL,
    pinned_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    FOREIGN KEY (pinned_by) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_pinned_message (chat_id, message_id)
) ENGINE=InnoDB;

-- =====================================================
-- 15. MESSAGE ATTACHMENTS
-- =====================================================

CREATE TABLE message_attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,

    file_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NOT NULL,
    mime_type VARCHAR(100) DEFAULT NULL,
    file_size BIGINT UNSIGNED DEFAULT 0,

    duration_seconds INT DEFAULT NULL,
    thumbnail_path VARCHAR(500) DEFAULT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================
-- 16. STATUSES
-- =====================================================

CREATE TABLE statuses (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,

    status_type ENUM('text','image','video') NOT NULL,

    text_content TEXT DEFAULT NULL,
    media_path VARCHAR(500) DEFAULT NULL,
    background_color VARCHAR(20) DEFAULT NULL,

    visibility ENUM(
        'everyone','contacts','selected'
    ) DEFAULT 'contacts',

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    INDEX idx_status_expiry (expires_at),
    INDEX idx_status_user (user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 17. STATUS VIEWS
-- =====================================================

CREATE TABLE status_views (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    status_id BIGINT UNSIGNED NOT NULL,
    viewer_id BIGINT UNSIGNED NOT NULL,
    viewed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (status_id) REFERENCES statuses(id)
        ON DELETE CASCADE,

    FOREIGN KEY (viewer_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_status_view (status_id, viewer_id)
) ENGINE=InnoDB;

-- =====================================================
-- 18. CALLS
-- =====================================================

CREATE TABLE calls (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    caller_id BIGINT UNSIGNED NOT NULL,
    chat_id BIGINT UNSIGNED DEFAULT NULL,

    call_type ENUM('voice','video') NOT NULL,

    call_status ENUM(
        'initiated','ringing','answered',
        'missed','rejected','ended','failed'
    ) DEFAULT 'initiated',

    started_at DATETIME DEFAULT NULL,
    answered_at DATETIME DEFAULT NULL,
    ended_at DATETIME DEFAULT NULL,

    duration_seconds INT DEFAULT 0,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (caller_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE SET NULL,

    INDEX idx_call_caller (caller_id)
) ENGINE=InnoDB;

-- =====================================================
-- 19. CALL PARTICIPANTS
-- =====================================================

CREATE TABLE call_participants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    call_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    participant_status ENUM(
        'invited','ringing','answered',
        'missed','rejected','left'
    ) DEFAULT 'invited',

    joined_at DATETIME DEFAULT NULL,
    left_at DATETIME DEFAULT NULL,

    FOREIGN KEY (call_id) REFERENCES calls(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_call_participant (call_id, user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 20. NOTIFICATIONS
-- =====================================================

CREATE TABLE notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,

    notification_type ENUM(
        'message','group','call','status','system'
    ) NOT NULL,

    title VARCHAR(150) DEFAULT NULL,
    notification_body TEXT DEFAULT NULL,
    related_id BIGINT UNSIGNED DEFAULT NULL,

    is_read BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    INDEX idx_user_notifications (user_id, is_read)
) ENGINE=InnoDB;

-- =====================================================
-- 21. CHAT USER SETTINGS
-- =====================================================

CREATE TABLE chat_user_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,

    is_archived BOOLEAN DEFAULT FALSE,
    is_muted BOOLEAN DEFAULT FALSE,
    is_pinned BOOLEAN DEFAULT FALSE,

    muted_until DATETIME DEFAULT NULL,
    wallpaper VARCHAR(255) DEFAULT NULL,
    cleared_at DATETIME DEFAULT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_chat_setting (chat_id, user_id)
) ENGINE=InnoDB;

-- =====================================================
-- 22. STATUS ALLOWED VIEWERS
-- =====================================================

CREATE TABLE status_allowed_viewers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    status_id BIGINT UNSIGNED NOT NULL,
    viewer_id BIGINT UNSIGNED NOT NULL,

    FOREIGN KEY (status_id) REFERENCES statuses(id)
        ON DELETE CASCADE,

    FOREIGN KEY (viewer_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_status_allowed (status_id, viewer_id)
) ENGINE=InnoDB;

-- =====================================================
-- DATABASE COMPLETE
-- =====================================================
CREATE TABLE message_reactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    emoji VARCHAR(20) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (message_id) REFERENCES messages(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_message_reaction (message_id, user_id, emoji)
) ENGINE=InnoDB;


CREATE TABLE chat_typing (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chat_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,

    FOREIGN KEY (chat_id) REFERENCES chats(id)
        ON DELETE CASCADE,

    FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE,

    UNIQUE KEY unique_chat_typing (chat_id, user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS call_signals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    call_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,
    receiver_id BIGINT UNSIGNED NOT NULL,

    signal_type ENUM(
        'offer',
        'answer',
        'candidate'
    ) NOT NULL,

    signal_data JSON NOT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    consumed_at DATETIME DEFAULT NULL,

    FOREIGN KEY (call_id) REFERENCES calls(id)
        ON DELETE CASCADE,

    FOREIGN KEY (sender_id) REFERENCES users(id)
        ON DELETE CASCADE,

    FOREIGN KEY (receiver_id) REFERENCES users(id)
        ON DELETE CASCADE,

    INDEX idx_call_receiver (call_id, receiver_id, id)
) ENGINE=InnoDB;