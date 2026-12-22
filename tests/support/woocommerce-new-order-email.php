<?php
/** WooCommerce's "New order" email, as far as RenewalOrder uses it. */
class WC_Email_New_Order {
    /** @var list<int> */
    public $tried = array();
    public $fails = false;

    public function trigger($order_id, $order = false) {
        $this->tried[] = $order_id;
        if ($this->fails) {
            throw new RuntimeException('mail');
        }
    }
}
