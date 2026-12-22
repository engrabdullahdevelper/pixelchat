
<?php
require_once "auth/check.php";

// Generate CSRF token
$_SESSION["csrf_token"] ??= bin2hex(random_bytes(32));

// Handle role selection
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["role"])) {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["csrf_token"], $token)
    ) {
        http_response_code(403);
        exit("Invalid security token.");
    }

    // Role can only be selected once per session
    if (
        empty($_SESSION["role"]) &&
        in_array($_POST["role"], ["sender", "receiver"], true)
    ) {
        $_SESSION["role"] = $_POST["role"];
        session_regenerate_id(true);
    }

    header("Location: chat.php");
    exit;
}

$role = $_SESSION["role"] ?? "";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#ABC270">

    <title>PixelChat - Private Messaging</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link rel="stylesheet" href="assets/css/style.css">
</head>

<body>

<?php if (!$role): ?>

    <main class="role-screen">

        <div class="role-card">

            <div class="brand-icon">P</div>

            <h1>Welcome to <span>PixelChat</span></h1>

            <p class="subtitle">
                Your private space for sharing messages and files.
            </p>

            <h3>Choose your identity</h3>

            <div class="role-options">

                <form method="POST">

                    <input type="hidden" name="role" value="sender">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                    >

                    <button class="role-option" type="submit">

                        <span class="role-icon">↗</span>

                        <strong>I'm Sender</strong>

                        <small>Send and receive messages and files</small>

                    </button>

                </form>

                <form method="POST">

                    <input type="hidden" name="role" value="receiver">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>"
                    >

                    <button class="role-option" type="submit">

                        <span class="role-icon">↙</span>

                        <strong>I'm Receiver</strong>

                        <small>Send and receive messages and files</small>

                    </button>

                </form>

            </div>

            <div class="secure-note">
                🔒 Private & Secure Connection
            </div>

        </div>

    </main>

<?php else: ?>

    <div class="app-shell">

        <aside class="sidebar">

            <div class="sidebar-brand">

                <div class="brand-icon small">P</div>

                <span>PixelChat</span>

                <span class="private-badge">PRIVATE</span>

            </div>

            <div class="sidebar-label">WORKSPACE</div>

            <div class="conversation active">

                <div class="avatar">PC</div>

                <div class="conversation-info">

                    <strong>Private Conversation</strong>

                    <small>Secure chat room</small>

                </div>

                <span class="online-dot"></span>

            </div>

            <div class="sidebar-bottom">

                <div class="profile">

                    <div class="avatar profile-avatar">
                        <?= $role === "sender" ? "S" : "R" ?>
                    </div>

                    <div>

                        <strong><?= ucfirst($role) ?></strong>

                        <small>Connected to room</small>

                    </div>

                </div>

                <a class="logout-link" href="auth/logout.php">
                    Logout ↗
                </a>

            </div>

        </aside>

        <main
            class="chat-area"
            id="chatApp"
            data-role="<?= htmlspecialchars($role) ?>"
            data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>"
        >

            <header class="chat-header">

                <div class="header-user">

                    <div class="avatar">PC</div>

                    <div>

                        <h2>Private Conversation</h2>

                        <p>
                            <span class="online-dot"></span>
                            Private room
                        </p>

                    </div>

                </div>

                <div class="header-actions">

                    <span class="encryption-label">
                        🔒 End-to-end style private access
                    </span>

                </div>

            </header>

            <section class="messages-area" id="messagesArea">

                <div class="welcome-message">

                    <div class="welcome-icon">✦</div>

                    <h2>Your private space.</h2>

                    <p>
                        Start sharing messages, photos, videos and documents.
                    </p>

                    <span>Messages will appear here.</span>

                </div>

            </section>

            <div class="composer-wrapper">

                <div id="uploadProgress" class="upload-progress" hidden>

                    <div class="upload-progress-info">

                        <span id="uploadFileName">
                            Uploading file...
                        </span>

                        <span id="uploadPercentage">0%</span>

                    </div>

                    <div class="upload-progress-track">

                        <div
                            id="uploadProgressBar"
                            class="upload-progress-bar"
                        ></div>

                    </div>

                    <p id="uploadStatus">
                        Preparing upload...
                    </p>

                </div>

                <div class="composer">

                    <input
                        type="file"
                        id="fileInput"
                        hidden
                        accept="image/jpeg,image/png,image/webp,video/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.rar"
                    >

                    <button
                        class="attach-btn"
                        id="attachBtn"
                        type="button"
                        title="Attach a file"
                        aria-label="Attach a file"
                    >＋</button>

                    <input
                        type="text"
                        id="messageInput"
                        placeholder="Write your message..."
                        autocomplete="off"
                        maxlength="5000"
                        aria-label="Write your message"
                    >

                    <button
                        class="send-btn"
                        type="button"
                        title="Send message"
                        aria-label="Send message"
                    >➤</button>

                </div>

                <p class="composer-note">
                    Your files will be stored in their original quality.
                </p>

            </div>

        </main>

    </div>

<?php endif; ?>

<script src="assets/js/app.js"></script>

</body>
</html>
