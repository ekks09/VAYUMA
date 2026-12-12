<?php
/**
 * Legacy route — the old community screen is dropped (2026-12-12 user order:
 * "drop existing design and create a new Community (Social) Feed first
 * service"). Everything now lives in community.php. Old links keep working.
 */
session_start();
header('Location: community.php', true, 302);
exit;
?>
<!DOCTYPE html>
<meta charset="utf-8">
<title>Community · VAYUMA</title>
<p>The community has moved to the new feed. <a href="community.php">Open Community</a></p>
