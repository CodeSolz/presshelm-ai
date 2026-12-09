<?php
/**
 * "Website checkup" box on the PressHelm screen: the last Website Doctor result (score, the most
 * serious findings and who can fix each) and a button to run it now. It works before the site is
 * connected, so a new owner sees what PressHelm finds on their site in about half a minute.
 *
 * @package PressHelm
 */

namespace PressHelm\Admin;

use PressHelm\Abilities\Checkup;
use PressHelm\Connect\Connection;

defined( 'ABSPATH' ) || exit;

/**
 * Checkup box.
 */
final class CheckupCard {

	/** Findings shown in the box. */
	const SHOWN = 6;

	/**
	 * The box.
	 */
	public static function render() {
		$last      = Checkup::last();
		$connected = Connection::is_connected();
		echo '<section class="ph-box ph-checkup" aria-labelledby="ph-checkup-title"><div class="ph-box-head"><h3 id="ph-checkup-title">' . esc_html__( 'Website checkup', 'presshelm-ai' ) . '</h3>';
		if ( $last ) {
			$score = (int) $last['score'];
			$tone  = $score >= 85 ? 'ok' : ( $score >= 60 ? 'warn' : 'bad' );
			/* translators: %d: score out of 100 */
			echo '<span class="ph-checkup-score ph-checkup-' . esc_attr( $tone ) . '">' . esc_html( sprintf( __( '%d / 100', 'presshelm-ai' ), $score ) ) . '</span>';
		}
		echo '</div>';

		if ( ! $last ) {
			echo '<p>' . esc_html__( 'Find what needs attention on this site: errors, updates, security settings, broken links, images without alt text, SEO and speed basics. Read-only: nothing is changed.', 'presshelm-ai' ) . '</p>';
			self::run_button( __( 'Run a free checkup', 'presshelm-ai' ), 'ph-btn ph-btn-primary' );
			echo '</section>';
			return;
		}

		$counts = (array) $last['counts'];
		echo '<p class="ph-checkup-counts">';
		/* translators: 1: critical problems, 2: warnings, 3: notes */
		echo esc_html( sprintf( __( '%1$d critical · %2$d to improve · %3$d notes', 'presshelm-ai' ), (int) ( $counts['critical'] ?? 0 ), (int) ( $counts['warning'] ?? 0 ), (int) ( $counts['info'] ?? 0 ) ) );
		$when = strtotime( (string) ( $last['rechecked'] ?? $last['checked_at'] ) );
		if ( $when ) {
			/* translators: %s: time ago */
			echo ' <span class="ph-box-meta">' . esc_html( sprintf( __( 'checked %s ago', 'presshelm-ai' ), human_time_diff( $when ) ) ) . '</span>';
		}
		echo '</p>';

		$findings = array_slice( (array) $last['findings'], 0, self::SHOWN );
		if ( ! $findings ) {
			echo '<p class="ph-checkup-clear">' . esc_html__( 'Nothing to fix right now.', 'presshelm-ai' ) . '</p>';
		} else {
			echo '<ul class="ph-checkup-list">';
			foreach ( $findings as $f ) {
				$sev = in_array( $f['severity'] ?? '', array( 'critical', 'warning', 'info' ), true ) ? $f['severity'] : 'info';
				echo '<li><span class="ph-sev ph-sev-' . esc_attr( $sev ) . '">' . esc_html( self::severity_label( $sev ) ) . '</span><span class="ph-checkup-item"><strong>' . esc_html( (string) $f['title'] ) . '</strong>';
				echo '<span class="ph-checkup-who">' . esc_html( self::who( (string) ( $f['fix']['who'] ?? '' ) ) ) . '</span></span></li>';
			}
			echo '</ul>';
			$more = count( (array) $last['findings'] ) - count( $findings );
			if ( $more > 0 ) {
				/* translators: %d: number of further findings */
				echo '<p class="ph-box-meta">' . esc_html( sprintf( _n( '…and %d more.', '…and %d more.', $more, 'presshelm-ai' ), $more ) ) . '</p>';
			}
		}

		echo '<div class="ph-checkup-actions">';
		self::run_button( __( 'Check again', 'presshelm-ai' ), 'ph-btn ph-btn-outline' );
		if ( $connected ) {
			$ask = __( 'Run a website checkup and fix what you can', 'presshelm-ai' );
			echo '<button type="button" class="ph-idea" data-copy-text="' . esc_attr( $ask ) . '" data-done="' . esc_attr__( 'Copied', 'presshelm-ai' ) . '">' . wp_kses( Icons::line( 'message', 16 ), Icons::kses() ) . '<span>' . esc_html__( 'Ask PressHelm to fix them (copy)', 'presshelm-ai' ) . '</span></button>';
			echo '<span class="ph-box-meta">' . esc_html__( 'In Telegram, /checkup does the same.', 'presshelm-ai' ) . '</span>';
		} else {
			echo '<span class="ph-box-meta">' . esc_html__( 'Finish the setup above and your AI developer can fix most of these for you, with your approval and an undo for every change.', 'presshelm-ai' ) . '</span>';
		}
		echo '</div></section>';
	}

	/**
	 * The "run" form.
	 *
	 * @param string $label   Button text.
	 * @param string $classes Button classes.
	 */
	private static function run_button( $label, $classes ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ph-checkup-run">';
		echo '<input type="hidden" name="action" value="presshelm_checkup">';
		wp_nonce_field( 'presshelm_checkup' );
		echo '<button type="submit" class="' . esc_attr( $classes ) . '" data-busy="' . esc_attr__( 'Checking… (about 30 seconds)', 'presshelm-ai' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Severity label.
	 *
	 * @param string $sev Severity.
	 * @return string
	 */
	private static function severity_label( $sev ) {
		if ( 'critical' === $sev ) {
			return __( 'Critical', 'presshelm-ai' );
		}
		return 'warning' === $sev ? __( 'Improve', 'presshelm-ai' ) : __( 'Note', 'presshelm-ai' );
	}

	/**
	 * Who can fix a finding, in plain words.
	 *
	 * @param string $who Fixer.
	 * @return string
	 */
	private static function who( $who ) {
		switch ( $who ) {
			case 'presshelm':
				return __( 'Your AI developer can fix this', 'presshelm-ai' );
			case 'power_tools':
				return __( 'Your AI developer can fix this with the free Power Tools extension', 'presshelm-ai' );
			case 'host':
				return __( 'A server setting: your host can change it (your AI developer can write the message)', 'presshelm-ai' );
			default:
				return __( 'Needs you: your AI developer explains the steps', 'presshelm-ai' );
		}
	}
}
