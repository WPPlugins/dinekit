<?php
/**
 * Order notification emails — customer confirmation + kitchen alert. Sent via
 * wp_mail (HTML, escaped). Transactional (the customer just placed the order).
 *
 * @package DineKit
 */

namespace DineKit\Ordering\Emails;

use DineKit\Ordering;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Are order emails on?
 *
 * @return bool
 */
function enabled() {
	$s = Ordering\get_settings();
	return ! empty( $s['emails_enabled'] );
}

/**
 * Kitchen recipient (falls back to the site admin).
 *
 * @return string
 */
function admin_recipient() {
	$s = Ordering\get_settings();
	return ! empty( $s['notify_email'] ) && is_email( $s['notify_email'] )
		? $s['notify_email']
		: (string) get_option( 'admin_email' );
}

/**
 * Currency formatter using the plugin's settings.
 *
 * @param float $n Amount.
 * @return string
 */
function money( $n ) {
	require_once DINEKIT_DIR . 'includes/settings.php';
	$s      = \DineKit\Settings\get();
	$value  = number_format( (float) $n, 2 );
	$symbol = (string) $s['currency'];
	return 'after' === $s['currencyPosition'] ? $value . $symbol : $symbol . $value;
}

/**
 * Gather an order's details for an email.
 *
 * @param int $id Order id.
 * @return array<string,mixed>
 */
function order_data( $id ) {
	$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	require_once DINEKIT_DIR . 'includes/tax.php';
	$tax_added = \DineKit\Tax\added( $id ); // Tax on top of the prices (0 when included).
	return array(
		'id'         => (int) $id,
		'number'     => (int) get_post_meta( $id, 'dinekit_order_number', true ),
		'items'      => is_array( $items ) ? $items : array(),
		// What the guest pays: food, service charge, tip, less discounts, plus any tax on top.
		'total'      => \DineKit\Ordering\grand_total( $id ),
		'service'    => (float) get_post_meta( $id, 'dinekit_order_service', true ),
		'tip'        => (float) get_post_meta( $id, 'dinekit_order_tip', true ),
		'tax_added'  => $tax_added,
		'rounding'   => \DineKit\Ordering\cash_rounding_total( $id ), // Cash rounding (signed, 0 when none).
		'name'       => (string) get_post_meta( $id, 'dinekit_order_name', true ),
		'email'      => (string) get_post_meta( $id, 'dinekit_order_email', true ),
		'phone'      => (string) get_post_meta( $id, 'dinekit_order_phone', true ),
		// A scheduled pre-order folds its day into the printed time ("Sat 2 Aug
		// · 09:30") so every template that shows {when} shows the day too.
		'when'       => ( static function () use ( $id ) {
			$when = (string) get_post_meta( $id, 'dinekit_order_when', true );
			$date = (string) get_post_meta( $id, 'dinekit_order_when_date', true );
			if ( 'asap' !== $when && '' !== $when ) {
				require_once DINEKIT_DIR . 'includes/hours.php';
				$when = \DineKit\Hours\format_time( $when ); // Site Time format, e.g. "7:30 pm".
			}
			if ( '' !== $date && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return date_i18n( 'D j M', strtotime( $date . ' 12:00:00' ) ) . ' · ' . $when;
			}
			return $when;
		} )(),
		'notes'      => (string) get_post_meta( $id, 'dinekit_order_notes', true ),
		'fulfilment' => 'delivery' === get_post_meta( $id, 'dinekit_order_fulfilment', true ) ? 'delivery' : 'collection',
		'address'    => (string) get_post_meta( $id, 'dinekit_order_address', true ),
		'fee'        => (float) get_post_meta( $id, 'dinekit_order_fee', true ),
	);
}

/**
 * The order's core details as HTML (items + total + collection + notes). The
 * branded shell + intro are added by the shared email module, so venues can
 * rebrand + reword without breaking these facts.
 *
 * @param array<string,mixed> $d Order data.
 * @return string
 */
