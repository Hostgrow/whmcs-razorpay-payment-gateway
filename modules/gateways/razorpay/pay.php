<?php
/** Razorpay: create the order and open the Checkout.js popup. */
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/pg_helper.php';

$module = 'razorpay';
$gw = getGatewayVariables($module);
if (empty($gw['type'])) {
    die('Module Not Activated');
}
$invoiceId = (int) (isset($_POST['invoiceid']) ? $_POST['invoiceid'] : (isset($_GET['invoiceid']) ? $_GET['invoiceid'] : 0));
$ctx = PgHelper::startContext($gw, $module, $invoiceId);

$keyId = PgHelper::setting($gw, 'keyId');
$secret = PgHelper::setting($gw, 'keySecret');
if (!$keyId || !$secret) {
    PgHelper::errorPage($gw, $invoiceId, 'This payment method is not configured yet. Please contact support.',
        'Razorpay Key ID / Key Secret is not set in Payment Gateways settings.');
}

$receipt = PgHelper::makeOrderId($invoiceId);
$minor = PgHelper::toMinor($ctx['amount'], $ctx['currency']);
$r = PgHelper::http('POST', 'https://api.razorpay.com/v1/orders', json_encode(array(
    'amount' => $minor,
    'currency' => $ctx['currency'],
    'receipt' => $receipt,
    'notes' => array('invoice_id' => (string) $invoiceId, 'whmcs_order' => $receipt),
)), array('Content-Type: application/json'), $keyId . ':' . $secret, array($module, 'create_order', array($secret)));

if ($r['code'] !== 200 || empty($r['json']['id'])) {
    PgHelper::errorPage($gw, $invoiceId, PgHelper::apiError($r, 'Unable to create the Razorpay order'));
}

$options = array(
    'key' => $keyId,
    'amount' => $minor,
    'currency' => $ctx['currency'],
    'name' => PgHelper::setting($gw, 'businessName', isset($gw['companyname']) ? $gw['companyname'] : 'Payment'),
    'description' => $ctx['description'],
    'order_id' => $r['json']['id'],
    'callback_url' => PgHelper::callbackUrl($gw, $module),
    'redirect' => true,
    'prefill' => array('name' => trim($ctx['firstname'] . ' ' . $ctx['lastname']), 'email' => $ctx['email'], 'contact' => $ctx['phone']),
    'notes' => array('invoice_id' => (string) $invoiceId),
    'theme' => array('color' => PgHelper::setting($gw, 'themeColor', '#1a7f37')),
);
$back = PgHelper::invoiceUrl($gw, $invoiceId);

PgHelper::page('Razorpay Payment',
    '<div class="spin" id="sp"></div><p>Opening Razorpay secure payment window...</p>'
    . '<p class="muted">' . PgHelper::h($ctx['description']) . ' — ' . PgHelper::h(PgHelper::money($ctx['amount']) . ' ' . $ctx['currency']) . '</p>'
    . '<button class="btn" id="again" style="display:none">Pay Now</button>'
    . '<p><a href="' . PgHelper::h($back) . '" class="muted">Cancel and return to Client Area</a></p>'
    . '<script src="https://checkout.razorpay.com/v1/checkout.js"></script>'
    . '<script>(function(){var o=' . json_encode($options) . ';'
    . 'o.modal={ondismiss:function(){document.getElementById("sp").style.display="none";document.getElementById("again").style.display="inline-block";}};'
    . 'function go(){if(!window.Razorpay){alert("Unable to load Razorpay checkout. Please refresh the page.");return;}new Razorpay(o).open();}'
    . 'document.getElementById("again").onclick=go;go();})();</script>');
