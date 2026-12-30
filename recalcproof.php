<?php

/**
 * Plugin Name:       Recalcproof Renewal Shipping and Tax for WooCommerce Subscriptions
 * Description:       Recalculates each automatic renewal at your current shipping and tax rates, just before the card is charged. Preview first, limits you set, every change logged.
 * Version:           1.2.2
 * Plugin URI:        https://www.allanninal.dev/recalcproof/
 * Author:            Allan Ninal
 * Author URI:        https://allanninal.dev
 * License:           GPL-2.0-or-later
 * Text Domain:       recalcproof
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 *
 *
 * Two editions from this one codebase (since 1.2.0, Allan 2026-12-28):
 *
 *   Free  — presents: every renewal due, priced at today's shipping and tax,
 *           why each would or would not change, the gateways and methods,
 *           the price rises a customer may have to be told about, and the
 *           log. It changes no subscription, order or price, sends no email
 *           and registers no renewal hook, so every renewal charges exactly
 *           what WooCommerce Subscriptions stored. Freemius builds it by
 *           deleting /premium/, so the paid code is absent from the free zip,
 *           not switched off. It is published on GitHub
 *           (allanninal/recalcproof-free) and updates from there.
 *   Paid  — adds what acts: the recalculation at renewal, limits, approvals
 *           and pins, customer notices and the price hold, grandfathering,
 *           the daily jobs and `wp recalcproof`. 14-day trial.
 *
 * bin/build-free.php checks the free zip and refuses one that carries any
 * paid file, class or marker.
 *
 * ---------------------------------------------------------------------------
 * WHY THIS PLUGIN EXISTS
 *
 * A WooCommerce subscription copies the shipping and tax it was sold with
 * onto every renewal, for as long as it runs. Nothing in Subscriptions
 * recalculates them for an automatic renewal (read in the 9.4.1 source:
 * wcs_create_order_from_subscription copies meta and items and calls no
 * calculate_*). A courier rate rise or a tax change never reaches existing
 * subscribers. Store owners have asked WooCommerce for this since 2019.
 *
 * WHAT IT MUST NEVER DO
 *
 * Write to the subscription. Recalcproof changes the renewal ORDER, before
 * the gateway charges it at priority 10 of
 * woocommerce_scheduled_subscription_payment, and nothing else (owner
 * decision 2026-11-16, "renewal-only"). Turning it off leaves every
 * subscription exactly as Subscriptions would have it.
 *
 * Guess. An unknown shipping method, an untested gateway, a tax-inclusive
 * store: each is left as it was, with a reason a merchant can read. A check
 * that could not run is never reported as "no change".
 *
 * @package Recalcproof
 */
defined( 'ABSPATH' ) || exit;
// The other edition is already loaded: somebody is activating the paid plugin
// over the free one (or the reverse). Loading the code twice is a fatal error,
// so this copy only tells Freemius where it lives, which makes it deactivate
// the other on activation. Freemius rewrites `true` to `false` in the free build.
if ( defined( 'RECALCPROOF_VERSION' ) ) {
    if ( function_exists( 'recalcproof_fs' ) && recalcproof_fs() ) {
        recalcproof_fs()->set_basename( false, __FILE__ );
    }
    return;
}
define( 'RECALCPROOF_VERSION', '1.2.2' );
define( 'RECALCPROOF_FILE', __FILE__ );
define( 'RECALCPROOF_PATH', plugin_dir_path( __FILE__ ) );
/**
 * The Freemius product's id and public key.
 *
 * These are the PRODUCT's values, not the developer account's. The two look
 * alike; the developer pair yields a plugin that silently fails to license.
 * Both are public by design and belong in version control. The developer
 * secret key does not, and is not here.
 *
 * Were either blank, the licence gate would answer false and the plugin would
 * run as the free edition, which is the correct failure: the alternative is
 * giving the paid one away.
 */
define( 'RECALCPROOF_FS_ID', '45345' );
define( 'RECALCPROOF_FS_PUBLIC_KEY', 'pk_499f311f125b6f3f95f81165e66e5' );
/**
 * Freemius bootstrap. Runs before any other plugin code so the licence state
 * is known by the time anything boots.
 *
 * Returns null when the product is not configured yet or the SDK is absent.
 * Nothing calls methods on the return value directly; everything goes
 * through recalcproof_is_premium().
 */
