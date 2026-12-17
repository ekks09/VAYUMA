<?php
/** Retired hosted-checkout handoff for the non-split legacy orders/payments ledger. */
http_response_code(410);
header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');
echo 'Legacy order checkout is retired. Use Paystack marketplace checkout.';
