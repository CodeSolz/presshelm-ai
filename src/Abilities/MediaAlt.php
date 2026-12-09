<?php
/**
 * Alt text of media library images, several at once (the Website Doctor's fix for images without
 * alt text). One journal entry holds every old value, so one undo puts them all back. Each value is
 * read back after saving: an image whose alt text WordPress did not store is reported, never counted
 * as changed.
 *
 * @package PressHelm
 */

namespace PressHelm\Abilities;

use PressHelm\Recovery\Journal;

defined( 'ABSPATH' ) || exit;

/**
 * Image alt text.
 */
final class MediaAlt {

	/** Meta key WordPress keeps alt text in. */
	const KEY = '_wp_attachment_image_alt';

	/** Images per call. */
	const MAX = 50;

	/** Ability definitions. */
	public static function definitions() {
		return array(
			'media.alt_update' => array(
				'risk'        => 'MEDIUM',
				'cap'         => 'upload_files',
				'mutates'     => true,
				'run'         => array( self::class, 'update' ),
				'label'       => 'Set the alt text of images',
				'description' => 'Sets the alt text of up to 50 images in the media library (empty text clears it). Every value is read back after saving; images that could not be changed are listed. One undo puts every old value back.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'items' => array(
							'type'     => 'array',
							'minItems' => 1,
							'maxItems' => self::MAX,
							'items'    => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'  => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
									'alt' => array(
										'type'      => 'string',
										'maxLength' => 500,
									),
								),
								'required'             => array( 'id', 'alt' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
				'undo'        => 'journal.restore',
			),
		);
	}

	/**
	 * Sets alt texts.
	 *
	 * @param array  $p          {items: [{id, alt}]}.
	 * @param string $command_id Run id.
	 * @return array|\WP_Error
	 */
	public static function update( array $p, $command_id ) {
		$plan    = array();
		$refused = array();
		foreach ( array_slice( (array) ( $p['items'] ?? array() ), 0, self::MAX ) as $it ) {
			$id   = (int) ( $it['id'] ?? 0 );
			$post = get_post( $id );
			if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $id ) ) {
				$refused[] = array(
					'id'  => $id,
					'why' => 'not an image in the media library',
				);
				continue;
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				$refused[] = array(
					'id'  => $id,
					'why' => 'not allowed to edit this image',
				);
				continue;
			}
			$alt = self::clean( (string) ( $it['alt'] ?? '' ) );
			if ( Generic::has_code( $alt ) ) {
				$refused[] = array(
					'id'  => $id,
					'why' => 'alt text must be plain text',
				);
				continue;
			}
			$plan[ $id ] = $alt;
		}
		if ( ! $plan ) {
			return new \WP_Error( 'presshelm_payload', 'None of the images can be changed.', array( 'refused' => $refused ) );
		}
		$before = array();
		foreach ( array_keys( $plan ) as $id ) {
			$before[ $id ] = array(
				'exists' => metadata_exists( 'post', $id, self::KEY ),
				'value'  => (string) get_post_meta( $id, self::KEY, true ),
			);
		}
		$journal   = Journal::record( $command_id, 'alt_text', 'bulk', array( 'items' => $before ) );
		$changed   = array();
		$unchanged = array();
		$failed    = array();
		foreach ( $plan as $id => $alt ) {
			if ( $before[ $id ]['value'] === $alt && ( $before[ $id ]['exists'] || '' === $alt ) ) {
				$unchanged[] = $id;
				continue;
			}
			if ( '' === $alt ) {
				delete_post_meta( $id, self::KEY );
			} else {
				update_post_meta( $id, self::KEY, wp_slash( $alt ) );
			}
			wp_cache_delete( $id, 'post_meta' );
			$stored = (string) get_post_meta( $id, self::KEY, true );
			if ( $stored === $alt ) {
				$changed[] = array(
					'id'  => $id,
					'alt' => $alt,
				);
			} else {
				$failed[] = array(
					'id'     => $id,
					'why'    => 'WordPress did not store the new alt text (a plugin may block it)',
					'stored' => $stored,
				);
			}
		}
		if ( ! $changed && $failed ) {
			Journal::restore( $journal );
			return new \WP_Error( 'presshelm_not_stored', 'WordPress did not store any of the new alt texts; nothing was changed.', array( 'failed' => $failed ) );
		}
		return array_filter(
			array(
				'changed'    => $changed,
				'unchanged'  => $unchanged,
				'failed'     => $failed,
				'refused'    => $refused,
				'verified'   => 'each alt text was read back after saving',
				'journal_id' => $journal,
			),
			static function ( $v ) {
				return array() !== $v;
			}
		);
	}

	/**
	 * Puts old alt texts back (journal kind `alt_text`).
	 *
	 * @param array $before {items: {id: {exists, value}}}.
	 */
	public static function restore( array $before ) {
		foreach ( (array) ( $before['items'] ?? array() ) as $id => $state ) {
			$id = (int) $id;
			if ( ! get_post( $id ) ) {
				continue;
			}
			if ( empty( $state['exists'] ) ) {
				delete_post_meta( $id, self::KEY );
			} else {
				update_post_meta( $id, self::KEY, wp_slash( (string) ( $state['value'] ?? '' ) ) );
			}
		}
	}

	/**
	 * Alt text as WordPress's media screen saves it: one line of plain text.
	 *
	 * @param string $alt Text.
	 * @return string
	 */
	public static function clean( $alt ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $alt ) ) );
	}
}