function order_inner( $d ) {
	$when = 'asap' === $d['when'] ? __( 'As soon as possible', 'dinekit' ) : $d['when'];
	/* translators: %d: order number. */
	$head = sprintf( __( 'Order #%d', 'dinekit' ), $d['number'] );
	$rno  = ! empty( $d['id'] ) ? (string) get_post_meta( (int) $d['id'], 'dinekit_order_receipt_no', true ) : '';
	if ( '' !== $rno ) {
		/* translators: %s: receipt number. */
		$head .= ' · ' . sprintf( __( 'Receipt no. %s', 'dinekit' ), $rno );
	}
	$html  = '<p style="font-size:14px;color:#64748b;margin:0 0 12px">' . esc_html( $head ) . '</p>';
	$html .= '<table style="width:100%;border-collapse:collapse;font-size:14px">';
	foreach ( $d['items'] as $line ) {
		$mods = array();
		foreach ( (array) ( $line['chosen'] ?? array() ) as $c ) {
			$mods[] = $c['label'];
		}
		foreach ( (array) ( $line['removed'] ?? array() ) as $r ) {
			$mods[] = sprintf( /* translators: %s: removed ingredient. */ __( 'no %s', 'dinekit' ), $r );
		}
		$name  = $line['qty'] . '× ' . $line['title'] . ( ! empty( $line['priceLabel'] ) ? ' (' . $line['priceLabel'] . ')' : '' );
		$html .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0">' .
			'<strong>' . esc_html( $name ) . '</strong>' .
			( $mods ? '<br><span style="color:#64748b;font-size:13px">' . esc_html( implode( ', ', $mods ) ) . '</span>' : '' ) .
			'</td><td style="padding:6px 10px;border-bottom:1px solid #e2e8f0;text-align:right;white-space:nowrap">' . esc_html( money( $line['lineTotal'] ) ) . '</td></tr>';
	}
	// Discounts and complimentary items, each on its own line.
	foreach ( array(
		'service' => __( 'Service charge', 'dinekit' ),
		'tip'     => __( 'Tip', 'dinekit' ),
	) as $key => $label ) {
		if ( ! empty( $d[ $key ] ) ) {
			$html .= '<tr><td style="padding:4px 10px;color:#64748b">' . esc_html( $label ) . '</td><td style="padding:4px 10px;text-align:right;color:#64748b">' . esc_html( money( $d[ $key ] ) ) . '</td></tr>';
		}
	}
	if ( ! empty( $d['id'] ) ) {
		foreach ( \DineKit\Ordering\adjustments( (int) $d['id'] ) as $a ) {
			if ( 'comp' === ( $a['kind'] ?? '' ) ) {
				/* translators: 1: quantity, 2: item name. */
				$label = sprintf( __( 'Complimentary: %1$d× %2$s', 'dinekit' ), (int) ( $a['qty'] ?? 1 ), (string) ( $a['title'] ?? '' ) );
			} elseif ( 'loyalty' === ( $a['kind'] ?? '' ) ) {
				$label = __( 'Loyalty points', 'dinekit' );
			} else {
				$label = ! empty( $a['pct'] )
					/* translators: %s: percent. */
					? sprintf( __( 'Discount %s%%', 'dinekit' ), (float) $a['pct'] + 0 )
					: __( 'Discount', 'dinekit' );
			}
			$html .= '<tr><td style="padding:4px 10px;color:#64748b">' . esc_html( $label ) . '</td><td style="padding:4px 10px;text-align:right;color:#64748b">−' . esc_html( money( $a['amount'] ) ) . '</td></tr>';
		}
	}
	if ( ! empty( $d['tax_added'] ) ) {
		$html .= '<tr><td style="padding:4px 10px;color:#64748b">' . esc_html__( 'Tax', 'dinekit' ) . '</td><td style="padding:4px 10px;text-align:right;color:#64748b">' . esc_html( money( $d['tax_added'] ) ) . '</td></tr>';
	}
	if ( ! empty( $d['rounding'] ) ) {
		$html .= '<tr><td style="padding:4px 10px;color:#64748b">' . esc_html__( 'Cash rounding', 'dinekit' ) . '</td><td style="padding:4px 10px;text-align:right;color:#64748b">' . esc_html( ( $d['rounding'] < 0 ? '−' : '+' ) . money( abs( (float) $d['rounding'] ) ) ) . '</td></tr>';
	}
	$html .= '<tr><td style="padding:8px 10px;font-weight:800">' . esc_html__( 'Total', 'dinekit' ) . '</td>' .
		'<td style="padding:8px 10px;text-align:right;font-weight:800">' . esc_html( money( $d['total'] ) ) . '</td></tr>';
	if ( ! empty( $d['fee'] ) ) {
		$html .= '<tr><td style="padding:2px 10px;color:#64748b">' . esc_html__( 'incl. delivery', 'dinekit' ) . '</td><td style="padding:2px 10px;text-align:right;color:#64748b">' . esc_html( money( $d['fee'] ) ) . '</td></tr>';
	}
	$html .= '</table>';
	if ( 'delivery' === ( $d['fulfilment'] ?? 'collection' ) ) {
		$html .= '<p style="font-size:14px;margin:14px 0 0"><strong>' . esc_html__( 'Delivery to:', 'dinekit' ) . '</strong> ' . esc_html( $d['address'] ) . '</p>';
	} else {
		$html .= '<p style="font-size:14px;margin:14px 0 0"><strong>' . esc_html__( 'Collection:', 'dinekit' ) . '</strong> ' . esc_html( $when ) . '</p>';
	}
	if ( $d['notes'] ) {
		$html .= '<p style="font-size:13px;color:#64748b;margin:6px 0 0">' . esc_html( $d['notes'] ) . '</p>';
	}
	if ( ! empty( $d['id'] ) ) {
		$html .= tax_html( (int) $d['id'] );
	}
	return $html;
}

