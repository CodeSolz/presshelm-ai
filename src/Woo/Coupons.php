<?php
/**
 * WooCommerce coupons: list, create or change, and trash. Saved through WooCommerce's own coupon
 * object, journaled, and read back. A new coupon always needs an end date or a usage limit, so a
 * forgotten discount cannot run for ever without the owner having asked for it.
 *
 * @package PressHelm
 */

namespace PressHelm\Woo;

use PressHelm\Recovery\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Coupons.
 */
final class Coupons {

	const PER_PAGE = 50;

	/** Journal kinds. */
	const JOURNAL         = 'woo_coupon';
	const JOURNAL_CREATED = 'woo_coupon_created';

	const TYPES = array( 'percent', 'fixed_cart', 'fixed_product' );

	/** Field → WooCommerce property. */
	const FIELDS = array(
		'code'                 => 'code',
		'type'                 => 'discount_type',
		'amount'               => 'amount',
		'description'          => 'description',
		'expires'              => 'date_expires',
		'free_shipping'        => 'free_shipping',
		'individual_use'       => 'individual_use',
		'exclude_sale_items'   => 'exclude_sale_items',
		'minimum_amount'       => 'minimum_amount',
		'maximum_amount'       => 'maximum_amount',
		'usage_limit'          => 'usage_limit',
		'usage_limit_per_user' => 'usage_limit_per_user',
		'product_ids'          => 'product_ids',
		'category_ids'         => 'product_categories',
	);

