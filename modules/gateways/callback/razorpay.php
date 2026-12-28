<?php
/**
 * Razorpay callback (Checkout.js with redirect:true posts to this URL).
 * Verify: HMAC_SHA256(order_id|payment_id, key_secret) + payment fetch (status, amount, order match).
 */
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../razorpay/pg_helper.php';

$module = 'razorpay';
$gw = getGatewayVariables($module);
if (empty($gw['type'])) {
    die('Module Not Activated');
}
$keyId = PgHelper::setting($gw, 'keyId');
$secret = PgHelper::setting($gw, 'keySecret');
$auth = $keyId . ':' . $secret;
$log = array($module, 'callback', array($secret));

$paymentId = isset($_POST['razorpay_payment_id']) ? trim($_POST['razorpay_payment_id']) : '';
$orderId = isset($_POST['razorpay_order_id']) ? trim($_POST['razorpay_order_id']) : '';
$signature = isset($_POST['razorpay_signature']) ? trim($_POST['razorpay_signature']) : '';

/** Get the WHMCS invoice ID from the Razorpay order (receipt = INV<id>T...) */
function razorpay_invoice_for_order($orderId, $auth, $log)
{
    if (!$orderId || !preg_match('/^order_[A-Za-z0-9]+$/', $orderId)) {
        return 0;
    }
    $o = PgHelper::http('GET', 'https://api.razorpay.com/v1/orders/' . $orderId, null, array(), $auth, $log);
    return isset($o['json']['receipt']) ? PgHelper::invoiceFromOrderId($o['json']['receipt']) : 0;
}

// ---- Failure / cancel: Razorpay posts error[...]
if ($paymentId === '') {
    $meta = isset($_POST['error']['metadata']) ? $_POST['error']['metadata'] : array();
    if (is_string($meta)) {
        $meta = json_decode($meta, true) ?: array();
    }
    $failOrder = $orderId ?: (isset($meta['order_id']) ? $meta['order_id'] : '');
    $invoiceId = razorpay_invoice_for_order($failOrder, $auth, $log);
    logTransaction($gw['name'], $_POST, 'Failure');
    PgHelper::finish($gw, $invoiceId, 'failed');
}

// ---- 1. Signature
$expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
if (!$signature || !hash_equals($expected, $signature)) {
    $invoiceId = razorpay_invoice_for_order($orderId, $auth, $log);
    logTransaction($gw['name'], $_POST, 'Signature Mismatch');
    PgHelper::finish($gw, $invoiceId, 'failed');
}

// ---- 2. Order -> invoice
$invoiceId = razorpay_invoice_for_order($orderId, $auth, $log);
if (!$invoiceId) {
    logTransaction($gw['name'], $_POST, 'Error: order/invoice not found');
    PgHelper::finish($gw, 0, 'failed');
}

// ---- 3. Fetch the payment (and capture it if only authorized)
$p = PgHelper::http('GET', 'https://api.razorpay.com/v1/payments/' . rawurlencode($paymentId), null, array(), $auth, $log);
$pay = $p['json'];
if (empty($pay['id']) || (isset($pay['order_id']) && $pay['order_id'] !== $orderId)) {
    logTransaction($gw['name'], array('post' => $_POST, 'payment' => $pay), 'Error: payment fetch / order mismatch');
    PgHelper::finish($gw, $invoiceId, 'failed');
}
if ($pay['status'] === 'authorized') {
    $c = PgHelper::http('POST', 'https://api.razorpay.com/v1/payments/' . rawurlencode($paymentId) . '/capture',
        json_encode(array('amount' => (int) $pay['amount'], 'currency' => $pay['currency'])),
        array('Content-Type: application/json'), $auth, $log);
    if (!empty($c['json']['status'])) {
        $pay = $c['json'];
    }
}
if ($pay['status'] !== 'captured') {
    logTransaction($gw['name'], array('post' => $_POST, 'payment' => $pay), 'Not Captured: ' . $pay['status']);
    PgHelper::finish($gw, $invoiceId, 'failed');
}

// ---- 4. Apply to the invoice (amount check + duplicate safe)
$res = PgHelper::applyPayment($module, $gw, $invoiceId, $paymentId,
    PgHelper::fromMinor($pay['amount'], $pay['currency']), $pay['currency'],
    array('razorpay_payment_id' => $paymentId, 'razorpay_order_id' => $orderId, 'method' => isset($pay['method']) ? $pay['method'] : '',
        'amount' => $pay['amount'], 'currency' => $pay['currency'], 'status' => $pay['status']));
PgHelper::finish($gw, $invoiceId, $res['ok'] ? 'success' : 'failed');
