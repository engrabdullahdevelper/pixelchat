
<?php
session_start();
require_once "../config/database.php";

$error = "";
$ipAddress = $_SERVER["REMOTE_ADDR"] ?? "unknown";

if (
    isset($_SESSION["authenticated"]) &&
    $_SESSION["authenticated"] === true
) {
    header("Location: ../chat.php");
    exit;
}

// Remove attempts older than 15 minutes
$pdo->exec("
    DELETE FROM login_attempts
    WHERE attempted_at < (NOW() - INTERVAL 15 MINUTE)
");

// Count recent failed attempts
$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM login_attempts
    WHERE ip_address = ?
    AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)
");
$stmt->execute([$ipAddress]);

$attempts = (int)$stmt->fetchColumn();
$blocked = $attempts >= 5;

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if ($blocked) {
        $error = "Too many failed attempts. Try again after 15 minutes.";
    } else {
        $password = $_POST["password"] ?? "";

        $stmt = $pdo->query("
            SELECT password_hash
            FROM access_settings
            LIMIT 1
        ");

        $record = $stmt->fetch();

        if (
            $record &&
            is_string($password) &&
            preg_match('/^[0-9]{8}$/', $password) &&
            password_verify($password, $record["password_hash"])
        ) {
            $stmt = $pdo->prepare("
                DELETE FROM login_attempts
                WHERE ip_address = ?
            ");
            $stmt->execute([$ipAddress]);

            session_regenerate_id(true);
            $_SESSION["authenticated"] = true;

            header("Location: ../chat.php");
            exit;

        } else {
            $stmt = $pdo->prepare("
                INSERT INTO login_attempts (ip_address)
                VALUES (?)
            ");
            $stmt->execute([$ipAddress]);

            $attempts++;

            if ($attempts >= 5) {
                $blocked = true;
                $error = "Too many failed attempts. Try again after 15 minutes.";
            } else {
                $remaining = 5 - $attempts;
                $error = "Incorrect password. $remaining attempts remaining.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>PixelChat - Secure Login</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --green: #ABC270;
            --yellow: #FEC868;
            --orange: #FDA769;
            --brown: #473C33;
            --cream: #FCFBEF;
            --white: #FFFFFF;
            --muted: #898575;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 24px;
            overflow-x: hidden;
            font-family: 'Inter', sans-serif;
            color: var(--brown);
            background:
                radial-gradient(circle at 12% 15%, rgba(171,194,112,.22), transparent 32%),
                radial-gradient(circle at 90% 85%, rgba(253,167,105,.20), transparent 30%),
                var(--cream);
        }

        body::before,
        body::after {
            content: "";
            position: fixed;
            width: 260px;
            height: 260px;
            border-radius: 50%;
            filter: blur(75px);
            opacity: .22;
            pointer-events: none;
            animation: float 8s ease-in-out infinite alternate;
        }

        body::before {
            top: -100px;
            left: -90px;
            background: var(--green);
        }

        body::after {
            right: -100px;
            bottom: -100px;
            background: var(--orange);
            animation-delay: 2s;
        }

        .login-card {
            position: relative;
            z-index: 1;
            width: min(100%, 430px);
            padding: 42px 38px;
            text-align: center;
            background: rgba(255,255,255,.88);
            border: 1px solid rgba(71,60,51,.08);
            border-radius: 25px;
            box-shadow:
                0 25px 70px rgba(71,60,51,.10),
                0 5px 18px rgba(71,60,51,.04);
            animation: cardAppear .7s ease both;
        }

        .login-logo {
            width: 66px;
            height: 66px;
            display: grid;
            place-items: center;
            margin: 0 auto 22px;
            border-radius: 20px;
            color: var(--brown);
            background: linear-gradient(135deg, var(--green), #c3d68d);
            font-size: 30px;
            font-weight: 800;
            box-shadow: 0 9px 25px rgba(171,194,112,.28);
            animation: logoFloat 4s ease-in-out infinite;
        }

        h1 {
            color: var(--brown);
            font-size: 29px;
            font-weight: 800;
            letter-spacing: -1px;
        }

        h1 span {
            color: #8ba052;
        }

        .login-subtitle {
            margin: 12px 0 25px;
            color: var(--muted);
            font-size: 13px;
            line-height: 1.8;
        }

        .secure-label {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 29px;
            padding: 9px 15px;
            border-radius: 30px;
            color: #617b37;
            background: rgba(171,194,112,.17);
            border: 1px solid rgba(171,194,112,.3);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1px;
        }

        .secure-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #83a64c;
            box-shadow: 0 0 9px rgba(131,166,76,.5);
        }

        form {
            text-align: left;
        }

        label {
            display: block;
            margin-bottom: 10px;
            color: var(--brown);
            font-size: 13px;
            font-weight: 700;
        }

        .password-wrap {
            position: relative;
        }

        .password-wrap input {
            width: 100%;
            height: 55px;
            padding: 0 52px 0 17px;
            border: 1px solid rgba(71,60,51,.13);
            border-radius: 12px;
            outline: none;
            background: #fafaf5;
            color: var(--brown);
            font-size: 17px;
            letter-spacing: 4px;
            transition: .25s ease;
        }

        .password-wrap input:focus {
            border-color: var(--green);
            background: white;
            box-shadow: 0 0 0 4px rgba(171,194,112,.16);
        }

        .password-wrap input::placeholder {
            color: #aaa798;
            font-size: 12px;
            letter-spacing: 0;
        }

        .toggle-password {
            position: absolute;
            top: 50%;
            right: 15px;
            transform: translateY(-50%);
            border: 0;
            background: transparent;
            color: #8d887a;
            font-size: 19px;
            cursor: pointer;
        }

        .login-button {
            width: 100%;
            height: 54px;
            margin-top: 22px;
            border: none;
            border-radius: 12px;
            color: var(--brown);
            background: linear-gradient(110deg, var(--yellow), var(--orange));
            font-size: 14px;
            font-weight: 800;
            cursor: pointer;
            transition: .3s ease;
            box-shadow: 0 7px 18px rgba(253,167,105,.20);
        }

        .login-button:hover:not(:disabled) {
            transform: translateY(-3px);
            box-shadow: 0 12px 25px rgba(253,167,105,.32);
        }

        .login-button:active:not(:disabled) {
            transform: translateY(-1px);
        }

        .login-button:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .error-message {
            margin-bottom: 20px;
            padding: 12px 14px;
            border: 1px solid rgba(190,75,65,.2);
            border-radius: 10px;
            background: #fff1ed;
            color: #b34e42;
            font-size: 12px;
            line-height: 1.6;
        }

        .login-footer {
            margin-top: 28px;
            padding-top: 19px;
            border-top: 1px solid rgba(71,60,51,.08);
            color: #999383;
            font-size: 11px;
            line-height: 1.7;
        }

        @keyframes cardAppear {
            from {
                opacity: 0;
                transform: translateY(22px) scale(.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes logoFloat {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-5px); }
        }

        @keyframes float {
            from { transform: translateY(0); }
            to { transform: translateY(30px); }
        }

        @media (max-width: 480px) {
            body {
                padding: 16px;
            }

            .login-card {
                padding: 35px 23px;
                border-radius: 21px;
            }

            h1 {
                font-size: 26px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>

<body>

    <main class="login-card">

        <div class="login-logo">P</div>

        <h1>Pixel<span>Chat</span></h1>

        <p class="login-subtitle">
            Your private space for secure messaging<br>
            and original-quality file sharing.
        </p>

        <div class="secure-label">
            <span class="secure-dot"></span>
            PRIVATE ACCESS
        </div>

        <?php if ($error): ?>
            <div class="error-message">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <label for="password">Enter your private password</label>

            <div class="password-wrap">
                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="Enter 8-digit password"
                    maxlength="8"
                    inputmode="numeric"
                    pattern="[0-9]{8}"
                    autocomplete="current-password"
                    required
                    <?= $blocked ? "disabled" : "" ?>
                >

                <button
                    type="button"
                    class="toggle-password"
                    id="togglePassword"
                    aria-label="Show password"
                >◉</button>
            </div>

            <button
                type="submit"
                class="login-button"
                <?= $blocked ? "disabled" : "" ?>
            >
                Enter Private Chat →
            </button>

        </form>

        <div class="login-footer">
            🔒 Your connection is protected by private access.
        </div>

    </main>

    <script>
        const passwordInput = document.getElementById("password");
        const toggleButton = document.getElementById("togglePassword");

        toggleButton.addEventListener("click", () => {
            const hidden = passwordInput.type === "password";

            passwordInput.type = hidden ? "text" : "password";
            toggleButton.textContent = hidden ? "◎" : "◉";

            toggleButton.setAttribute(
                "aria-label",
                hidden ? "Hide password" : "Show password"
            );
        });
    </script>

</body>
</html>