if ( !function_exists( 'recalcproof_fs' ) ) {
    function recalcproof_fs() {
        global $recalcproof_fs;
        if ( isset( $recalcproof_fs ) ) {
            return $recalcproof_fs;
        }
        $sdk = RECALCPROOF_PATH . 'vendor/freemius/wordpress-sdk/start.php';
        if ( '' === RECALCPROOF_FS_ID || !file_exists( $sdk ) ) {
            $recalcproof_fs = null;
            return null;
        }
        require_once $sdk;
        $recalcproof_fs = fs_dynamic_init( array(
            'id'               => RECALCPROOF_FS_ID,
            'slug'             => 'recalcproof',
            'type'             => 'plugin',
            'public_key'       => RECALCPROOF_FS_PUBLIC_KEY,
            'is_premium'       => false,
            'is_premium_only'  => false,
            'premium_suffix'   => 'Pro',
            'is_org_compliant' => false,
            'has_addons'       => false,
            'has_paid_plans'   => true,
            'trial'            => array(
                'days'               => 14,
                'is_require_payment' => false,
            ),
            'menu'             => array(
                'slug'    => 'recalcproof',
                'parent'  => array(
                    'slug' => 'woocommerce',
                ),
                'contact' => false,
                'support' => false,
            ),
            'is_live'          => true,
        ) );
        return $recalcproof_fs;
    }

    recalcproof_fs();
    do_action( 'recalcproof_fs_loaded' );
    // Freemius refuses a plugin with an uninstall.php, so the tables go here.
    // Loaded on purpose: on uninstall the licence may already be gone and the
    // plugins_loaded branch that requires the store never ran.
    if ( recalcproof_fs() ) {
        recalcproof_fs()->add_action( 'after_uninstall', static function () : void {
            require_once RECALCPROOF_PATH . 'includes/scan/class-scan-store.php';
            Recalcproof_Scan_Store::drop();
            if ( function_exists( 'as_unschedule_all_actions' ) ) {
                as_unschedule_all_actions( '', array(), 'recalcproof' );
            }
            foreach ( array(
                'recalcproof_mode',
                'recalcproof_settings',
                'recalcproof_log_months',
                'recalcproof_alerts',
                'recalcproof_preview_generation',
                'recalcproof_conformance',
                'recalcproof_grandfather'
            ) as $option ) {
                delete_option( $option );
            }
        } );
    }
}
/**
 * The single licence predicate. An active trial answers true: Freemius counts
 * it as premium. Declared inside a condition, as every function here is, so
 * that a second copy of the plugin can return early instead of fataling.
 */
if ( !function_exists( 'recalcproof_is_premium' ) ) {
    function recalcproof_is_premium() : bool {
        $fs = recalcproof_fs();
        // is_premium() is the build: true in the paid zip, false in the free
        // one Freemius generates. can_use_premium_code() is the licence or
        // trial. Not the SDK's premium-only variant of that call: Freemius
        // deletes every premium-only function from the free build, the SDK's
        // own included, so calling it there would be a fatal error.
        return $fs && $fs->is_premium() && $fs->can_use_premium_code();
    }

    /**
     * The same question, filterable, for the test suites only.
     *
     * A filter and not an option: an option is a database row that an import
     * could set by accident; a filter has to be added by code already running on
     * the site, and the e2e harness adds it from a must-use plugin in a directory
     * it deletes afterwards.
     */
    function recalcproof_can_use_paid() : bool {
        /**
         * Filter whether the paid tier is available.
         *
         * @param bool $is_premium
         */
        return (bool) apply_filters( 'recalcproof_is_premium', recalcproof_is_premium() );
    }

}
require_once RECALCPROOF_PATH . 'includes/class-github-updater.php';
// The free edition updates from its GitHub releases. The paid edition updates
// from Freemius, so the updater must never run there: it would offer a paying
// store the free zip. Freemius sets is_premium to false only in the free build.
if ( recalcproof_fs() && !recalcproof_fs()->is_premium() ) {
    ( new Recalcproof_GitHub_Updater(RECALCPROOF_FILE, RECALCPROOF_VERSION) )->boot();
}
/**
 * Declare HPOS compatibility, from commit one. Recalcproof reads
 * subscriptions and renewal orders only through CRUD, and a plugin that
 * forces a store off HPOS to install it is not one anybody should install.
 */
add_action( 'before_woocommerce_init', static function () : void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', RECALCPROOF_FILE, true );
    }
} );
/**
 * Keep Recalcproof's subscription meta (policy, pin, approval) off the orders
 * Subscriptions copies from it. Registered whatever the licence state: a
 * store whose trial ended still has the meta, and its renewals should not
 * inherit it. The copier takes all subscription meta except a short list
 * (WC_Subscriptions_Data_Copier, 9.4.1), so without this every renewal would
 * carry the subscription's pin and approval (plan 3.7, "meta copy trap").
 */
add_filter( 'wc_subscriptions_object_data', static function ( $data ) {
    if ( !is_array( $data ) ) {
        return $data;
    }
    foreach ( array_keys( $data ) as $key ) {
        if ( 0 === strpos( (string) $key, '_recalcproof_' ) ) {
            unset($data[$key]);
        }
    }
    return $data;
}, 99 );
/**
 * A licence that lapsed leaves nothing scheduled. On admin_init, not
 * plugins_loaded: Action Scheduler answers false before init (Driftproof
 * learned this). The renewal hook needs no cleanup; it is simply never
 * registered without a licence.
 */
