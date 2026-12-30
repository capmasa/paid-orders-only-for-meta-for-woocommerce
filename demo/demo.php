<?php
/**
 * Demo only, for WordPress Playground. Not part of the add-on. Do not install this on a real shop.
 *
 * Stops every request to Meta and lists the Purchase events that would have been sent.
 */

defined( 'ABSPATH' ) || exit;

// Nothing leaves this demo for Meta: server requests end here, browser scripts are refused below.
add_filter(
	'pre_http_request',
	static function ( $response, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! preg_match( '/(^|\.)(facebook\.com|facebook\.net|fb\.com)$/', $host ) ) {
			return $response;
		}
		$body = is_string( $args['body'] ?? null ) ? json_decode( $args['body'], true ) : ( $args['body'] ?? array() );
		if ( preg_match( '#/events$#', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			$log = get_option( 'pom_demo_events', array() );
			foreach ( $body['data'] ?? array() as $event ) {
				if ( 'Purchase' === ( $event['event_name'] ?? '' ) ) {
					$log[] = array(
						'order' => (int) ( $event['custom_data']['order_id'] ?? 0 ),
						'value' => $event['custom_data']['value'] ?? '',
						'id'    => $event['event_id'] ?? '',
					);
				}
			}
			update_option( 'pom_demo_events', $log, false );
		}
		return array(
			'headers'  => array(),
			'body'     => '{"events_received":1}',
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	PHP_INT_MAX,
	3
);
add_action(
	'send_headers',
	static function () {
		header( "Content-Security-Policy: script-src 'self' 'unsafe-inline' 'unsafe-eval' blob:; img-src 'self' data:; connect-src 'self'" );
	}
);
add_filter( 'pre_wp_mail', '__return_true' );

/** Places one unpaid order. */
function pom_demo_order( $group, $story, $total ) {
	$order = new WC_Order();
	$item  = new WC_Order_Item_Product();
	$item->set_props( array( 'product' => wc_get_product( (int) get_option( 'pom_demo_product' ) ), 'quantity' => 1, 'subtotal' => $total, 'total' => $total ) );
	$order->add_item( $item );
	$order->set_created_via( 'checkout' );
	$order->set_billing_email( 'customer@example.com' );
	$order->set_customer_ip_address( '203.0.113.7' );
	$order->set_customer_user_agent( 'Demo browser' );
	$order->set_total( $total );
	$order->set_status( 'pending' );
	$order->save();

	$rows                     = get_option( 'pom_demo_rows', array() );
	$rows[ $order->get_id() ] = array( 'group' => $group, 'story' => $story );
	update_option( 'pom_demo_rows', $rows, false );
	return $order;
}

/** The same three orders, once without the add-on and once with it. */
function pom_demo_seed( $group ) {
	pom_demo_order( $group, 'Customer never pays', 40 );
	pom_demo_order( $group, 'Payment fails', 55 )->update_status( 'failed' );
	pom_demo_order( $group, 'Payment arrives later', 70 )->payment_complete( 'DEMO' );
}

// The visitor of the demo page is an ordinary customer, not staff.
add_action(
	'template_redirect',
	static function () {
		if ( ! isset( $_GET['pom_demo'] ) ) {
			return;
		}
		// Playground logs visitors in as admin, and Meta for WooCommerce never reports orders placed by staff.
		wp_set_current_user( 0 );
		$do = sanitize_key( $_POST['do'] ?? '' );
		if ( $do ) {
			$order = wc_get_order( absint( $_POST['order'] ?? 0 ) );
			if ( 'place' === $do ) {
				pom_demo_order( 'yours', 'Your order', 25 );
			} elseif ( $order && 'pay' === $do && 'pending' === $order->get_status() ) {
				$order->payment_complete( 'DEMO' );
			} elseif ( $order && 'fail' === $do && 'pending' === $order->get_status() ) {
				$order->update_status( 'failed' );
			}
			wp_safe_redirect( home_url( '/?pom_demo=1' ) );
			exit;
		}
		pom_demo_page();
		exit;
	}
);

/** Prints the page. */
function pom_demo_page() {
	wp_cache_delete( 'pom_demo_events', 'options' );
	$rows   = get_option( 'pom_demo_rows', array() );
	$events = array_count_values( array_column( get_option( 'pom_demo_events', array() ), 'order' ) );
	$groups = array(
		'before' => 'Without the add-on',
		'after'  => 'With the add-on',
		'yours'  => 'Try it yourself (the add-on is on)',
	);
	?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Demo: Paid Orders Only for Meta for WooCommerce</title>
<style>body{font:16px/1.5 system-ui,sans-serif;max-width:820px;margin:24px auto;padding:0 16px;color:#1d2327}h1{font-size:24px;margin:0 0 8px}h2{font-size:18px;margin:24px 0 6px}table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:7px 10px;border-bottom:1px solid #dcdcde}th:last-child,td:last-child{width:34%}.bad{color:#b32d2e;font-weight:600}.ok{color:#00701a}button{font:inherit;padding:3px 10px;margin-right:6px;cursor:pointer}form{display:inline}.small{font-size:14px;color:#50575e}</style></head><body>
<h1>Which orders does Meta get as a purchase?</h1>
<p>This is a test shop in your browser with made-up orders. Requests to Meta are stopped and counted here, so nothing is sent.</p>
	<?php foreach ( $groups as $group => $title ) : ?>
<h2><?php echo esc_html( $title ); ?></h2>
		<?php if ( 'yours' === $group ) : ?>
<form method="post"><button name="do" value="place">Place an unpaid order</button></form>
		<?php endif; ?>
		<?php $mine = array_filter( $rows, static function ( $row ) use ( $group ) { return $group === $row['group']; } ); ?>
		<?php if ( $mine ) : ?>
<table><tr><th>Order</th><th>What happens</th><th>Status</th><th>Purchase events for Meta</th></tr>
			<?php
			foreach ( $mine as $id => $row ) :
				$order = wc_get_order( $id );
				$count = $events[ $id ] ?? 0;
				$paid  = $order->is_paid();
				?>
<tr><td>#<?php echo (int) $id; ?></td><td><?php echo esc_html( $row['story'] ); ?>
				<?php if ( 'yours' === $group && 'pending' === $order->get_status() ) : ?>
<br><form method="post"><input type="hidden" name="order" value="<?php echo (int) $id; ?>"><button name="do" value="pay">Payment arrives</button><button name="do" value="fail">Payment fails</button></form>
				<?php endif; ?>
</td><td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td><td class="<?php echo ( $count > 0 ) === $paid ? 'ok' : 'bad'; ?>"><?php echo (int) $count . ( $count && ! $paid ? ' (nobody paid)' : '' ); ?></td></tr>
			<?php endforeach; ?>
</table>
		<?php endif; ?>
	<?php endforeach; ?>
<p class="small">WordPress <?php echo esc_html( get_bloginfo( 'version' ) ); ?>, WooCommerce <?php echo esc_html( WC_VERSION ); ?>, Meta for WooCommerce <?php echo esc_html( facebook_for_woocommerce()->get_version() ); ?>, add-on <?php echo class_exists( 'POOMW_Plugin' ) ? 'active' : 'not active'; ?>. Only server events are counted; the browser event on the order-received page is not part of this demo.</p>
</body></html>
	<?php
}
