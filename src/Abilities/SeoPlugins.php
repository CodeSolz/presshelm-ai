<?php
/**
 * SEO fields of Rank Math, All in One SEO, SEOPress, The SEO Framework and Slim SEO (Yoast SEO has
 * its own class, Seo, which hands over to this one when Yoast is not active).
 *
 * - Every value goes where the active plugin itself keeps it; All in One SEO is saved through its
 *   own model, because it prints from its own table and not from post meta.
 * - Every write is journaled first and read back afterwards; a value that was not stored undoes the
 *   whole change.
 * - For a page visitors can open, the page's own HTML is then read and the result says, field by
 *   field, whether the new value is really there.
 *
 * @package PressHelm
 */

namespace PressHelm\Abilities;

use PressHelm\Recovery\HealthCheck;
use PressHelm\Recovery\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * SEO plugins other than Yoast.
 */
final class SeoPlugins {

	/** Fields these plugins have (the same names as for Yoast). */
	const FIELDS = array( 'title', 'description', 'canonical', 'og_title', 'og_description', 'og_image_id' );

	/** Journal kind for All in One SEO's own table. */
	const JOURNAL_AIOSEO = 'seo_aioseo';

	/** All in One SEO: our field → its field. */
	const AIOSEO = array(
		'title'          => 'title',
		'description'    => 'description',
		'canonical'      => 'canonical_url',
		'og_title'       => 'og_title',
		'og_description' => 'og_description',
		'og_image_id'    => 'og_image_custom_url',
	);

	/** Post meta All in One SEO writes next to its own table (for translation plugins). */
	const AIOSEO_META = array( '_aioseo_title', '_aioseo_description', '_aioseo_og_title', '_aioseo_og_description' );

	/**
	 * Where each plugin keeps its fields. `meta`: field → post meta key; `image_id`: the key that
	 * holds the image's id next to its address; `array`: all fields live in one meta array;
	 * `variables`: how the plugin writes placeholders (such values are filled in when printed).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function plugins() {
		return array(
			'rank-math' => array(
				'name'      => 'Rank Math',
				'active'    => defined( 'RANK_MATH_VERSION' ),
				'image_id'  => 'rank_math_facebook_image_id',
				'variables' => '/%[a-z_]+(\([^)]*\))?%/i',
				'meta'      => array(
					'title'          => 'rank_math_title',
					'description'    => 'rank_math_description',
					'canonical'      => 'rank_math_canonical_url',
					'og_title'       => 'rank_math_facebook_title',
					'og_description' => 'rank_math_facebook_description',
					'og_image_id'    => 'rank_math_facebook_image',
				),
			),
			'aioseo'    => array(
				'name'      => 'All in One SEO',
				'active'    => defined( 'AIOSEO_VERSION' ) && class_exists( '\AIOSEO\Plugin\Common\Models\Post' ),
				'variables' => '/#[a-z_]+/i',
			),
			'seopress'  => array(
				'name'      => 'SEOPress',
				'active'    => defined( 'SEOPRESS_VERSION' ),
				'image_id'  => '_seopress_social_fb_img_attachment_id',
				'variables' => '/%%[^%]+%%/',
				'meta'      => array(
					'title'          => '_seopress_titles_title',
					'description'    => '_seopress_titles_desc',
					'canonical'      => '_seopress_robots_canonical',
					'og_title'       => '_seopress_social_fb_title',
					'og_description' => '_seopress_social_fb_desc',
					'og_image_id'    => '_seopress_social_fb_img',
				),
			),
			'tsf'       => array(
				'name'      => 'The SEO Framework',
				'active'    => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
				'image_id'  => '_social_image_id',
				'variables' => '',
				'meta'      => array(
					'title'          => '_genesis_title',
					'description'    => '_genesis_description',
					'canonical'      => '_genesis_canonical_uri',
					'og_title'       => '_open_graph_title',
					'og_description' => '_open_graph_description',
					'og_image_id'    => '_social_image_url',
				),
			),
			'slim-seo'  => array(
				'name'      => 'Slim SEO',
				'active'    => defined( 'SLIM_SEO_VER' ),
				'variables' => '/\{\{.+?\}\}/',
				'array'     => 'slim_seo',
				'meta'      => array(
					'title'       => 'title',
					'description' => 'description',
					'canonical'   => 'canonical',
					'og_image_id' => 'facebook_image',
				),
			),
		);
	}

	/**
	 * The active plugin this class handles ('' if none; Yoast is not one of them).
	 *
	 * @return string
	 */
	public static function active() {
		foreach ( self::plugins() as $slug => $def ) {
			if ( $def['active'] ) {
				return $slug;
			}
		}
		return '';
	}

