<?php
/**
 * Plugin Name:       Paid Orders Only for Meta for WooCommerce
 * Description:       Unofficial add-on. Holds the Purchase event of Meta for WooCommerce until the order is paid, then lets that plugin send it once, with the customer's own details. No settings. Not affiliated with Meta or WooCommerce.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paid-orders-only-for-meta-for-woocommerce
 *
 * This add-on makes no network requests. Every event is built and sent by Meta for WooCommerce.
 *
 * @package PaidOrdersOnly
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stand-in for the pixel object while an event is sent outside the customer's page.
 *
 * The real object holds the details of whoever is logged in to the current request (for
 * example the shop manager marking the order paid) and prints browser code into the page.
 */
final class POOMW_Silent_Pixel {
	/**
	 * Answers any method: no user details, no browser code.
	 *
	 * @param string $name Method name.
	 * @param array  $args Arguments.
	 * @return array|null
	 */
	public function __call( $name, $args ) {
		return 'get_user_info' === $name ? array() : null;
	}
}

/**
 * The add-on.
 */
final class POOMW_Plugin {

	/** Order meta: 'yes' = waiting for payment, 'no' = the customer had not agreed, 'system' = no cookies in the request, so no known customer. */
	const STATE = '_poomw_state';

	/** Order meta: _fbp, _fbc and page address from checkout (IP address and browser only if the order lacks them). */
	const VISITOR = '_poomw_visitor';

	/** Daily clean-up event. */
	const CRON = 'poomw_cleanup';

	/** Tracker class of Meta for WooCommerce. */
	const TRACKER = 'WC_Facebookcommerce_EventsTracker';

	/** The purchase hooks of Meta for WooCommerce, with their priorities. */
	const HOOKS = array(
		'woocommerce_new_order'                  => 10,
		'woocommerce_process_shop_order_meta'    => 20,
		'woocommerce_checkout_update_order_meta' => 30,
		'woocommerce_thankyou'                   => 40,
	);

	/** Statuses Meta for WooCommerce is able to report. */
	const REPORTABLE = array( 'processing', 'completed', 'on-hold', 'pending' );

	/** @var object|null Tracker of Meta for WooCommerce, once taken over. */
	private static $tracker = null;

	/** Registers the add-on. */
	public static function boot() {
		// The tracker is built during init. Orders are placed later in the request.
		add_action( 'woocommerce_init', array( __CLASS__, 'attach' ), PHP_INT_MAX );
		add_action( 'init', array( __CLASS__, 'attach' ), 11 );
		add_action( 'wp_loaded', array( __CLASS__, 'attach' ), 0 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( self::CRON, array( __CLASS__, 'cleanup' ) );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
	}

	/** Declares support for HPOS and the block checkout. */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}

	/* ---------- Taking over the four hooks ---------- */

