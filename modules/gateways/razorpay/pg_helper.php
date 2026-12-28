<?php
/**
 * PgHelper - shared helper for the Hostgrow WHMCS payment gateway modules
 * (razorpay, phonepe, payu, cashfree, instamojo, stripepay, paypalpay, paytm, ccavenue).
 *
 * Every gateway package ships an identical copy of this file. The class_exists() guards
 * make it safe to activate several gateways at the same time.
 *
 * Responsibilities:
 *   - Read the amount from the WHMCS invoice on the server (never from the browser)
 *   - Honour the gateway "Convert To For Processing" currency setting
 *   - Apply verified payments to invoices (amount check, duplicate safe)
 *   - HTTP calls with Module Log, result pages and redirects to the client area
 *
 * @author Hostgrow
 */
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

if (!class_exists('PgHelperExit')) {
    /** Used by the test suite only: output methods throw this instead of calling exit(). */
    class PgHelperExit extends \Exception
    {
        public $kind;
        public $payload;

        public function __construct($kind, $payload)
        {
            parent::__construct($kind);
            $this->kind = $kind;
            $this->payload = $payload;
        }
    }
}

if (!class_exists('PgHelper')) {
    class PgHelper
    {
        const VERSION = '1.1.0';

        /** True only inside the test suite (no exit). */
        public static $testing = false;
        /** Test suite HTTP mock: function($method, $url, $body, $headers, $userpwd) => array(code, body) */
        public static $transport = null;

        /** Zero-decimal currencies (smallest unit = 1) */
        private static $zeroDecimal = array('BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG',
            'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF');

        // ------------------------------------------------------------ order id
        /** Gateway order id: INV<invoiceid>T<unix time><2 random digits>, letters and digits only. */
        public static function makeOrderId($invoiceId)
        {
            return 'INV' . (int) $invoiceId . 'T' . time() . mt_rand(10, 99);
        }

        public static function invoiceFromOrderId($orderId)
        {
            if (preg_match('/^INV(\d+)T\d+$/', trim((string) $orderId), $m)) {
                return (int) $m[1];
            }
            return 0;
        }

        // ------------------------------------------------------------ settings / urls
        public static function isTest(array $gw)
        {
            $v = isset($gw['testMode']) ? $gw['testMode'] : '';
            return $v === 'on' || $v === 'yes' || $v === '1' || $v === 1 || $v === true;
        }

        public static function setting(array $gw, $key, $default = '')
        {
            return isset($gw[$key]) && trim((string) $gw[$key]) !== '' ? trim((string) $gw[$key]) : $default;
        }

        public static function systemUrl(array $gw)
        {
            $url = !empty($gw['systemurl']) ? $gw['systemurl'] : \WHMCS\Config\Setting::getValue('SystemURL');
            return rtrim($url, '/') . '/';
        }

        public static function callbackUrl(array $gw, $module, array $query = array())
        {
            $url = self::systemUrl($gw) . 'modules/gateways/callback/' . $module . '.php';
            return $query ? $url . '?' . http_build_query($query) : $url;
        }

        /** Where the customer always lands after a payment attempt: {WHMCS System URL}clientarea.php */
        public static function returnUrl(array $gw)
        {
            return self::systemUrl($gw) . 'clientarea.php';
        }

        /** Kept for compatibility: every customer-facing return now goes to the client area. */
        public static function invoiceUrl(array $gw, $invoiceId = 0, $result = null)
        {
            return self::returnUrl($gw);
        }

        // ------------------------------------------------------------ money
        public static function money($amount)
        {
            return number_format(round((float) $amount, 2), 2, '.', '');
        }

        public static function toMinor($amount, $currency)
        {
            if (in_array(strtoupper($currency), self::$zeroDecimal, true)) {
                return (int) round((float) $amount);
            }
            return (int) round((float) $amount * 100);
        }

        public static function fromMinor($minor, $currency)
        {
            if (in_array(strtoupper($currency), self::$zeroDecimal, true)) {
                return (float) $minor;
            }
            return round(((int) $minor) / 100, 2);
        }

        public static function amountsMatch($a, $b)
        {
            return abs(round((float) $a, 2) - round((float) $b, 2)) < 0.005;
        }

        public static function digits($s, $last = 10)
        {
            $d = preg_replace('/\D+/', '', (string) $s);
            return $last ? substr($d, -$last) : $d;
        }

        // ------------------------------------------------------------ invoice context
        /**
         * Load everything about the invoice from WHMCS: balance, client and the amount in the gateway currency.
         * With $forCallback = true the status / payment method checks are skipped.
         * Returns an array, or an error string.
         */
        public static function invoiceContext($module, $invoiceId, $forCallback = false)
        {
            $invoiceId = (int) $invoiceId;
            if ($invoiceId <= 0) {
                return 'Invoice ID is missing.';
            }
            $inv = localAPI('GetInvoice', array('invoiceid' => $invoiceId));
            if (!isset($inv['result']) || $inv['result'] !== 'success') {
                return 'Invoice #' . $invoiceId . ' was not found.';
            }
            if (!$forCallback) {
                if ($inv['status'] !== 'Unpaid') {
                    return 'Invoice #' . $invoiceId . ' is not unpaid (current status: ' . $inv['status'] . ').';
                }
                if ($inv['paymentmethod'] !== $module) {
                    return 'This payment method is not selected for this invoice. Please select it on the invoice page and try again.';
                }
            }
            $balance = round((float) $inv['balance'], 2);

            $cd = localAPI('GetClientsDetails', array('clientid' => (int) $inv['userid'], 'stats' => false));
            $c = isset($cd['client']) && is_array($cd['client']) ? $cd['client'] : $cd;
            $clientCurrencyId = (int) (isset($c['currency']) ? $c['currency'] : (isset($cd['currency']) ? $cd['currency'] : 0));
            $clientCurrencyCode = isset($c['currency_code']) ? $c['currency_code'] : (isset($cd['currency_code']) ? $cd['currency_code'] : '');
            if (!$clientCurrencyCode && $clientCurrencyId) {
                $clientCurrencyCode = (string) Capsule::table('tblcurrencies')->where('id', $clientCurrencyId)->value('code');
            }

            // Gateway setting "Convert To For Processing"
            $amount = $balance;
            $currency = strtoupper($clientCurrencyCode);
            $convertTo = (int) Capsule::table('tblpaymentgateways')
                ->where('gateway', $module)->where('setting', 'convertto')->value('value');
            if ($convertTo && $convertTo !== $clientCurrencyId) {
                $amount = round((float) convertCurrency($balance, $clientCurrencyId, $convertTo), 2);
                $currency = strtoupper((string) Capsule::table('tblcurrencies')->where('id', $convertTo)->value('code'));
            }

            $phone = isset($c['phonenumberformatted']) ? $c['phonenumberformatted'] : (isset($c['phonenumber']) ? $c['phonenumber'] : '');
            return array(
                'invoiceid' => $invoiceId,
                'userid' => (int) $inv['userid'],
                'status' => $inv['status'],
                'balance' => $balance,                 // in the invoice (client) currency
                'clientCurrency' => strtoupper($clientCurrencyCode),
                'amount' => $amount,                   // amount sent to the gateway
                'currency' => $currency,               // gateway currency
                'firstname' => isset($c['firstname']) ? $c['firstname'] : '',
                'lastname' => isset($c['lastname']) ? $c['lastname'] : '',
                'email' => isset($c['email']) ? $c['email'] : '',
                'phone' => self::digits($phone),
                'description' => 'Invoice #' . $invoiceId,
            );
        }

        /** For pay.php: invoice + ownership + currency checks. Shows an error page on failure. */
        public static function startContext(array $gw, $module, $invoiceId, array $allowedCurrencies = array())
        {
            $ctx = self::invoiceContext($module, $invoiceId);
            if (!is_array($ctx)) {
                self::errorPage($gw, (int) $invoiceId, $ctx);
            }
            $uid = isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
            $isAdmin = !empty($_SESSION['adminid']);
            if ($uid && $uid !== $ctx['userid'] && !$isAdmin) {
                self::errorPage($gw, 0, 'This invoice does not belong to your account.');
            }
            if ($ctx['amount'] <= 0) {
                self::errorPage($gw, $ctx['invoiceid'], 'There is no outstanding balance on this invoice.');
            }
            if ($allowedCurrencies && !in_array($ctx['currency'], $allowedCurrencies, true)) {
                if (function_exists('logActivity')) {
                    logActivity('Payment gateway ' . $module . ': Invoice #' . $ctx['invoiceid'] . ' is in ' . $ctx['currency']
                        . '. Set "Convert To For Processing" to ' . implode('/', $allowedCurrencies) . ' for this gateway.');
                }
                self::errorPage($gw, $ctx['invoiceid'], 'This payment method accepts payments in ' . implode('/', $allowedCurrencies)
                    . ' only, but this invoice is in ' . $ctx['currency'] . '. Please choose another payment method or contact support.');
            }
            return $ctx;
        }

        // ------------------------------------------------------------ apply payment
        public static function transactionExists($transId)
        {
            return $transId !== '' && Capsule::table('tblaccounts')->where('transid', $transId)->exists();
        }

        /**
         * Apply a payment that has been VERIFIED with the gateway to the invoice.
         * $paidAmount / $paidCurrency are the verified values in the gateway currency.
         * Returns array('ok' => bool, 'message' => string)
         */
        public static function applyPayment($module, array $gw, $invoiceId, $transId, $paidAmount, $paidCurrency, $raw)
        {
            $name = isset($gw['name']) ? $gw['name'] : $module;
            $transId = trim((string) $transId);
            $raw = is_array($raw) ? $raw : array('data' => $raw);

            if ($transId === '') {
                logTransaction($name, $raw, 'Error: Transaction ID Missing');
                return array('ok' => false, 'message' => 'Transaction ID missing');
            }
            if (self::transactionExists($transId)) {          // repeated callback / page refresh
                return array('ok' => true, 'message' => 'Already recorded');
            }
            $ctx = self::invoiceContext($module, $invoiceId, true);
            if (!is_array($ctx)) {
                logTransaction($name, $raw + array('error_detail' => $ctx), 'Error: Invoice Not Found');
                return array('ok' => false, 'message' => $ctx);
            }
            if ($ctx['status'] !== 'Unpaid') {
                logTransaction($name, $raw + array('note' => 'Payment received but the invoice status is ' . $ctx['status']
                    . '. Please review manually and credit or refund the client.'), 'Paid But Invoice Not Unpaid');
                return array('ok' => false, 'message' => 'Invoice already ' . $ctx['status']);
            }
            if (strtoupper((string) $paidCurrency) !== $ctx['currency'] || !self::amountsMatch($paidAmount, $ctx['amount'])) {
                logTransaction($name, $raw + array(
                    'expected' => self::money($ctx['amount']) . ' ' . $ctx['currency'],
                    'received' => self::money($paidAmount) . ' ' . strtoupper((string) $paidCurrency),
                ), 'Amount Mismatch');
                return array('ok' => false, 'message' => 'Amount mismatch');
            }
            // Apply the full balance in the invoice currency (avoids rounding issues after conversion)
            addInvoicePayment($ctx['invoiceid'], $transId, $ctx['balance'], 0, $module);
            logTransaction($name, $raw, 'Success');
            return array('ok' => true, 'message' => 'Paid');
        }

        // ------------------------------------------------------------ http
        /**
         * cURL helper. $log = array($module, $action, $secretsToMask)
         * Returns array('code' => int, 'body' => string, 'json' => array, 'error' => string)
         */
        public static function http($method, $url, $body = null, array $headers = array(), $userpwd = null, array $log = array())
        {
            if (self::$transport) {
                $r = call_user_func(self::$transport, $method, $url, $body, $headers, $userpwd);
                $code = (int) $r[0];
                $resp = (string) $r[1];
                $err = '';
            } else {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 45);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                }
                if ($userpwd !== null) {
                    curl_setopt($ch, CURLOPT_USERPWD, $userpwd);
                }
                $resp = (string) curl_exec($ch);
                $err = curl_error($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
            }
            $json = json_decode($resp, true);
            if ($log && function_exists('logModuleCall')) {
                $secrets = isset($log[2]) ? array_values(array_filter((array) $log[2])) : array();
                logModuleCall($log[0], $log[1], array('url' => $url, 'body' => $body), $err ? ('cURL: ' . $err) : $resp,
                    is_array($json) ? $json : null, $secrets);
            }
            return array('code' => $code, 'body' => $resp, 'json' => is_array($json) ? $json : array(), 'error' => $err);
        }

        public static function apiError(array $r, $fallback)
        {
            if ($r['error']) {
                return 'Could not connect to the payment gateway: ' . $r['error'];
            }
            $j = $r['json'];
            foreach (array('message', 'error_description', 'description', 'resultMsg') as $k) {
                if (!empty($j[$k]) && is_string($j[$k])) {
                    return $fallback . ': ' . $j[$k];
                }
            }
            if (!empty($j['error']['description'])) {
                return $fallback . ': ' . $j['error']['description'];
            }
            if (!empty($j['error']['message'])) {
                return $fallback . ': ' . $j['error']['message'];
            }
            return $fallback . ' (HTTP ' . $r['code'] . ').';
        }

        // ------------------------------------------------------------ output
        public static function h($s)
        {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        }

        /** "Pay Now" button on the invoice page. Only the invoice ID is posted, never the amount. */
        public static function linkForm(array $params, $module, $buttonText)
        {
            $url = self::systemUrl($params) . 'modules/gateways/' . $module . '/pay.php';
            return '<form method="post" action="' . self::h($url) . '">'
                . '<input type="hidden" name="invoiceid" value="' . (int) $params['invoiceid'] . '">'
                . '<button type="submit" class="btn btn-success btn-lg">' . self::h($buttonText) . '</button>'
                . '</form>';
        }

        public static function redirect($url)
        {
            if (self::$testing) {
                throw new PgHelperExit('redirect', $url);
            }
            header('Location: ' . $url, true, 302);
            exit;
        }

        public static function page($title, $innerHtml, $headExtra = '')
        {
            $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                // Gateways such as CCAvenue and PayU verify the merchant domain from the Referer header.
                . '<meta name="referrer" content="no-referrer-when-downgrade">'
                . '<meta name="robots" content="noindex,nofollow">'
                . '<title>' . self::h($title) . '</title>'
                . '<style>body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:#f4f6f8;margin:0;'
                . 'display:flex;min-height:100vh;align-items:center;justify-content:center;color:#1f2933}'
                . '.box{background:#fff;padding:36px 32px;border-radius:12px;box-shadow:0 2px 14px rgba(0,0,0,.08);max-width:460px;width:88%;text-align:center}'
                . 'h2{margin:0 0 10px;font-size:22px}p{line-height:1.55;margin:8px 0}'
                . '.btn{display:inline-block;margin-top:18px;padding:11px 22px;border-radius:6px;border:0;background:#1a7f37;color:#fff;'
                . 'font-size:15px;text-decoration:none;cursor:pointer}.link{color:#52606d;font-size:14px}.muted{color:#52606d;font-size:14px}'
                . '.ok{color:#1a7f37}.err{color:#b42318}.wait{color:#b54708}'
                . '.icon{width:56px;height:56px;border-radius:50%;margin:0 auto 14px;display:flex;align-items:center;justify-content:center;'
                . 'font-size:30px;color:#fff}.i-ok{background:#1a7f37}.i-err{background:#b42318}.i-wait{background:#dc6803}'
                . '.spin{width:34px;height:34px;border:4px solid #ddd;border-top-color:#1a7f37;border-radius:50%;margin:0 auto 14px;'
                . 'animation:s 1s linear infinite}@keyframes s{to{transform:rotate(360deg)}}</style>' . $headExtra
                . '</head><body><div class="box">' . $innerHtml . '</div></body></html>';
            if (self::$testing) {
                throw new PgHelperExit('page', $html);
            }
            header('Content-Type: text/html; charset=utf-8');
            header('Referrer-Policy: no-referrer-when-downgrade');
            header('Cache-Control: no-store');
            echo $html;
            exit;
        }

        /** Payment could not be started (pay.php). */
        public static function errorPage(array $gw, $invoiceId, $message, $adminDetail = '')
        {
            if (function_exists('logActivity')) {
                logActivity('Payment gateway' . (isset($gw['name']) ? ' ' . $gw['name'] : '')
                    . ($invoiceId ? ' (Invoice #' . (int) $invoiceId . ')' : '') . ': ' . ($adminDetail ?: $message));
            }
            $back = self::returnUrl($gw);
            self::page('Unable to Start Payment',
                '<div class="icon i-err">!</div><h2 class="err">Unable to Start Payment</h2>'
                . '<p>' . self::h($message) . '</p>'
                . '<a class="btn" href="' . self::h($back) . '">Back to Client Area</a>');
        }

        /**
         * Final page after a payment attempt, then automatic redirect to the client area.
         * $result: 'success' | 'failed' | null (pending / not confirmed yet)
         */
        public static function finish(array $gw, $invoiceId, $result)
        {
            if (self::$testing) {
                throw new PgHelperExit('finish', array('invoice' => (int) $invoiceId, 'result' => $result));
            }
            $back = self::returnUrl($gw);
            $inv = $invoiceId ? ' for Invoice #' . (int) $invoiceId : '';
            if ($result === 'success') {
                $title = 'Payment Successful';
                $body = '<div class="icon i-ok">&#10003;</div><h2 class="ok">Payment Successful</h2>'
                    . '<p>Your payment' . self::h($inv) . ' has been received. Thank you!</p>';
            } elseif ($result === 'failed') {
                $title = 'Payment Failed';
                $body = '<div class="icon i-err">&#10005;</div><h2 class="err">Payment Failed</h2>'
                    . '<p>We could not confirm your payment' . self::h($inv) . '. Please try again or choose another payment method.</p>'
                    . '<p class="muted">If the amount was debited from your account, please contact our support team with the transaction details.</p>';
            } else {
                $title = 'Payment Pending';
                $body = '<div class="icon i-wait">&#8987;</div><h2 class="wait">Payment Pending</h2>'
                    . '<p>Your payment' . self::h($inv) . ' is being processed. The invoice will be updated automatically once the payment is confirmed.</p>';
            }
            $body .= '<a class="btn" href="' . self::h($back) . '">Go to Client Area</a>'
                . '<p class="muted">You will be redirected automatically in <span id="t">5</span> seconds.</p>'
                . '<script>(function(){var n=5,e=document.getElementById("t");setInterval(function(){n--;if(n>=0){e.textContent=n;}'
                . 'if(n===0){window.location.href=' . json_encode($back) . ';}},1000);})();</script>';
            self::page($title, $body, '<meta http-equiv="refresh" content="6;url=' . self::h($back) . '">');
        }

        /** Hidden form that posts itself to the gateway (PayU, CCAvenue). */
        public static function autoPostForm($action, array $fields, $gatewayLabel)
        {
            $inputs = '';
            foreach ($fields as $k => $v) {
                $inputs .= '<input type="hidden" name="' . self::h($k) . '" value="' . self::h($v) . '">';
            }
            self::page('Redirecting to ' . $gatewayLabel,
                '<div class="spin"></div><p>Redirecting you to ' . self::h($gatewayLabel) . ' to complete your payment...</p>'
                . '<p class="muted">Please do not refresh or close this page.</p>'
                . '<form id="pgf" method="post" action="' . self::h($action) . '">' . $inputs
                . '<noscript><button class="btn" type="submit">Continue to Payment</button></noscript></form>'
                . '<script>document.getElementById("pgf").submit();</script>');
        }
    }
}