	/**
	 * Fields the plugin offers, and the rest with the reason.
	 *
	 * @param string $slug Plugin.
	 * @return array{0:string[],1:array<string,string>}
	 */
	private static function fields_of( $slug ) {
		$def  = self::plugins()[ $slug ];
		$have = 'aioseo' === $slug ? array_keys( self::AIOSEO ) : array_keys( $def['meta'] );
		$no   = array();
		foreach ( array_keys( Seo::FIELDS ) as $field ) {
			if ( ! in_array( $field, $have, true ) ) {
				$no[ $field ] = $def['name'] . ' has no such field for a single page that PressHelm can set.';
			}
		}
		return array( $have, $no );
	}

	/**
	 * All in One SEO's saved values for a post (its own column names).
	 *
	 * @param int $post_id Post id.
	 * @return array<string, string|null>
	 */
	private static function aioseo_row( $post_id ) {
		$row = \AIOSEO\Plugin\Common\Models\Post::getPost( (int) $post_id );
		$out = array();
		foreach ( array_merge( array_values( self::AIOSEO ), array( 'og_image_type' ) ) as $column ) {
			$value          = $row->{$column} ?? null;
			$out[ $column ] = is_scalar( $value ) ? (string) $value : null;
		}
		return $out;
	}

	/**
	 * Stored values, by our field names (og_image_id: the image's address).
	 *
	 * @param string $slug    Plugin.
	 * @param int    $post_id Post id.
	 * @return array<string, string>
	 */
	public static function stored( $slug, $post_id ) {
		$out = array();
		if ( 'aioseo' === $slug ) {
			$row = self::aioseo_row( $post_id );
			foreach ( self::AIOSEO as $field => $column ) {
				$out[ $field ] = (string) $row[ $column ];
			}
			return $out;
		}
		$def = self::plugins()[ $slug ];
		wp_cache_delete( $post_id, 'post_meta' );
		$all = empty( $def['array'] ) ? array() : (array) get_post_meta( $post_id, $def['array'], true );
		foreach ( $def['meta'] as $field => $key ) {
			$value         = empty( $def['array'] ) ? get_post_meta( $post_id, $key, true ) : ( $all[ $key ] ?? '' );
			$out[ $field ] = is_scalar( $value ) ? (string) $value : '';
		}
		return $out;
	}

	/**
	 * Fields, stored values and what the page prints.
	 *
	 * @param \WP_Post $post Post (the caller checked that the user may edit it).
	 * @return array
	 */
	public static function inspect( $post ) {
		$slug              = self::active();
		list( $have, $no ) = self::fields_of( $slug );
		$page              = self::page_output( $post );
		return array(
			'id'          => $post->ID,
			'seo_plugin'  => self::plugins()[ $slug ]['name'],
			'fields'      => $have,
			'unsupported' => $no,
			'stored'      => self::stored( $slug, $post->ID ),
			'output'      => $page['output'],
			'output_note' => $page['note'],
			'options'     => array(),
		);
	}

	/**
	 * Sets fields of one post: journaled, read back, then checked on the page itself.
	 *
	 * @param \WP_Post $post       Post (the caller checked that the user may edit it).
	 * @param array    $fields     Field → value ('' or 0 = back to the plugin's default).
	 * @param string   $command_id Run id.
	 * @return array|\WP_Error
	 */
	public static function update( $post, array $fields, $command_id ) {
		$slug = self::active();
		if ( 'aioseo' === $slug && Stage::original_of( $post->ID ) > 0 ) {
			// Its values live in its own table, which publishing a staged copy does not carry over.
			return new \WP_Error( 'presshelm_seo_staged', 'All in One SEO keeps its fields outside the page, so they cannot be prepared on a staged copy. Publish the staged copy first, then set the SEO fields on the page itself. Nothing was changed.' );
		}
		$def               = self::plugins()[ $slug ];
		list( $have, $no ) = self::fields_of( $slug );
		$writes            = array();
		$image             = null;
		foreach ( $fields as $field => $value ) {
			if ( ! in_array( $field, $have, true ) ) {
				return new \WP_Error( 'presshelm_seo_unsupported', $field . ': ' . ( $no[ $field ] ?? 'unknown field.' ) . ' Nothing was changed.' );
			}
			$v = Seo::validate( $field, $value, array() );
			if ( is_wp_error( $v ) ) {
				return $v;
			}
			if ( 'og_image_id' === $field ) {
				$image = $v;
				$v     = '' === $v ? '' : (string) wp_get_attachment_url( (int) $v );
			}
			$writes[ $field ] = $v;
		}
		if ( ! $writes ) {
			return new \WP_Error( 'presshelm_payload', 'Nothing to change' );
		}

		$journal = 'aioseo' === $slug ? self::write_aioseo( $post->ID, $writes, $command_id ) : self::write_meta( $def, $post->ID, $writes, $image, $command_id );
		if ( is_wp_error( $journal ) ) {
			return $journal;
		}

		// Read back: a value the site did not keep undoes the whole change.
		$now     = self::stored( $slug, $post->ID );
		$missing = array();
		foreach ( $writes as $field => $want ) {
			if ( self::normal( $want ) !== self::normal( $now[ $field ] ) ) {
				$missing[] = $field;
			}
		}
		if ( $missing ) {
			Journal::restore( $journal );
			return new \WP_Error( 'presshelm_not_stored', $def['name'] . ' did not keep: ' . implode( ', ', $missing ) . '. The change was undone; the previous values are back.' );
		}

		$page = self::page_output( $post );
		return array(
			'id'          => $post->ID,
			'seo_plugin'  => $def['name'],
			'changed'     => array_keys( $writes ),
			'verified'    => 'each value was read back after saving',
			'on_page'     => self::compare( $writes, $page['output'], (string) $def['variables'] ),
			'output_note' => $page['note'],
			'journal_id'  => $journal,
		);
	}

