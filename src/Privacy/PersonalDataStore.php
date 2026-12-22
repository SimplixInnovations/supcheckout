<?php

namespace Simplixi\SUPCheckout\Privacy;

defined('ABSPATH') || exit;

/**
 * What the personal data exporter and eraser read and write (WordPressPersonalDataStore
 * in production, an in-memory fake in tests).
 */
interface PersonalDataStore {
    /**
     * @param string $email Email address of the request.
     * @return int|null The registered user with this email, or null (a guest).
     */
    public function user_id_for_email($email);

    /**
     * The request's orders, oldest first, one page at a time: orders billed to the email
     * and, for a registered user, the user's orders (as WooCommerce's own exporter finds them).
     *
     * @param string   $email    Email address.
     * @param int|null $user_id  Registered user, or null.
     * @param int      $page     1-based page.
     * @param int      $per_page Page size.
     * @return list<int>
     */
    public function order_ids($email, $user_id, $page, $per_page);

    /**
     * Orders that hold a payment time of this user (Subscription\RenewalCardBaseline),
     * whoever they belong to, lowest ID first.
     *
     * @param int  $user_id Paying user.
     * @param bool $old     True: times no card check needs any more. False: the recent ones.
     * @param int  $limit   Most orders to return.
     * @return list<int>|null Null when the search failed.
     */
    public function charged_order_ids($user_id, $old, $limit);

    /**
     * @param int $order_id Order ID.
     * @return object|null The order (get_id, get_order_number, get_meta, delete_meta_data, save).
     */
    public function order($order_id);

    /**
     * @param int $user_id User ID.
     * @return array<string, list<mixed>> Every user meta key with its values.
     */
    public function user_meta($user_id);

    /**
     * @param int    $user_id User ID.
     * @param string $key     Meta key.
     * @return bool
     */
    public function delete_user_meta($user_id, $key);

    /** @return int The current site's ID. */
    public function blog_id();

    /**
     * @return bool Whether the store shows other evidence of the official UPayments plugin
     *              (the gate Preflight and Finalize use, Preflight::official_evidence()).
     */
    public function official_plugin_evidence();
}
