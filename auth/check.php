
<?php
session_start();

if (
    !isset($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true
) {
    header("Location: /pixelchat/auth/login.php");
    exit;
}