if ( !function_exists( 'recalcproof_lapse_cleanup' ) ) {
    function recalcproof_lapse_cleanup() : void {
        if ( recalcproof_can_use_paid() || !function_exists( 'as_unschedule_all_actions' ) ) {
            return;
        }
        as_unschedule_all_actions( '', array(), 'recalcproof' );
    }

}
add_action( 'admin_init', 'recalcproof_lapse_cleanup' );
/**
 * Load the plugin, once WooCommerce is known to be there.
 *
 * `Requires Plugins: woocommerce` stops activation without WooCommerce, but
 * says nothing about WooCommerce being active later; without this check a
 * store that deactivates WooCommerce gets fatals instead of a quiet plugin.
 */
add_action( 'plugins_loaded', static function () : void {
    if ( !class_exists( 'WooCommerce' ) ) {
        return;
    }
    require_once RECALCPROOF_PATH . 'includes/class-money.php';
    require_once RECALCPROOF_PATH . 'includes/scan/class-scan-store.php';
    require_once RECALCPROOF_PATH . 'includes/class-log.php';
    // The pure engine: declarations only, no side effects on load.
    foreach ( ( glob( RECALCPROOF_PATH . 'includes/engine/class-*.php' ) ?: array() ) as $engine ) {
        require_once $engine;
    }
    // The adapters: the code that reads WooCommerce and Subscriptions.
    foreach ( ( glob( RECALCPROOF_PATH . 'includes/adapters/class-*.php' ) ?: array() ) as $adapter ) {
        require_once $adapter;
    }
    // The scan layer: interface, then classes, then the checks.
    require_once RECALCPROOF_PATH . 'includes/scan/interface-check.php';
    foreach ( array_merge( ( glob( RECALCPROOF_PATH . 'includes/scan/class-*.php' ) ?: array() ), ( glob( RECALCPROOF_PATH . 'includes/scan/checks/class-*.php' ) ?: array() ) ) as $scan ) {
        require_once $scan;
    }
    // One autoloaded option compared with a constant; dbDelta only on a change.
    Recalcproof_Scan_Store::migrate();
    require_once RECALCPROOF_PATH . 'includes/admin/class-messages.php';
    // Both editions: a refund New York may owe is recorded as the customer cancels.
    require_once RECALCPROOF_PATH . 'includes/class-refund-watch.php';
    Recalcproof_Refund_Watch::boot();
    /*
     * The paid code: what writes, runs in the background, emails or answers
     * WP-CLI. Without a trial or licence none of it is loaded, so there is no
     * renewal hook (renewals charge the stored amounts), no job and no `wp
     * recalcproof`. Globbed rather than named, so a build that arrives
     * without premium/ runs as the free edition instead of fataling.
     * class-cli.php registers its command as it loads.
     */
    $paid = recalcproof_can_use_paid();
    if ( $paid ) {
        // Interfaces before the classes that implement them (Queueproof's
        // first paid build globbed only class-*.php and never loaded).
        foreach ( array_merge( ( glob( RECALCPROOF_PATH . 'premium/interface-*.php' ) ?: array() ), ( glob( RECALCPROOF_PATH . 'premium/class-*.php' ) ?: array() ) ) as $file ) {
            require_once $file;
        }
    }
    $paid = $paid && class_exists( 'Recalcproof_Renewal_Hook' );
    if ( $paid ) {
        // The hook that changes money, the daily jobs and the notices. Outside
        // is_admin(): all of it runs in Action Scheduler's background request.
        Recalcproof_Renewal_Hook::boot();
        Recalcproof_Scheduler::boot();
        Recalcproof_Notices::boot();
        Recalcproof_Price_Notices::boot();
        Recalcproof_Price_Hold::boot();
        // Outside is_admin() too: Subscriptions' reminders are sent from the queue.
        Recalcproof_Reminder_Line::boot();
    }
    if ( is_admin() ) {
        require_once RECALCPROOF_PATH . 'includes/admin/class-admin.php';
        require_once RECALCPROOF_PATH . 'includes/admin/class-metabox.php';
        if ( $paid ) {
            require_once RECALCPROOF_PATH . 'premium/admin/class-admin-pro.php';
            require_once RECALCPROOF_PATH . 'premium/admin/class-metabox-pro.php';
            ( new Recalcproof_Admin_Pro() )->boot();
            ( new Recalcproof_Metabox_Pro() )->boot();
        } else {
            ( new Recalcproof_Admin() )->boot();
            ( new Recalcproof_Metabox() )->boot();
        }
    } elseif ( $paid ) {
        ( new Recalcproof_My_Account() )->boot();
    }
} );