/**
 * The order's tax summary as an email table, or '' when it has none.
 *
 * @param int $id Order id.
 * @return string
 */
function tax_html( $id ) {
	require_once DINEKIT_DIR . 'includes/tax.php';
	$t = \DineKit\Tax\summary( $id );
	if ( ! $t || empty( $t['rows'] ) ) {
		return '';
	}
	$cell  = 'padding:3px 10px;font-size:12px;color:#475569';
	$num   = $cell . ';text-align:right;white-space:nowrap';
	$html  = '<table class="dinekit-email-tax" style="width:100%;border-collapse:collapse;margin-top:14px;border-top:1px solid #e2e8f0">';
	$html .= '<tr><td style="' . $cell . ';font-weight:700">' . esc_html__( 'Rate', 'dinekit' ) . '</td><td style="' . $num . ';font-weight:700">' . esc_html__( 'Net', 'dinekit' ) . '</td><td style="' . $num . ';font-weight:700">' . esc_html__( 'Tax', 'dinekit' ) . '</td><td style="' . $num . ';font-weight:700">' . esc_html__( 'Gross', 'dinekit' ) . '</td></tr>';
	foreach ( $t['rows'] as $r ) {
		$html .= '<tr><td style="' . $cell . '">' . esc_html( $r['name'] . ' ' . ( 0 + $r['rate'] ) . '%' ) . '</td><td style="' . $num . '">' . esc_html( money( $r['net'] ) ) . '</td><td style="' . $num . '">' . esc_html( money( $r['tax'] ) ) . '</td><td style="' . $num . '">' . esc_html( money( $r['gross'] ) ) . '</td></tr>';
	}
	$html .= '<tr><td style="' . $cell . ';font-weight:700">' . esc_html__( 'Total tax', 'dinekit' ) . '</td><td style="' . $num . '">' . esc_html( money( $t['net'] ) ) . '</td><td style="' . $num . ';font-weight:700">' . esc_html( money( $t['tax'] ) ) . '</td><td style="' . $num . '">' . esc_html( money( $t['gross'] ) ) . '</td></tr>';
	$note  = empty( $t['exclusive'] ) ? __( 'Prices include tax.', 'dinekit' ) : __( 'Tax added to prices.', 'dinekit' );
	$html .= '</table><p style="font-size:12px;color:#64748b;margin:4px 0 0">' . esc_html( $note ) . '</p>';
	return $html;
}

/**
 * The restaurant's business details as an email footer block, or '' when
 * none are filled in.
 *
 * @return string
 */
