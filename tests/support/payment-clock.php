<?php

namespace Simplixi\SUPCheckout\Payment;

/**
 * A clock for the payment classes: they call time() and gmdate() without a namespace, so
 * these win when this file is loaded first. Set $GLOBALS['supcheckout_test_now'].
 */
function time() {
    return isset($GLOBALS['supcheckout_test_now']) ? $GLOBALS['supcheckout_test_now'] : \time();
}

function gmdate($format, $timestamp = null) {
    return \gmdate($format, $timestamp === null ? time() : $timestamp);
}
