<?php

session_start();


/*
|--------------------------------------------------------------------------
| Clear session
|--------------------------------------------------------------------------
*/

$_SESSION = [];


/*
|--------------------------------------------------------------------------
| Destroy session cookie
|--------------------------------------------------------------------------
*/

if (ini_get("session.use_cookies")) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );

}


/*
|--------------------------------------------------------------------------
| Destroy session
|--------------------------------------------------------------------------
*/

session_destroy();


/*
|--------------------------------------------------------------------------
| Return to login
|--------------------------------------------------------------------------
*/

// Go straight to the login page, as this comment always intended. The old
// target, ../index.php, re-derives the destination from the (now destroyed)
// session and bounces logged-out visitors to the public welcome page — an
// extra hop that also sent people who had just signed out to marketing
// copy instead of the sign-in form they were returned to.

header("Location: ../login.php");

exit;

?>