function business_html() {
	require_once DINEKIT_DIR . 'includes/tax.php';
	$b = \DineKit\Tax\business();
	if ( empty( $b ) ) {
		return '';
	}
	$lines = array();
	foreach ( array( 'name', 'legal_name', 'address' ) as $k ) {
		$same_as_name = 'legal_name' === $k && ( $b['name'] ?? '' ) === $b['legal_name'];
		if ( ! empty( $b[ $k ] ) && ! $same_as_name ) {
			$lines[] = $b[ $k ];
		}
	}
	if ( ! empty( $b['reg_address'] ) ) {
		/* translators: %s: registered office address. */
		$lines[] = sprintf( __( 'Registered office: %s', 'dinekit' ), $b['reg_address'] );
	}
	if ( ! empty( $b['company_no'] ) ) {
		/* translators: %s: company registration number. */
		$lines[] = sprintf( __( 'Company no. %s', 'dinekit' ), $b['company_no'] );
	}
	if ( ! empty( $b['tax_no'] ) ) {
		/* translators: %s: VAT or tax registration number. */
		$lines[] = sprintf( __( 'VAT / tax no. %s', 'dinekit' ), $b['tax_no'] );
	}
	$contact = implode( ' · ', array_filter( array( $b['phone'] ?? '', $b['email'] ?? '' ) ) );
	if ( '' !== $contact ) {
		$lines[] = $contact;
	}
	return '<p class="dinekit-email-business" style="font-size:12px;color:#64748b;margin:16px 0 0;line-height:1.5">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p>';
}

/**
 * Template placeholders for an order.
 *
 * @param array<string,mixed> $d Order data.
 * @return array<string,string>
 */
function order_vars( $d ) {
	return array(
		'name'   => (string) $d['name'],
		'number' => (string) $d['number'],
		'site'   => (string) wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
	);
}

/**
 * Notify the customer + kitchen about a new order, logging each send.
 *
 * @param int $id Order id.
 * @return void
 */
function new_order( $id ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d     = order_data( $id );
	$inner = order_inner( $d );

	if ( is_email( $d['email'] ) ) {
		// A held order is not confirmed yet — say "received" and let the accept
		// step send the real confirmation. Saying "confirmed" here and then
		// rejecting was the complaint in support ticket #14.
		$held = Ordering\awaiting_acceptance( $id );
		$t    = \DineKit\Emails\template( $held ? 'order_received' : 'order_confirmation', order_vars( $d ) );
		$ok   = \DineKit\Emails\send( $d['email'], $t['subject'], $inner . business_html(), $t['intro'] );
		Ordering\log_email( $id, $d['email'], $held ? 'received' : 'confirmation', $ok );
	}

	/* translators: %d: order number. */
	$subject = sprintf( __( 'New order #%d', 'dinekit' ), $d['number'] );
	$to      = admin_recipient();
	$ok      = \DineKit\Emails\send( $to, $subject, $inner, __( 'A new order has come in:', 'dinekit' ) );
	Ordering\log_email( $id, $to, 'kitchen', $ok );
}

/**
 * Email the customer that the restaurant has accepted their held order.
 *
 * @param int $id Order id.
 * @return void
 */
function accepted( $id ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = order_data( $id );
	if ( ! is_email( $d['email'] ) ) {
		return;
	}
	$t  = \DineKit\Emails\template( 'order_accepted', order_vars( $d ) );
	$ok = \DineKit\Emails\send( $d['email'], $t['subject'], order_inner( $d ) . business_html(), $t['intro'] );
	Ordering\log_email( $id, $d['email'], 'accepted', $ok );
}

/**
 * Email the customer that their order was cancelled (with any refund note).
 *
 * @param int $id Order id.
 * @return void
 */