	/**
	 * Saves to post meta.
	 *
	 * @param array       $def        Plugin definition.
	 * @param int         $post_id    Post id.
	 * @param array       $writes     Field → value.
	 * @param string|null $image      Image id, '' to clear, null when the image is not changed.
	 * @param string      $command_id Run id.
	 * @return int Journal id.
	 */
	private static function write_meta( array $def, $post_id, array $writes, $image, $command_id ) {
		$meta = array();
		if ( ! empty( $def['array'] ) ) {
			$all = array_filter( (array) get_post_meta( $post_id, $def['array'], true ) );
			foreach ( $writes as $field => $value ) {
				$all[ $def['meta'][ $field ] ] = $value;
			}
			$all                   = array_filter( $all );
			$meta[ $def['array'] ] = $all ? $all : '';
		} else {
			foreach ( $writes as $field => $value ) {
				$meta[ $def['meta'][ $field ] ] = $value;
			}
			if ( null !== $image && ! empty( $def['image_id'] ) ) {
				$meta[ $def['image_id'] ] = $image;
			}
		}
		$before = array();
		foreach ( array_keys( $meta ) as $key ) {
			$before[ $key ] = array(
				'exists' => metadata_exists( 'post', $post_id, $key ),
				'value'  => get_post_meta( $post_id, $key, true ),
			);
		}
		$journal = Journal::record( $command_id, 'post_meta', (string) $post_id, $before );
		foreach ( $meta as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
		return $journal;
	}

	/**
	 * Saves through All in One SEO's own model.
	 *
	 * @param int    $post_id    Post id.
	 * @param array  $writes     Field → value.
	 * @param string $command_id Run id.
	 * @return int|\WP_Error Journal id.
	 */
	private static function write_aioseo( $post_id, array $writes, $command_id ) {
		$data = array();
		foreach ( $writes as $field => $value ) {
			$data[ self::AIOSEO[ $field ] ] = '' === $value ? null : $value;
		}
		if ( array_key_exists( 'og_image_custom_url', $data ) ) {
			$data['og_image_type'] = null === $data['og_image_custom_url'] ? 'default' : 'custom_image';
		}
		$before            = array_intersect_key( self::aioseo_row( $post_id ), $data );
		$before['no_meta'] = array_values(
			array_filter(
				self::AIOSEO_META,
				static function ( $key ) use ( $post_id ) {
					return ! metadata_exists( 'post', $post_id, $key );
				}
			)
		);
		$journal           = Journal::record( $command_id, self::JOURNAL_AIOSEO, (string) $post_id, $before );
		$error             = \AIOSEO\Plugin\Common\Models\Post::savePost( $post_id, $data );
		if ( is_string( $error ) && '' !== $error ) {
			Journal::restore( $journal );
			return new \WP_Error( 'presshelm_write_failed', 'All in One SEO could not save the change. The previous values are back.' );
		}
		return $journal;
	}

	/**
	 * Undo for All in One SEO's table.
	 *
	 * @param int   $post_id Post id.
	 * @param array $before  Saved columns.
	 * @return true|\WP_Error
	 */
	public static function restore_aioseo( $post_id, array $before ) {
		if ( ! class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
			return new \WP_Error( 'presshelm_no_seo_plugin', __( 'All in One SEO is not active, so its fields cannot be put back. Activate it and try again.', 'presshelm-ai' ) );
		}
		$no_meta = array_intersect( self::AIOSEO_META, (array) ( $before['no_meta'] ?? array() ) );
		$before  = array_intersect_key( $before, array_flip( array_merge( array_values( self::AIOSEO ), array( 'og_image_type' ) ) ) );
		\AIOSEO\Plugin\Common\Models\Post::savePost( (int) $post_id, $before );
		foreach ( $no_meta as $key ) {
			delete_post_meta( (int) $post_id, $key ); // It was not there before the change.
		}
		return true;
	}

	// ------------------------------------------------------------------ the page itself

	/**
	 * SEO tags in the page's HTML, as a visitor gets it.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{output:array<string,string>|null,note:string}
	 */
	private static function page_output( $post ) {
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || ! is_post_type_viewable( $post->post_type ) ) {
			return array(
				'output' => null,
				'note'   => 'Not published, so there is no public page to check yet. The stored values are used when it is published.',
			);
		}
		if ( '' !== HealthCheck::visitor_gate() ) {
			return array(
				'output' => null,
				'note'   => 'Visitors get a coming-soon or maintenance page, so the page itself could not be checked.',
			);
		}
		// A fresh copy, not one from a page cache.
		$res = HealthCheck::fetch( add_query_arg( 'presshelm_check', (string) time(), (string) get_permalink( $post ) ) );
		if ( empty( $res['ok'] ) || empty( $res['body'] ) ) {
			return array(
				'output' => null,
				'note'   => 'The page could not be opened from the server, so only the stored values were checked.',
			);
		}
		return array(
			'output' => self::parse_head( (string) $res['body'] ),
			'note'   => 'Read from the page itself. Visitors may see the old values until a page cache is cleared.',
		);
	}

