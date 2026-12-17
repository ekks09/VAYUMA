<?php
http_response_code(410);
header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');
echo 'Direct M-Pesa subscription payments have been retired. Use Paystack mobile money where enabled.';
