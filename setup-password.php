<?php
require_once "config/database.php";

$message = "";

$stmt = $pdo->query("SELECT COUNT(*) FROM access_settings");
$exists = $stmt->fetchColumn();

if ($_SERVER["REQUEST_METHOD"] === "POST" && !$exists) {

    $password = $_POST["password"] ?? "";

    if (!preg_match('/^[0-9]{8}$/', $password)) {
        $message = "Password must be exactly 8 digits.";
    } else {

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare(
            "INSERT INTO access_settings (password_hash) VALUES (?)"
        );

        $stmt->execute([$hash]);

        $message = "Private password created successfully!";
    }
}
?>

<!DOCTYPE html>
<html>
<head>
    <title>PixelChat Setup</title>
</head>
<body>

<h2>PixelChat Password Setup</h2>

<?php if ($exists): ?>

    <p>Password is already configured.</p>

<?php else: ?>

    <form method="POST">
        <input
            type="password"
            name="password"
            placeholder="Enter 8-digit password"
            maxlength="8"
            required
        >

        <button type="submit">Create Password</button>
    </form>

<?php endif; ?>

<p><?= htmlspecialchars($message) ?></p>

</body>
</html>