	/**
	 * Title, description, canonical and Open Graph values in HTML.
	 *
	 * @param string $html Page.
	 * @return array<string, string>
	 */
	public static function parse_head( $html ) {
		$end  = stripos( $html, '</head>' );
		$head = false === $end ? $html : substr( $html, 0, $end );
		$head = (string) preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1>#is', '', $head );
		$out  = array();
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $head, $m ) ) {
			$out['title'] = self::normal( $m[1] );
		}
		$names = array(
			'description'    => 'description',
			'og:title'       => 'og_title',
			'og:description' => 'og_description',
			'og:image'       => 'og_image_id',
		);
		preg_match_all( '#<(meta|link)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#i', $head, $tags, PREG_SET_ORDER );
		foreach ( $tags as $tag ) {
			$attr = array();
			preg_match_all( '#([a-z:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag[2], $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $p ) {
				$attr[ strtolower( $p[1] ) ] = isset( $p[3] ) ? $p[3] : $p[2];
			}
			if ( 'link' === strtolower( $tag[1] ) ) {
				if ( 'canonical' === strtolower( $attr['rel'] ?? '' ) && ! isset( $out['canonical'] ) ) {
					$out['canonical'] = self::normal( $attr['href'] ?? '' );
				}
				continue;
			}
			$name = strtolower( $attr['name'] ?? ( $attr['property'] ?? '' ) );
			if ( isset( $names[ $name ] ) && ! isset( $out[ $names[ $name ] ] ) ) {
				$out[ $names[ $name ] ] = self::normal( $attr['content'] ?? '' );
			}
		}
		return $out;
	}

	/**
	 * Field by field: is the new value on the page?
	 *
	 * @param array      $writes    Field → value written.
	 * @param array|null $output    What the page prints (null: not checked).
	 * @param string     $variables Pattern of the plugin's placeholders ('' = none).
	 * @return array<string, string>
	 */
	public static function compare( array $writes, $output, $variables ) {
		$out = array();
		foreach ( $writes as $field => $want ) {
			if ( null === $output ) {
				$out[ $field ] = 'not checked';
			} elseif ( '' === $want ) {
				$out[ $field ] = 'back to the plugin\'s default';
			} elseif ( '' !== $variables && preg_match( $variables, $want ) && ! in_array( $field, array( 'canonical', 'og_image_id' ), true ) ) {
				$out[ $field ] = 'has placeholders; the page shows: ' . ( $output[ $field ] ?? '(nothing)' );
			} else {
				$want = self::normal( $want );
				$got  = (string) ( $output[ $field ] ?? '' );
				// Some plugins add the site name to the title.
				$hit           = 'title' === $field ? false !== strpos( $got, $want ) : $got === $want;
				$out[ $field ] = $hit ? 'confirmed on the page' : 'NOT on the page yet; it shows: ' . ( '' === $got ? '(nothing)' : $got );
			}
		}
		return $out;
	}

	/**
	 * Comparable text: entities decoded, straight quotes and dashes, single spaces.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normal( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = strtr(
			$text,
			array(
				"\u{2018}" => "'",
				"\u{2019}" => "'",
				"\u{201C}" => '"',
				"\u{201D}" => '"',
				"\u{2013}" => '-',
				"\u{2014}" => '-',
				"\u{00A0}" => ' ',
			)
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