	/**
	 * Ability definitions (only with WooCommerce).
	 *
	 * @return array
	 */
	public static function definitions() {
		if ( ! \PressHelm\Abilities\Woo::active() || ! class_exists( 'WC_Coupon' ) ) {
			return array();
		}
		$id     = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$money  = array(
			'type'    => 'string',
			'pattern' => '^([0-9]{1,9}(\.[0-9]{1,4})?)?$',
		);
		$ids    = array(
			'type'     => 'array',
			'maxItems' => 100,
			'items'    => $id,
		);
		$flag   = array( 'type' => 'boolean' );
		$limit  = array(
			'type'    => 'integer',
			'minimum' => 0,
			'maximum' => 1000000,
		);
		$fields = array(
			'id'                   => $id,
			'code'                 => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 60,
			),
			'type'                 => array(
				'type' => 'string',
				'enum' => self::TYPES,
			),
			'amount'               => $money,
			'description'          => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'expires'              => array(
				'type'    => 'string',
				'pattern' => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
			),
			'free_shipping'        => $flag,
			'individual_use'       => $flag,
			'exclude_sale_items'   => $flag,
			'minimum_amount'       => $money,
			'maximum_amount'       => $money,
			'usage_limit'          => $limit,
			'usage_limit_per_user' => $limit,
			'product_ids'          => $ids,
			'category_ids'         => $ids,
			'no_limits'            => $flag,
		);
		return array(
			'woo.coupons.list' => array(
				'risk'        => 'READ',
				'cap'         => 'edit_shop_coupons',
				'mutates'     => false,
				'run'         => array( self::class, 'all' ),
				'label'       => 'List coupons',
				'description' => 'Coupons with discount, end date, limits and how often each was used (50 per page). Filter by text in the code.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'search' => array(
							'type'      => 'string',
							'maxLength' => 60,
						),
						'page'   => $id,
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
			'woo.coupon.save'  => array(
				'risk'        => 'MEDIUM',
				'cap'         => 'edit_shop_coupons',
				'mutates'     => true,
				'run'         => array( self::class, 'save' ),
				'label'       => 'Create or change a coupon',
				'description' => 'Creates a coupon, or changes the given fields of one (id). Undo removes a new coupon or puts the old values back.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => $fields,
					'additionalProperties' => false,
					'minProperties'        => 2,
				),
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				),
				'undo'        => 'journal.restore',
			),
			'woo.coupon.trash' => array(
				'risk'        => 'MEDIUM',
				'cap'         => 'delete_shop_coupons',
				'mutates'     => true,
				'run'         => array( self::class, 'trash' ),
				'label'       => 'Stop a coupon',
				'description' => 'Moves a coupon to the trash, so customers can no longer use it. Undo puts it back.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => $id ),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
				'undo'        => 'journal.restore',
			),
		);
	}

	/**
	 * A coupon by id, or an error.
	 *
	 * @param int $id Coupon id.
	 * @return \WC_Coupon|\WP_Error
	 */
	private static function find( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || 'shop_coupon' !== $post->post_type || 'trash' === $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'presshelm_not_found', 'No coupon with that id' );
		}
		return new \WC_Coupon( $post->ID );
	}

	/**
	 * Field values of a coupon, in the shape `save` takes.
	 *
	 * @param \WC_Coupon $c Coupon.
	 * @return array
	 */
	private static function values( $c ) {
		$ends = $c->get_date_expires( 'edit' );
		return array(
			'code'                 => (string) $c->get_code( 'edit' ),
			'type'                 => (string) $c->get_discount_type( 'edit' ),
			'amount'               => (string) $c->get_amount( 'edit' ),
			'description'          => (string) $c->get_description( 'edit' ),
			'expires'              => $ends ? $ends->date( 'Y-m-d' ) : '',
			'free_shipping'        => (bool) $c->get_free_shipping( 'edit' ),
			'individual_use'       => (bool) $c->get_individual_use( 'edit' ),
			'exclude_sale_items'   => (bool) $c->get_exclude_sale_items( 'edit' ),
			'minimum_amount'       => (string) $c->get_minimum_amount( 'edit' ),
			'maximum_amount'       => (string) $c->get_maximum_amount( 'edit' ),
			'usage_limit'          => (int) $c->get_usage_limit( 'edit' ),
			'usage_limit_per_user' => (int) $c->get_usage_limit_per_user( 'edit' ),
			'product_ids'          => array_map( 'intval', (array) $c->get_product_ids( 'edit' ) ),
			'category_ids'         => array_map( 'intval', (array) $c->get_product_categories( 'edit' ) ),
		);
	}

	/**
	 * What the AI sees.
	 *
	 * @param \WC_Coupon $c Coupon.
	 * @return array
	 */
	private static function out( $c ) {
		$ends = $c->get_date_expires( 'edit' );
		return array_merge(
			array(
				'id'         => (int) $c->get_id(),
				'status'     => (string) get_post_status( $c->get_id() ),
				'times_used' => (int) $c->get_usage_count( 'edit' ),
				'expired'    => $ends ? $ends->getTimestamp() < time() : false,
			),
			self::values( $c )
		);
	}

	/**
	 * Coupons, newest first.
	 *
	 * @param array $p {search?, page?}.
	 * @return array
	 */
	public static function all( array $p ) {
		$q = new \WP_Query(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => self::PER_PAGE,
				'paged'          => max( 1, (int) ( $p['page'] ?? 1 ) ),
				's'              => (string) ( $p['search'] ?? '' ),
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		return array(
			'coupons'  => array_map(
				static function ( $id ) {
					return self::out( new \WC_Coupon( (int) $id ) );
				},
				$q->posts
			),
			'total'    => (int) $q->found_posts,
			'pages'    => (int) $q->max_num_pages,
			'currency' => get_woocommerce_currency(),
			'enabled'  => wc_coupons_enabled(),
		);
	}

	/**
	 * Checks the given values ('' when fine).
	 *
	 * @param array $v   Full set of values after the change.
	 * @param bool  $is_new New coupon.
	 * @param array $p   Input.
	 * @return string
	 */
	public static function problem( array $v, $is_new, array $p ) {
		if ( '' === trim( (string) $v['code'] ) ) {
			return 'A coupon needs a code.';
		}
		if ( (float) $v['amount'] <= 0 && empty( $v['free_shipping'] ) ) {
			return 'Give an amount above 0, or turn on free_shipping.';
		}
		if ( 'percent' === $v['type'] && (float) $v['amount'] > 100 ) {
			return 'A percentage discount cannot be more than 100.';
		}
		if ( '' !== $v['minimum_amount'] && '' !== $v['maximum_amount'] && (float) $v['maximum_amount'] > 0 && (float) $v['minimum_amount'] > (float) $v['maximum_amount'] ) {
			return 'The minimum spend is higher than the maximum spend.';
		}
		if ( '' !== $v['expires'] ) {
			list( $y, $m, $d ) = array_map( 'intval', explode( '-', $v['expires'] ) );
			if ( ! checkdate( $m, $d, $y ) ) {
				return 'expires is not a real date (use YYYY-MM-DD).';
			}
		}
		if ( $is_new && '' === $v['expires'] && ! $v['usage_limit'] && empty( $p['no_limits'] ) ) {
			return 'This coupon would never end and could be used any number of times. Ask the owner for an end date (expires) or a usage_limit, or set no_limits to true if they really want neither.';
		}
		return '';
	}

	/**
	 * Creates or changes a coupon.
	 *
	 * @param array  $p          Input.
	 * @param string $command_id Run id.
	 * @return array|\WP_Error
	 */
	public static function save( array $p, $command_id ) {
		$new = empty( $p['id'] );
		$c   = $new ? new \WC_Coupon() : self::find( (int) $p['id'] );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$before = self::values( $c );
		$change = array_intersect_key( $p, self::FIELDS );
		if ( isset( $change['code'] ) ) {
			$change['code'] = wc_format_coupon_code( $change['code'] );
		}
		if ( isset( $change['description'] ) ) {
			$change['description'] = sanitize_text_field( $change['description'] );
		}
		if ( $new && ! isset( $change['type'] ) ) {
			$change['type'] = 'percent';
		}
		$after   = array_merge( $before, $change );
		$problem = self::problem( $after, $new, $p );
		if ( '' !== $problem ) {
			return new \WP_Error( 'presshelm_payload', $problem );
		}
		$other = wc_get_coupon_id_by_code( $after['code'], (int) $c->get_id() );
		if ( $other ) {
			return new \WP_Error( 'presshelm_coupon_exists', 'There is already a coupon with that code (id ' . (int) $other . '). Change that one, or choose another code.' );
		}

		$journal = $new ? 0 : Journal::record( $command_id, self::JOURNAL, (string) $c->get_id(), $before );
		self::apply( $c, $change );
		$id = (int) $c->save();
		if ( $id <= 0 ) {
			return new \WP_Error( 'presshelm_write_failed', 'WooCommerce could not save the coupon' );
		}
		if ( $new ) {
			$journal = Journal::record( $command_id, self::JOURNAL_CREATED, (string) $id, array( 'code' => $after['code'] ) );
		}

		// Read back what WooCommerce really stored.
		clean_post_cache( $id );
		$now     = self::values( new \WC_Coupon( $id ) );
		$missing = array();
		foreach ( $change as $field => $want ) {
			if ( ! self::same( $field, $want, $now[ $field ] ) ) {
				$missing[] = $field;
			}
		}
		if ( $missing ) {
			Journal::restore( $journal );
			return new \WP_Error( 'presshelm_not_stored', 'WooCommerce did not store: ' . implode( ', ', $missing ) . '. The change was undone.' );
		}
		return array_filter(
			array(
				'created'    => $new,
				'coupon'     => self::out( new \WC_Coupon( $id ) ),
				'changed'    => array_keys( $change ),
				'verified'   => 'each value was read back after saving',
				'warning'    => wc_coupons_enabled() ? '' : 'Coupons are switched off in WooCommerce (Settings → General), so customers cannot enter this code yet.',
				'journal_id' => $journal,
			),
			static function ( $v ) {
				return '' !== $v;
			}
		);
	}

	/**
	 * Whether a stored value is the one written.
	 *
	 * @param string $field Field.
	 * @param mixed  $want  Written.
	 * @param mixed  $now   Stored.
	 * @return bool
	 */
	public static function same( $field, $want, $now ) {
		if ( in_array( $field, array( 'amount', 'minimum_amount', 'maximum_amount' ), true ) ) {
			return abs( (float) $want - (float) $now ) < 0.00001;
		}
		if ( is_array( $want ) ) {
			$want = array_map( 'intval', $want );
			$now  = array_map( 'intval', (array) $now );
			sort( $want );
			sort( $now );
			return $want === $now;
		}
		return $want === $now;
	}

	/**
	 * Sets values on a coupon object.
	 *
	 * @param \WC_Coupon $c      Coupon.
	 * @param array      $values Field → value.
	 */
	private static function apply( $c, array $values ) {
		$props = array();
		foreach ( $values as $field => $value ) {
			if ( isset( self::FIELDS[ $field ] ) ) {
				$props[ self::FIELDS[ $field ] ] = 'expires' === $field && '' === $value ? null : $value;
			}
		}
		$c->set_props( $props );
	}

	/**
	 * Moves a coupon to the trash.
	 *
	 * @param array  $p          {id}.
	 * @param string $command_id Run id.
	 * @return array|\WP_Error
	 */
	public static function trash( array $p, $command_id ) {
		$c = self::find( (int) $p['id'] );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$id = (int) $c->get_id();
		if ( ! current_user_can( 'delete_post', $id ) ) {
			return new \WP_Error( 'presshelm_not_found', 'No coupon with that id' );
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return new \WP_Error( 'presshelm_no_trash', 'This site has the trash switched off, so the coupon would be deleted for good. Set an end date in the past instead.' );
		}
		$journal = Journal::record( $command_id, self::JOURNAL, (string) $id, array( 'trashed_from' => (string) get_post_status( $id ) ) );
		if ( ! wp_trash_post( $id ) ) {
			return new \WP_Error( 'presshelm_write_failed', 'The coupon could not be moved to the trash' );
		}
		self::forget( (string) $c->get_code() );
		return array(
			'id'         => $id,
			'code'       => (string) $c->get_code(),
			'trashed'    => true,
			'journal_id' => $journal,
		);
	}

	/**
	 * Clears WooCommerce's code → id lookup, so the checkout notices the change at once.
	 *
	 * @param string $code Code.
	 */
	private static function forget( $code ) {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'coupons' );
		}
		wp_cache_delete( 'coupon_id_from_code_' . $code, 'coupons' );
	}

	/**
	 * Undo.
	 *
	 * @param string $kind   Journal kind.
	 * @param int    $id     Coupon id.
	 * @param array  $before Saved state.
	 * @return true|\WP_Error
	 */
	public static function restore( $kind, $id, array $before ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new \WP_Error( 'presshelm_no_woo', __( 'WooCommerce is not active, so the coupon cannot be put back.', 'presshelm-ai' ) );
		}
		$post = get_post( (int) $id );
		if ( ! $post || 'shop_coupon' !== $post->post_type ) {
			return new \WP_Error( 'presshelm_not_found', __( 'The coupon no longer exists.', 'presshelm-ai' ) );
		}
		if ( self::JOURNAL_CREATED === $kind ) {
			if ( 'trash' !== $post->post_status ) {
				wp_trash_post( $post->ID );
			}
			self::forget( (string) $post->post_title );
			return true;
		}
		if ( isset( $before['trashed_from'] ) ) {
			if ( 'trash' === $post->post_status ) {
				wp_untrash_post( $post->ID );
				wp_update_post(
					array(
						'ID'          => $post->ID,
						'post_status' => (string) $before['trashed_from'],
					)
				);
			}
			self::forget( (string) $post->post_title );
			return true;
		}
		$c = new \WC_Coupon( $post->ID );
		self::apply( $c, $before );
		$c->save();
		return true;
	}
}