function cancelled( $id ) {
	if ( ! enabled() ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = order_data( $id );
	if ( ! is_email( $d['email'] ) ) {
		return;
	}
	$t  = \DineKit\Emails\template( 'order_cancelled', order_vars( $d ) );
	$ok = \DineKit\Emails\send( $d['email'], $t['subject'], order_inner( $d ), $t['intro'] );
	Ordering\log_email( $id, $d['email'], 'cancelled', $ok );
}

/**
 * Email an itemised receipt to an address supplied at the till (POS). Sent
 * regardless of the customer-email toggle — the guest asked for it.
 *
 * @param int    $id Order id.
 * @param string $to Recipient email.
 * @return bool
 */
function receipt( $id, $to ) {
	if ( ! is_email( $to ) ) {
		return false;
	}
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = order_data( $id );
	/* translators: %s: site name. */
	$subject = sprintf( __( 'Your receipt from %s', 'dinekit' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	$ok      = \DineKit\Emails\send( $to, $subject, order_inner( $d ) . business_html(), __( 'Thanks for dining with us — here’s your receipt:', 'dinekit' ) );
	Ordering\log_email( $id, $to, 'receipt', $ok );
	return $ok;
}

/**
 * Send a plain-text kitchen ticket to an email-to-print device (e.g. Epson
 * Connect / Star email print). Independent of the customer/kitchen email
 * toggle — it's an operational feed — and only fires when a printer address is
 * configured. Deliberately narrow + unstyled so thermal printers render it
 * cleanly. Logged like any other send so staff can see it went out.
 *
 * @param int $id Order id.
 * @return void
 */
function printer_ticket( $id ) {
	$settings = Ordering\get_settings();
	$to       = isset( $settings['printer_email'] ) ? (string) $settings['printer_email'] : '';
	if ( ! is_email( $to ) ) {
		return;
	}
	$d    = order_data( $id );
	$rule = str_repeat( '-', 32 );
	$when = 'asap' === $d['when'] ? __( 'ASAP', 'dinekit' ) : $d['when'];

	$lines   = array();
	$lines[] = 'delivery' === $d['fulfilment'] ? '*** ' . __( 'DELIVERY', 'dinekit' ) . ' ***' : '*** ' . __( 'COLLECTION', 'dinekit' ) . ' ***';
	/* translators: %d: order number. */
	$lines[] = sprintf( __( 'ORDER #%d', 'dinekit' ), $d['number'] );
	$lines[] = __( 'Time:', 'dinekit' ) . ' ' . $when;
	$lines[] = $d['name'];
	if ( $d['phone'] ) {
		$lines[] = $d['phone'];
	}
	if ( 'delivery' === $d['fulfilment'] && $d['address'] ) {
		$lines[] = $d['address'];
	}
	$lines[] = $rule;
	foreach ( $d['items'] as $line ) {
		$lines[] = $line['qty'] . 'x ' . $line['title'] . ( ! empty( $line['priceLabel'] ) ? ' (' . $line['priceLabel'] . ')' : '' );
		$mods    = array();
		foreach ( (array) ( $line['chosen'] ?? array() ) as $c ) {
			$mods[] = $c['label'];
		}
		foreach ( (array) ( $line['removed'] ?? array() ) as $r ) {
			$mods[] = sprintf( /* translators: %s: removed ingredient. */ __( 'no %s', 'dinekit' ), $r );
		}
		if ( $mods ) {
			$lines[] = '   + ' . implode( ', ', $mods );
		}
	}
	$lines[] = $rule;
	if ( ! empty( $d['tax_added'] ) ) {
		$lines[] = __( 'Tax', 'dinekit' ) . ' ' . money( $d['tax_added'] );
	}
	$lines[] = __( 'TOTAL', 'dinekit' ) . ' ' . money( $d['total'] );
	if ( $d['notes'] ) {
		$lines[] = '';
		$lines[] = __( 'Notes:', 'dinekit' ) . ' ' . $d['notes'];
	}

	/* translators: %d: order number. */
	$subject = sprintf( __( 'Order #%d', 'dinekit' ), $d['number'] );
	$ok      = wp_mail( $to, $subject, implode( "\n", $lines ) ); // Plain text (default content type) for thermal devices.
	Ordering\log_email( $id, $to, 'printer', $ok );
}

/**
 * Resend the customer confirmation (admin "resend receipt"). Logs the result.
 *
 * @param int $id Order id.
 * @return bool True if sent.
 */
function resend_confirmation( $id ) {
	require_once DINEKIT_DIR . 'includes/emails.php';
	$d = order_data( $id );
	if ( ! is_email( $d['email'] ) ) {
		Ordering\log_email( $id, $d['email'], 'resend', false );
		return false;
	}
	$t  = \DineKit\Emails\template( Ordering\awaiting_acceptance( $id ) ? 'order_received' : 'order_confirmation', order_vars( $d ) );
	$ok = \DineKit\Emails\send( $d['email'], $t['subject'], order_inner( $d ), $t['intro'] );
	Ordering\log_email( $id, $d['email'], 'resend', $ok );
	return $ok;
}