	/** Swaps the four purchase callbacks for gated ones. All or nothing. */
	public static function attach() {
		if ( null !== self::$tracker ) {
			return;
		}

		$tracker = self::find_tracker();
		if ( ! $tracker || '' !== self::incompatibility() ) {
			return;
		}

		self::$tracker = $tracker;
		foreach ( self::HOOKS as $hook => $priority ) {
			remove_action( $hook, array( $tracker, 'inject_purchase_event' ), $priority );
		}
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 10, 2 );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'on_admin_save' ), 20 );
		add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'on_checkout' ), 30 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'on_thankyou' ), 40 );

		// A second try at paying: refresh what is stored from the customer's own request.
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'hold' ), 30 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'hold' ), 30 );

		// After Meta for WooCommerce's own point-of-sale callback (10).
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );

		// Subscription plugins copy order meta to new orders. Ours must not travel.
		foreach ( array( 'subscription', 'parent', 'renewal_order', 'resubscribe_order' ) as $type ) {
			add_filter( "wc_subscriptions_{$type}_data", array( __CLASS__, 'drop_copied_meta' ) );
		}
	}

	/**
	 * Finds the tracker, but only if it is on all four hooks at the expected priorities.
	 *
	 * @return object|null
	 */
	private static function find_tracker() {
		global $wp_filter;

		$found = null;
		foreach ( self::HOOKS as $hook => $priority ) {
			$here = null;
			foreach ( $wp_filter[ $hook ]->callbacks[ $priority ] ?? array() as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_a( $function[0], self::TRACKER ) && 'inject_purchase_event' === $function[1] ) {
					$here = $function[0];
				}
			}
			if ( ! is_object( $here ) || ( $found && $here !== $found ) ) {
				return null;
			}
			$found = $here;
		}
		return $found;
	}

	/**
	 * Checks the parts of Meta for WooCommerce this add-on relies on.
	 *
	 * @return string Empty when everything is as expected, otherwise what is missing.
	 */
	private static function incompatibility() {
		foreach ( array( 'inject_purchase_event', 'get_fbp', 'get_fbc' ) as $method ) {
			if ( ! method_exists( self::TRACKER, $method ) ) {
				return $method . '()';
			}
		}
		foreach ( array( 'META_EVENT_ID', 'META_PURCHASE_TRACKED_SERVER' ) as $constant ) {
			if ( ! defined( self::TRACKER . '::' . $constant ) ) {
				return $constant;
			}
		}
		foreach ( array( 'pixel' => false, 'cached_fbp' => true, 'cached_fbc' => true ) as $name => $static ) {
			if ( ! property_exists( self::TRACKER, $name ) ) {
				return '$' . $name;
			}
			$property = new ReflectionProperty( self::TRACKER, $name );
			if ( $property->isStatic() !== $static || $property->hasType() ) {
				return '$' . $name;
			}
		}
		foreach ( array( 'is_held', 'should_suppress_frontend_send' ) as $method ) {
			if ( ! is_callable( array( '\WooCommerce\Facebook\Events\FacebookSignalsState', $method ) ) ) {
				return 'FacebookSignalsState::' . $method . '()';
			}
		}
		if ( ! class_exists( 'WC_Facebookcommerce_Utils' ) || ! is_callable( array( 'WC_Facebookcommerce_Utils', 'is_admin_user' ) ) ) {
			return 'is_admin_user()';
		}
		return '';
	}

	/** One line in the admin when the add-on is doing nothing. */
	public static function notice() {
		if ( null !== self::$tracker || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'facebook_for_woocommerce' ) ) {
			$reason = __( 'Meta for WooCommerce is not running.', 'paid-orders-only-for-meta-for-woocommerce' );
		} elseif ( ! class_exists( self::TRACKER, false ) ) {
			$reason = __( 'Meta for WooCommerce has no pixel connected yet.', 'paid-orders-only-for-meta-for-woocommerce' );
		} else {
			$missing = self::incompatibility();
			$reason  = sprintf(
				/* translators: %s: name of a missing function or hook. */
				__( 'this version of Meta for WooCommerce, or its pixel setting, differs from what the add-on expects (%s).', 'paid-orders-only-for-meta-for-woocommerce' ),
				'' !== $missing ? $missing : 'purchase hooks'
			);
		}

		printf(
			'<div class="notice notice-warning"><p>%s %s</p></div>',
			esc_html__( 'Paid Orders Only for Meta for WooCommerce is changing nothing:', 'paid-orders-only-for-meta-for-woocommerce' ),
			esc_html( $reason )
		);
	}

	/* ---------- Gated callbacks ---------- */

	/**
	 * Runs on woocommerce_new_order.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_new_order( $order_id, $order = null ) {
		if ( ! $order instanceof WC_Order || $order->get_id() !== (int) $order_id ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order || self::is_paid( $order ) ) {
			self::$tracker->inject_purchase_event( $order_id, $order ? $order : null );
			return;
		}
		self::hold( $order );
	}

	/**
	 * Runs when an order is saved on its admin screen. Never stores anything: this is staff.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_admin_save( $order_id ) {
		if ( self::is_paid( wc_get_order( $order_id ) ) ) {
			self::$tracker->inject_purchase_event( $order_id );
		}
	}

	/**
	 * Runs on the classic checkout, including a second try on the same order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_checkout( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( self::is_paid( $order ) ) {
			self::$tracker->inject_purchase_event( $order_id );
		} elseif ( $order instanceof WC_Order ) {
			self::hold( $order );
		}
	}

	/**
	 * Runs on the order-received page.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_thankyou( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! self::is_paid( $order ) ) {
			// The customer has withdrawn consent since checkout: do not send later either.
			if ( 'yes' === $order->get_meta( self::STATE ) && self::is_held() ) {
				self::store( $order, 'no', array() );
			}
			return;
		}

		// Meta matches browser and server events by event_id for 48 hours. If the server event
		// is older than that, a first browser event now would be counted as another purchase.
		$paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		if ( $order->meta_exists( constant( self::TRACKER . '::META_PURCHASE_TRACKED_SERVER' ) ) && $paid && $paid->getTimestamp() < time() - 2 * DAY_IN_SECONDS ) {
			return;
		}

		self::$tracker->inject_purchase_event( $order_id );
		self::forget( wc_get_order( $order_id ), true );
	}

	/**
	 * Runs when an order changes status, whoever caused it.
	 *
	 * @param int           $order_id Order ID.
	 * @param string        $from     Old status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$state = $order->get_meta( self::STATE );
		if ( '' === $state ) {
			return; // Not held by this add-on: leave it exactly as Meta for WooCommerce left it.
		}

		// Some payment methods confirm the payment in the customer's own browser. If the customer has
		// withdrawn consent since checkout, that browser says so now.
		if ( self::is_customer_request() && ! WC_Facebookcommerce_Utils::is_admin_user() && self::is_held() ) {
			$state = 'no';
		}

		if ( self::is_paid( $order ) ) {
			try {
				if ( 'no' !== $state ) {
					self::send( $order, 'system' === $state );
				}
			} finally {
				self::forget( $order, true );
			}
		} elseif ( in_array( $to, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			// Keep only the marker, which identifies nobody: a late payment can still revive the order.
			self::forget( $order, false );
		}
	}

	/* ---------- Holding ---------- */

	/**
	 * Notes that an unpaid order is waiting, with what is needed to describe the customer later.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function hold( $order ) {
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || self::is_paid( $order ) ) {
			return;
		}
		// Meta for WooCommerce ignores staff and till sales here, so there is nothing to hold.
		if ( WC_Facebookcommerce_Utils::is_admin_user() || self::is_pos_order( $order ) ) {
			return;
		}
		if ( $order->meta_exists( constant( self::TRACKER . '::META_PURCHASE_TRACKED_SERVER' ) ) ) {
			return; // Already sent, for example before this add-on was installed.
		}

		if ( ! self::is_customer_request() ) {
			if ( '' === $order->get_meta( self::STATE ) ) {
				// A customer without cookies (a headless checkout, for example) ends up here too. Ask
				// the same question Meta for WooCommerce asks before sending: held, and neither cron nor admin?
				$is_stopped = \WooCommerce\Facebook\Events\FacebookSignalsState::should_suppress_frontend_send();
				self::store( $order, $is_stopped ? 'no' : 'system', array() );
			}
			return;
		}

		if ( self::is_held() ) {
			self::store( $order, 'no', array() );
			return;
		}

		// Somebody else may be paying through a payment link. Their consent and their Meta IDs
		// say nothing about the customer who placed the order, so keep what was stored then.
		if ( '' !== $order->get_meta( self::STATE ) && ! self::is_same_checkout( $order ) ) {
			return;
		}

		$visitor = array(
			'fbp' => self::cookie_id( 'fbp' ),
			'fbc' => self::cookie_id( 'fbc' ),
			'url' => self::page_url(),
		);
		// WooCommerce normally stores these two on the order itself.
		if ( '' === (string) $order->get_customer_ip_address() ) {
			$visitor['ip'] = WC_Geolocation::get_ip_address();
		}
		if ( '' === (string) $order->get_customer_user_agent() ) {
			$visitor['ua'] = wc_get_user_agent();
		}
		self::store( $order, 'yes', array_filter( $visitor ) );
	}

	/**
	 * Whether a customer's browser is behind this request. Payment notifications carry no cookies.
	 *
	 * @return bool
	 */
	private static function is_customer_request() {
		return ! empty( $_COOKIE ) && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ( ! is_admin() || wp_doing_ajax() );
	}

	/**
	 * Whether the browser session behind this request is the one that placed the order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_same_checkout( $order ) {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		if ( ! $session ) {
			return false;
		}
		return in_array( $order->get_id(), array( absint( $session->get( 'order_awaiting_payment' ) ), absint( $session->get( 'store_api_draft_order' ) ) ), true );
	}

	/**
	 * Whether the visitor's consent state currently stops Meta for WooCommerce from sending.
	 *
	 * @return bool
	 */
	private static function is_held() {
		return (bool) \WooCommerce\Facebook\Events\FacebookSignalsState::is_held();
	}

	/**
	 * The _fbp or _fbc value Meta for WooCommerce would use in this request.
	 *
	 * @param string $name 'fbp' or 'fbc'.
	 * @return string
	 */
	private static function cookie_id( $name ) {
		$value = call_user_func( array( self::TRACKER, 'get_' . $name ) );
		if ( empty( $value ) && isset( $_COOKIE[ '_' . $name ] ) && is_string( $_COOKIE[ '_' . $name ] ) ) {
			$value = sanitize_text_field( wp_unslash( $_COOKIE[ '_' . $name ] ) );
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * The page the customer is on, without query parameters except those that select the page.
	 *
	 * @return string
	 */
	private static function page_url() {
		$is_background = wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX );
		$url           = $is_background ? wp_get_raw_referer() : home_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/' );
		$home          = wp_parse_url( home_url() );
		$parts         = $url ? wp_parse_url( $url ) : false;
		if ( ! $parts || empty( $parts['host'] ) || $parts['host'] !== $home['host'] ) {
			return wc_get_checkout_url();
		}
		parse_str( $parts['query'] ?? '', $query );
		$query = array_intersect_key( $query, array_flip( array( 'page_id', 'p', 'lang' ) ) );
		$path  = ( $parts['path'] ?? '/' ) . ( $query ? '?' . http_build_query( $query ) : '' );
		return esc_url_raw( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path );
	}

	/**
	 * Whether a point-of-sale plugin supported by Meta for WooCommerce made this order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function is_pos_order( $order ) {
		$registry = '\WooCommerce\Facebook\Events\POS\POS_Integration_Registry';
		return class_exists( $registry ) && method_exists( $registry, 'match' ) && null !== ( new $registry() )->match( $order );
	}

	/**
	 * Whether the order counts as paid, and has a status Meta for WooCommerce can report.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	private static function is_paid( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		/**
		 * Filters the statuses in which the Purchase event may be sent.
		 *
		 * Only processing, completed, on-hold and pending have an effect, because Meta for
		 * WooCommerce ignores every other status.
		 *
		 * @param string[] $statuses Default: wc_get_is_paid_statuses(), without on-hold.
		 * @param WC_Order $order    Order.
		 */
		$statuses = (array) apply_filters( 'poomw_paid_statuses', wc_get_is_paid_statuses(), $order );
		$status   = $order->get_status();
		return in_array( $status, self::REPORTABLE, true ) && in_array( $status, $statuses, true );
	}

	/* ---------- Order meta ---------- */

	/**
	 * Stores the marker and the visitor details.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $state   State.
	 * @param array    $visitor Visitor details.
	 */
	private static function store( $order, $state, array $visitor ) {
		$event_id = constant( self::TRACKER . '::META_EVENT_ID' );
		if ( $order->get_meta( self::STATE ) === $state && ( $order->get_meta( self::VISITOR ) ? $order->get_meta( self::VISITOR ) : array() ) === $visitor ) {
			return;
		}

		$order->update_meta_data( self::STATE, $state );
		if ( $visitor ) {
			$order->update_meta_data( self::VISITOR, $visitor );
		} else {
			$order->delete_meta_data( self::VISITOR );
		}
		// One ID from the start, so that a notification and the returning customer, arriving at
		// the same moment, cannot each make their own. Meta for WooCommerce reuses it.
		if ( ! $order->get_meta( $event_id ) ) {
			$order->update_meta_data( $event_id, wp_generate_uuid4() );
		}
		self::save( $order );
	}

	/**
	 * Removes what this add-on stored.
	 *
	 * @param WC_Order|false $order Order.
	 * @param bool           $all   Also remove the marker.
	 */
	private static function forget( $order, $all ) {
		if ( ! $order instanceof WC_Order || ! ( $order->meta_exists( self::VISITOR ) || ( $all && $order->meta_exists( self::STATE ) ) ) ) {
			return;
		}
		$order->delete_meta_data( self::VISITOR );
		if ( $all ) {
			$order->delete_meta_data( self::STATE );
		}
		self::save( $order );
	}

	/**
	 * Saves order meta. During woocommerce_new_order the order is half saved, so wait for it to finish.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function save( $order ) {
		if ( ! doing_action( 'woocommerce_new_order' ) ) {
			$order->save_meta_data();
			return;
		}
		$done = false;
		$save = static function ( $saved = null ) use ( $order, &$done ) {
			if ( ! $done && ( $saved === $order || ! $saved instanceof WC_Abstract_Order ) ) {
				$done = true;
				$order->save_meta_data();
			}
		};
		add_action( 'woocommerce_after_order_object_save', $save, 2 );
		add_action( 'shutdown', $save, 1 );
	}

	/**
	 * Keeps this add-on's meta off subscriptions and renewal orders.
	 *
	 * @param mixed $data Meta being copied.
	 * @return mixed
	 */
	public static function drop_copied_meta( $data ) {
		if ( is_array( $data ) ) {
			unset( $data[ self::STATE ], $data[ self::VISITOR ] );
		}
		return $data;
	}

	/* ---------- Sending ---------- */

	/**
	 * Lets Meta for WooCommerce send the event as if the customer were making this request.
	 *
	 * The current request may be a payment provider's notification, a cron job or a shop
	 * manager's click. None of that may end up in the event, so it is put aside and restored.
	 *
	 * @param WC_Order $order     Order.
	 * @param bool     $is_system Whether the order was made without a customer present.
	 */
	private static function send( $order, $is_system ) {
		$visitor = $order->get_meta( self::VISITOR );
		$visitor = is_array( $visitor ) ? $visitor : array();
		$ip      = (string) $order->get_customer_ip_address();
		$ip      = '' !== $ip ? $ip : (string) ( $visitor['ip'] ?? '' );
		$ua      = (string) $order->get_customer_user_agent();
		$ua      = '' !== $ua ? $ua : (string) ( $visitor['ua'] ?? '' );
		if ( '' === $ua && $is_system ) {
			$ua = 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url();
		}
		$url   = (string) ( $visitor['url'] ?? wc_get_checkout_url() );
		$parts = wp_parse_url( $url );

		$server  = $_SERVER;
		$cookie  = $_COOKIE;
		$get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification
		$request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification
		$session = $_SESSION ?? null;
		$user_id = get_current_user_id();

		$pixel = self::property( 'pixel' );
		$fbp   = self::property( 'cached_fbp' );
		$fbc   = self::property( 'cached_fbc' );
		$old   = array( $pixel->getValue( self::$tracker ), $fbp->getValue(), $fbc->getValue() );

		try {
			unset( $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'], $_GET['fbclid'], $_REQUEST['_wp_http_referer'] );
			if ( '' !== $ip ) {
				$_SERVER['REMOTE_ADDR'] = $ip;
			}
			if ( '' !== $ua ) {
				$_SERVER['HTTP_USER_AGENT'] = wp_slash( $ua );
			}
			$_SERVER['REQUEST_URI']  = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			$_SERVER['HTTP_REFERER'] = $url;
			$_COOKIE                 = array();
			if ( null !== $session ) {
				$_SESSION = array();
			}
			$pixel->setValue( self::$tracker, new POOMW_Silent_Pixel() );
			$fbp->setValue( null, (string) ( $visitor['fbp'] ?? '' ) );
			$fbc->setValue( null, (string) ( $visitor['fbc'] ?? '' ) );

			// Consent was given at checkout. A site that holds signals for visitors without a
			// consent cookie would otherwise hold them for the payment provider too.
			add_filter( 'facebook_signals_held', '__return_false', PHP_INT_MAX );

			// Meta for WooCommerce skips staff so that their browsing is not reported. This event
			// describes the customer, so it is sent also when staff mark the order paid.
			if ( $user_id && WC_Facebookcommerce_Utils::is_admin_user() ) {
				wp_set_current_user( 0 );
			}

			self::$tracker->inject_purchase_event( $order->get_id(), $order );
		} finally {
			remove_filter( 'facebook_signals_held', '__return_false', PHP_INT_MAX );
			if ( get_current_user_id() !== $user_id ) {
				wp_set_current_user( $user_id );
			}
			$pixel->setValue( self::$tracker, $old[0] );
			$fbp->setValue( null, $old[1] );
			$fbc->setValue( null, $old[2] );
			$_SERVER  = $server;
			$_COOKIE  = $cookie;
			$_GET     = $get;
			$_REQUEST = $request;
			if ( null !== $session ) {
				$_SESSION = $session;
			}
		}
	}

	/**
	 * Opens a private property of the tracker.
	 *
	 * @param string $name Property name.
	 * @return ReflectionProperty
	 */
	private static function property( $name ) {
		$property = new ReflectionProperty( self::TRACKER, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		return $property;
	}

	/* ---------- Clean-up ---------- */

	/** Daily: drops visitor details from orders still unpaid after 30 days. */
	public static function cleanup() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$query = array(
			'type'         => 'shop_order',
			'status'       => 'any',
			'limit'        => 200,
			'date_created' => '<' . ( time() - 30 * DAY_IN_SECONDS ),
			'meta_key'     => self::VISITOR, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_compare' => 'EXISTS',
		);
		// Orders drop out of the query once cleaned. The limit only guards against a save that fails.
		for ( $round = 0; $round < 50; $round++ ) {
			$orders = wc_get_orders( $query );
			foreach ( $orders as $order ) {
				self::forget( $order, false );
			}
			if ( count( $orders ) < 200 ) {
				return;
			}
		}
	}

	/** On activation: plans the daily clean-up. */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/** On deactivation: removes everything this add-on stored, from both kinds of order storage. */
	public static function deactivate() {
		global $wpdb;

		wp_clear_scheduled_hook( self::CRON );
		foreach ( array( self::STATE, self::VISITOR ) as $key ) {
			delete_metadata( 'post', 0, $key, '', true );
			$table = $wpdb->prefix . 'wc_orders_meta';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
				// phpcs:ignore WordPress.DB
				$wpdb->delete( $table, array( 'meta_key' => $key ) );
			}
		}
		wp_cache_flush();
	}
}

POOMW_Plugin::boot();
register_activation_hook( __FILE__, array( 'POOMW_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'POOMW_Plugin', 'deactivate' ) );
