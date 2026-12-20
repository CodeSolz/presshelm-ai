<?php
/**
 * WooCommerce sales report: the numbers of WooCommerce's own Analytics screen for a period, the
 * period before it, the best sellers and what is out of stock. Read only; no customer data.
 *
 * @package PressHelm
 */

namespace PressHelm\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Sales report.
 */
final class Reports {

	const MAX_DAYS = 366;

	/** Totals shown, in this order. */
	const TOTALS = array( 'orders_count', 'num_items_sold', 'gross_sales', 'refunds', 'coupons', 'net_revenue', 'taxes', 'shipping', 'total_sales' );

	/**
	 * Ability definitions (only with WooCommerce).
	 *
	 * @return array
	 */
	public static function definitions() {
		if ( ! \PressHelm\Abilities\Woo::active() ) {
			return array();
		}
		$date = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);
		return array(
			'woo.report.sales' => array(
				'risk'        => 'READ',
				'cap'         => 'view_woocommerce_reports',
				'mutates'     => false,
				'run'         => array( self::class, 'sales' ),
				'label'       => 'Sales report',
				'description' => 'Orders, sales, refunds and average order for a period (default: the last 30 days) compared with the period before it, best sellers and products out of stock. The numbers of WooCommerce Analytics; no customer data.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'from' => $date,
						'to'   => $date,
					),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'undo'        => null,
			),
		);
	}

	/**
	 * The period asked for and the one of the same length before it.
	 *
	 * @param string $from  First day ('' = 29 days before the last one).
	 * @param string $to    Last day ('' = today).
	 * @param string $today Today on this site (Y-m-d).
	 * @return array{from:string,to:string,days:int,previous_from:string,previous_to:string}|string Error text.
	 */
	public static function period( $from, $to, $today ) {
		$parse = static function ( $day ) {
			$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, new \DateTimeZone( 'UTC' ) );
			return $d && $d->format( 'Y-m-d' ) === $day ? $d : null;
		};
		$end   = $parse( '' === $to ? $today : $to );
		if ( ! $end ) {
			return 'to is not a real date (use YYYY-MM-DD).';
		}
		$start = '' === $from ? $end->modify( '-29 days' ) : $parse( $from );
		if ( ! $start ) {
			return 'from is not a real date (use YYYY-MM-DD).';
		}
		if ( $start > $end ) {
			return 'from is after to.';
		}
		$days = (int) $start->diff( $end )->days + 1;
		if ( $days > self::MAX_DAYS ) {
			return 'The period can be at most ' . self::MAX_DAYS . ' days.';
		}
		return array(
			'from'          => $start->format( 'Y-m-d' ),
			'to'            => $end->format( 'Y-m-d' ),
			'days'          => $days,
			'previous_from' => $start->modify( '-' . $days . ' days' )->format( 'Y-m-d' ),
			'previous_to'   => $start->modify( '-1 day' )->format( 'Y-m-d' ),
		);
	}

	/**
	 * Percentage change (null when there is nothing to compare with).
	 *
	 * @param float $now    Now.
	 * @param float $before Before.
	 * @return float|null
	 */
	public static function change( $now, $before ) {
		return abs( (float) $before ) < 0.00001 ? null : round( ( (float) $now - (float) $before ) / abs( (float) $before ) * 100, 1 );
	}

	/**
	 * One WooCommerce Analytics report.
	 *
	 * @param string $route  Report route (fixed by the callers below).
	 * @param array  $params Query.
	 * @return array|\WP_Error
	 */
	private static function report( $route, array $params ) {
		$req = new \WP_REST_Request( 'GET', '/wc-analytics/' . $route );
		$req->set_query_params( $params );
		$res = rest_do_request( $req );
		if ( $res->is_error() ) {
			return $res->as_error();
		}
		return (array) json_decode( (string) wp_json_encode( $res->get_data() ), true );
	}

	/**
	 * Totals of one period.
	 *
	 * @param string $from First day.
	 * @param string $to   Last day.
	 * @return array|\WP_Error
	 */
	private static function totals( $from, $to ) {
		$r = self::report(
			'reports/revenue/stats',
			array(
				'after'    => $from . 'T00:00:00',
				'before'   => $to . 'T23:59:59',
				'interval' => 'year',
				'per_page' => 1,
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$t   = (array) ( $r['totals'] ?? array() );
		$out = array();
		foreach ( self::TOTALS as $key ) {
			$v           = $t[ $key ] ?? 0;
			$out[ $key ] = in_array( $key, array( 'orders_count', 'num_items_sold' ), true ) ? (int) $v : round( (float) $v, wc_get_price_decimals() );
		}
		$out['average_order'] = $out['orders_count'] ? round( $out['net_revenue'] / $out['orders_count'], wc_get_price_decimals() ) : 0;
		return $out;
	}

	/**
	 * The report.
	 *
	 * @param array $p {from?, to?}.
	 * @return array|\WP_Error
	 */
	public static function sales( array $p ) {
		if ( 'no' === get_option( 'woocommerce_analytics_enabled', 'yes' ) ) {
			return new \WP_Error( 'presshelm_analytics_off', 'WooCommerce Analytics is switched off on this site (WooCommerce → Settings → Advanced → Features), so there are no sales numbers to read. Orders can still be listed with woo_orders_list.' );
		}
		$period = self::period( (string) ( $p['from'] ?? '' ), (string) ( $p['to'] ?? '' ), wp_date( 'Y-m-d' ) );
		if ( is_string( $period ) ) {
			return new \WP_Error( 'presshelm_payload', $period );
		}
		$now = self::totals( $period['from'], $period['to'] );
		if ( is_wp_error( $now ) ) {
			return new \WP_Error( 'presshelm_report_failed', 'WooCommerce could not make the report: ' . $now->get_error_message() );
		}
		$before = self::totals( $period['previous_from'], $period['previous_to'] );
		$change = array();
		if ( ! is_wp_error( $before ) ) {
			foreach ( array( 'orders_count', 'net_revenue', 'total_sales', 'average_order' ) as $key ) {
				$change[ $key ] = self::change( $now[ $key ], $before[ $key ] );
			}
		}

		$best = self::report(
			'reports/products',
			array(
				'after'         => $period['from'] . 'T00:00:00',
				'before'        => $period['to'] . 'T23:59:59',
				'orderby'       => 'items_sold',
				'order'         => 'desc',
				'per_page'      => 10,
				'extended_info' => true,
			)
		);
		$top  = array();
		foreach ( is_wp_error( $best ) ? array() : $best as $row ) {
			$top[] = array(
				'id'          => (int) ( $row['product_id'] ?? 0 ),
				'name'        => wp_strip_all_tags( (string) ( $row['extended_info']['name'] ?? '' ) ),
				'items_sold'  => (int) ( $row['items_sold'] ?? 0 ),
				'net_revenue' => round( (float) ( $row['net_revenue'] ?? 0 ), wc_get_price_decimals() ),
			);
		}

		$out_of_stock = wc_get_products(
			array(
				'status'       => 'publish',
				'stock_status' => 'outofstock',
				'limit'        => 10,
				'paginate'     => true,
			)
		);
		return array(
			'period'          => $period,
			'currency'        => get_woocommerce_currency(),
			'totals'          => $now,
			'previous_totals' => is_wp_error( $before ) ? null : $before,
			'change_percent'  => $change,
			'best_sellers'    => $top,
			'out_of_stock'    => array(
				'total'    => (int) $out_of_stock->total,
				'products' => array_map(
					static function ( $product ) {
						return array(
							'id'   => $product->get_id(),
							'name' => $product->get_name(),
						);
					},
					$out_of_stock->products
				),
			),
			'note'            => 'The same numbers as WooCommerce → Analytics. WooCommerce adds new orders to them in the background, so the last few minutes may be missing.',
		);
	}
}
