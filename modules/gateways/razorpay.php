<?php
/**
 * Razorpay (Checkout.js popup) — WHMCS payment gateway module.
 * Flow: Pay Now -> pay.php creates the order (amount from the invoice) -> Razorpay popup
 *       -> callback/razorpay.php: HMAC signature + payment fetch -> invoice paid.
 *
 * @author Hostgrow
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}
require_once __DIR__ . '/razorpay/pg_helper.php';

function razorpay_MetaData()
{
    return array('DisplayName' => 'Razorpay', 'APIVersion' => '1.1', 'DisableLocalCreditCardInput' => true, 'TokenisedStorage' => false);
}

function razorpay_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'Razorpay'),
        'keyId' => array('FriendlyName' => 'Key ID', 'Type' => 'text', 'Size' => '40',
            'Description' => 'Razorpay Dashboard → Account & Settings → API Keys. Test: rzp_test_... | Live: rzp_live_...'),
        'keySecret' => array('FriendlyName' => 'Key Secret', 'Type' => 'password', 'Size' => '40',
            'Description' => 'Secret for the Key ID above. Test and Live keys are different.'),
        'businessName' => array('FriendlyName' => 'Business Name', 'Type' => 'text', 'Size' => '40',
            'Description' => 'Name shown in the checkout popup (blank = WHMCS Company Name).'),
        'themeColor' => array('FriendlyName' => 'Theme Color', 'Type' => 'text', 'Size' => '10', 'Default' => '#1a7f37'),
        'note' => array('FriendlyName' => 'Note', 'Type' => 'System',
            'Value' => 'Test or Live mode is decided by the keys. Keep Payment Capture set to "Automatic" in Razorpay (authorized payments are also captured by this module).'),
    );
}

function razorpay_link($params)
{
    return PgHelper::linkForm($params, 'razorpay', 'Pay Now (Razorpay)');
}
