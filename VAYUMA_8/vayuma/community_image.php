<?php
/**
 * VAYUMA community image fallback (2026-12-15 user: "my uploaded post says
 * image not available"). Some deployments never serve the static uploads/
 * folder to browsers even though PHP wrote the file. This endpoint streams
 * one community upload with a strict path whitelist — no traversal, no PHP
 * execution, immutable cache. The client tries the static URL first and
 * falls back to here on error.
 */
$cmImgPath = (string)($_GET['f'] ?? '');
// Strip leading slash / ./ so relative and absolute paths both normalize.
$cmImgPath = ltrim($cmImgPath, '/');
$cmImgPath = preg_replace('#\.\./#', '', $cmImgPath); // neutralise traversal attempts
// Accept both uploads/u/Y/m/hash.ext and uploads/Y/m/hash.ext layouts.
if (!preg_match('#^uploads(?:/u)?/\d{4}/\d{2}/[a-f0-9]{40}\.(webp|jpg|jpeg|png)$#i', $cmImgPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit;
}
$cmImgAbs = __DIR__ . '/' . $cmImgPath;
if (!is_file($cmImgAbs) || !is_readable($cmImgAbs)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit;
}
$cmImgExt = strtolower(pathinfo($cmImgAbs, PATHINFO_EXTENSION));
$cmImgType = $cmImgExt === 'png' ? 'image/png'
    : (($cmImgExt === 'jpg' || $cmImgExt === 'jpeg') ? 'image/jpeg' : 'image/webp');
header('Content-Type: ' . $cmImgType);
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');
header('Cache-Control: public, max-age=31536000, immutable');
readfile($cmImgAbs);
