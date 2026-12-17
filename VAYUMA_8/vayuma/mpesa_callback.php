<?php
http_response_code(410);
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'Direct M-Pesa callbacks are retired; VAYUMA uses Paystack webhooks.']);
