<?php
/**
 * Website Doctor: one read-only checkup of the whole site. It runs WordPress's own Site Health tests
 * (the same ones Tools → Site Health runs, in the same way WordPress's weekly cron check runs them)
 * plus PressHelm's own checks that Site Health doesn't make: the home page as visitors get it,
 * recent PHP fatal errors, broken internal links, images without alt text, pages without an SEO
 * description, leftover default content, plain permalinks and an "admin" user name.
 *
 * Every finding says in plain words what is wrong, why it matters, who can fix it (PressHelm, the
 * PressHelm Power Tools extension, the owner or the host) and with which tools. Running the checkup
 * again with `checks` set to the ids of earlier findings re-checks only those, which is how a fix is
 * verified: a finding is fixed only when its check passes again.
 *
 * Read-only: nothing on the site is changed (the result is kept in PressHelm's own option so the
 * PressHelm screen in wp-admin can show the last checkup).
 *
 * @package PressHelm
 */

namespace PressHelm\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Site checkup.
 */
final class Checkup {

	/** PressHelm's own record of the last checkup (shown in wp-admin). */
	const OPTION = 'presshelm_checkup_last';

	/** Seconds a checkup may take before the remaining checks are skipped. */
	const BUDGET = 45;

	/** Posts and pages scanned for internal links. */
	const LINK_POSTS = 100;

	/** Internal addresses fetched to confirm a broken link. */
	const LINK_FETCH = 25;

	/** Examples listed per finding. */
	const EXAMPLES = 10;

	/** Site Health tests that need the network (loopback or WordPress.org); `deep: false` skips them. */
	const NETWORK_TESTS = array( 'dotorg_communication', 'background_updates', 'loopback_requests', 'https_status', 'page_cache', 'http_requests' );

	/** Site Health tests from WordPress itself (others are added by plugins). */
	const CORE_TESTS = array( 'wordpress_version', 'plugin_version', 'theme_version', 'php_version', 'php_extensions', 'php_default_timezone', 'php_sessions', 'sql_server', 'ssl_support', 'scheduled_events', 'http_requests', 'rest_availability', 'debug_enabled', 'file_uploads', 'plugin_theme_auto_updates', 'update_temp_backup_writable', 'available_updates_disk_space', 'autoloaded_options', 'insecure_registration', 'search_engine_visibility', 'opcode_cache', 'dotorg_communication', 'background_updates', 'loopback_requests', 'https_status', 'authorization_header', 'page_cache', 'persistent_object_cache' );

	/** Server tuning advice: worth knowing, not a problem with the site (reported as notes unless critical). */
	const TUNING_TESTS = array( 'php_extensions', 'sql_server', 'opcode_cache', 'persistent_object_cache', 'page_cache', 'php_sessions', 'php_default_timezone' );

	/** PressHelm's own checks, in the order they run. */
	const OWN_CHECKS = array( 'home_page', 'php_fatals', 'broken_links', 'images_alt', 'seo_descriptions', 'default_content', 'tagline', 'permalinks', 'admin_username', 'site_icon' );

	/** Ability definitions. */
	public static function definitions() {
		return array(
			'site.checkup' => array(
				'risk'        => 'READ',
				'cap'         => 'manage_options',
				'mutates'     => false,
				'run'         => array( self::class, 'run' ),
				'label'       => 'Website checkup',
				'description' => 'Read-only checkup of the whole site: WordPress Site Health tests plus the home page as visitors get it, recent PHP fatal errors, broken internal links, images without alt text, pages without an SEO description, leftover default content, plain permalinks and an "admin" user name. Each finding has a severity, a plain explanation, who can fix it and with which tools. Pass checks (finding ids) to re-check only those after a fix.',
				'input'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'checks' => array(
							'type'        => 'array',
							'maxItems'    => 40,
							'uniqueItems' => true,
							'items'       => array(
								'type'      => 'string',
								'pattern'   => '^[a-z0-9_:]{2,60}$',
								'maxLength' => 60,
							),
						),
						'deep'   => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readonly'   => true,
					'idempotent' => true,
				),
				'undo'        => null,
			),
		);
	}

	/**
	 * Runs the checkup (all checks, or only `checks`).
	 *
	 * @param array $p {checks?: string[], deep?: bool}.
	 * @return array
	 */
	public static function run( array $p ) {
		$started  = microtime( true );
		$deadline = $started + self::budget( $started );
		$only     = array_values( array_filter( array_map( 'strval', (array) ( $p['checks'] ?? array() ) ) ) );
		$deep     = ! isset( $p['deep'] ) || ! empty( $p['deep'] );
		$wanted   = static function ( $id ) use ( $only ) {
			return ! $only || in_array( $id, $only, true );
		};

		$findings = array();
		$passed   = array();
		$skipped  = array();
		$ran      = array();

		// 1. WordPress's own Site Health tests.
		foreach ( self::core_tests( $deep ) as $key => $test ) {
			$id = 'core:' . $key;
			if ( ! $wanted( $id ) ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				$skipped[] = array(
					'id'  => $id,
					'why' => 'time limit reached; run the checkup again with checks: ["' . $id . '"]',
				);
				continue;
			}
			$result = self::core_result( $test );
			if ( null === $result ) {
				$skipped[] = array(
					'id'  => $id,
					'why' => 'this WordPress version has no direct runner for it',
				);
				continue;
			}
			$ran[] = $id;
			if ( 'good' === $result['status'] ) {
				$passed[] = array(
					'id'    => $id,
					'title' => self::plain( (string) $result['label'], 160 ),
				);
				continue;
			}
			$findings[] = self::from_core( $key, $result );
		}

		// 2. PressHelm's own checks.
		foreach ( self::OWN_CHECKS as $key ) {
			if ( ! $wanted( $key ) ) {
				continue;
			}
			if ( microtime( true ) > $deadline ) {
				$skipped[] = array(
					'id'  => $key,
					'why' => 'time limit reached; run the checkup again with checks: ["' . $key . '"]',
				);
				continue;
			}
			try {
				$r = call_user_func( array( self::class, 'check_' . $key ), $deadline );
			} catch ( \Throwable $e ) {
				$skipped[] = array(
					'id'  => $key,
					'why' => 'the check failed: ' . self::plain( $e->getMessage(), 200 ),
				);
				continue;
			}
			$ran[] = $key;
			if ( null === $r ) {
				$skipped[] = array(
					'id'  => $key,
					'why' => 'not applicable on this site',
				);
			} elseif ( true === $r ) {
				$passed[] = array(
					'id'    => $key,
					'title' => self::own_title( $key ),
				);
			} else {
				$findings[] = $r + array( 'id' => $key );
			}
		}

		/**
		 * Checks from extensions (PressHelm Power Tools adds the PHP fatal errors it records). Each
		 * item is a finding {id, severity, title, explain, fix, …} or a passed check {id, passed: true,
		 * title}, so a re-check can tell "fixed" from "unknown".
		 *
		 * @param array    $items Checks so far (none).
		 * @param string[] $only  Requested check ids (empty = all).
		 */
		$extra = apply_filters( 'presshelm_checkup_findings', array(), $only );
		foreach ( (array) $extra as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['id'], $f['title'] ) || ! preg_match( '/^[a-z0-9_:]{2,60}$/', (string) $f['id'] ) || ! $wanted( (string) $f['id'] ) ) {
				continue;
			}
			$ran[] = (string) $f['id'];
			if ( ! empty( $f['passed'] ) ) {
				$passed[] = array(
					'id'    => (string) $f['id'],
					'title' => self::plain( (string) $f['title'], 160 ),
				);
			} elseif ( isset( $f['severity'] ) && in_array( $f['severity'], array( 'critical', 'warning', 'info' ), true ) ) {
				$findings[] = $f;
			}
		}

		// Requested ids that ran and produced no finding are fixed; unknown ids are reported.
		$unknown = array();
		foreach ( $only as $id ) {
			if ( ! in_array( $id, $ran, true ) && ! in_array( $id, wp_list_pluck( $skipped, 'id' ), true ) ) {
				$unknown[] = $id;
			}
		}

		$order = array(
			'critical' => 0,
			'warning'  => 1,
			'info'     => 2,
		);
		usort(
			$findings,
			static function ( $a, $b ) use ( $order ) {
				return ( $order[ $a['severity'] ] ?? 3 ) <=> ( $order[ $b['severity'] ] ?? 3 );
			}
		);
		$counts = array(
			'critical' => 0,
			'warning'  => 0,
			'info'     => 0,
		);
		foreach ( $findings as $f ) {
			if ( isset( $counts[ $f['severity'] ] ) ) {
				++$counts[ $f['severity'] ];
			}
		}

		$out = array(
			'checked_at' => gmdate( 'c' ),
			'site'       => home_url( '/' ),
			'mode'       => $only ? 'recheck' : 'full',
			'score'      => self::score( $counts ),
			'counts'     => $counts,
			'findings'   => $findings,
			'passed'     => $passed,
			'skipped'    => $skipped,
			'seconds'    => round( microtime( true ) - $started, 1 ),
			'how_to_fix' => 'Explain the findings in plain words, most serious first. Offer the fixes listed under fix.tools (they need the owner\'s approval); fix.who "owner" or "host" means PressHelm cannot do it: say exactly what to do or draft a message to the host. After a fix, run the checkup again with checks set to the finding ids: report a problem as fixed only when its check passes.',
		);
		if ( $only ) {
			$still                 = wp_list_pluck( $findings, 'id' );
			$out['verified_fixed'] = array_values(
				array_filter(
					$ran,
					static function ( $id ) use ( $still ) {
						return ! in_array( $id, $still, true );
					}
				)
			);
			$out['still_failing']  = $still;
			if ( $unknown ) {
				$out['unknown_checks'] = $unknown;
			}
		}
		self::remember( $out, $only );
		return $out;
	}

	/**
	 * Seconds this run may use: at most BUDGET, and on servers with a PHP time limit, what is left of
	 * it minus a margin, so the checkup ends with a partial report (the rest listed as skipped)
	 * instead of being cut off by PHP.
	 *
	 * @param float $now Start time.
	 * @return float
	 */
	public static function budget( $now ) {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			return (float) self::BUDGET;
		}
		$since = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? max( 0.0, $now - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) : 0.0;
		return (float) max( 5, min( self::BUDGET, $limit - 8 - $since ) );
	}

	/** WP-Cron hook of the weekly checkup (a single event, scheduled from the heartbeat). */
	const WEEKLY_HOOK = 'presshelm_checkup_weekly';

	/** Days between automatic checkups. */
	const WEEKLY_DAYS = 7;

	/**
	 * Whether the weekly checkup is due: never run, or the last full checkup is a week old.
	 *
	 * @return bool
	 */
	public static function weekly_due() {
		$last = self::last();
		$at   = $last ? strtotime( (string) ( $last['checked_at'] ?? '' ) ) : false;
		return ! $at || time() - $at >= self::WEEKLY_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * The weekly checkup (WP-Cron, only while connected and not stopped). Read-only, like every
	 * checkup; the next heartbeat tells PressHelm Cloud, which alerts the owner of new problems.
	 */
	public static function weekly() {
		if ( ! \PressHelm\Connect\Connection::is_connected() || \PressHelm\Recovery\EmergencyStop::active() || ! self::weekly_due() ) {
			return;
		}
		self::run( array() );
		$v = get_option( self::OPTION );
		if ( is_array( $v ) ) {
			$v['source'] = 'weekly';
			update_option( self::OPTION, $v, false );
		}
		\PressHelm\Bridge\Poller::report_soon();
	}

	/**
	 * For the capability report: the last checkup's critical and warning findings (ids and titles
	 * only), or null when there is none.
	 *
	 * @return array|null
	 */
	public static function summary() {
		$v = self::last();
		if ( ! $v ) {
			return null;
		}
		$issues = array();
		foreach ( (array) $v['findings'] as $f ) {
			if ( is_array( $f ) && in_array( $f['severity'] ?? '', array( 'critical', 'warning' ), true ) && count( $issues ) < 30 ) {
				$issues[] = array(
					'id'       => (string) ( $f['id'] ?? '' ),
					'severity' => (string) $f['severity'],
					'title'    => self::plain( (string) ( $f['title'] ?? '' ), 160 ),
				);
			}
		}
		return array(
			'checked_at' => (string) ( $v['rechecked'] ?? $v['checked_at'] ?? '' ),
			'source'     => (string) ( $v['source'] ?? 'manual' ),
			'score'      => (int) ( $v['score'] ?? 0 ),
			'issues'     => $issues,
		);
	}

	/**
	 * The last checkup PressHelm kept (for wp-admin), or null.
	 *
	 * @return array|null
	 */
	public static function last() {
		$v = get_option( self::OPTION );
		return is_array( $v ) && isset( $v['findings'] ) ? $v : null;
	}

	/**
	 * Keeps the result: a full run replaces it, a re-check updates the findings it re-checked.
	 *
	 * @param array    $out  Result.
	 * @param string[] $only Re-checked ids.
	 */
	private static function remember( array $out, array $only ) {
		$keep = $out;
		if ( $only ) {
			$prev = self::last();
			if ( ! $prev ) {
				return;
			}
			$fresh = array();
			foreach ( $out['findings'] as $f ) {
				$fresh[ $f['id'] ] = $f;
			}
			$findings = array();
			foreach ( $prev['findings'] as $f ) {
				$id = (string) ( $f['id'] ?? '' );
				if ( in_array( $id, $only, true ) ) {
					if ( isset( $fresh[ $id ] ) ) {
						$findings[] = $fresh[ $id ];
						unset( $fresh[ $id ] );
					}
					continue; // Re-checked and passing: fixed.
				}
				$findings[] = $f;
			}
			$findings = array_merge( $findings, array_values( $fresh ) );
			$counts   = array(
				'critical' => 0,
				'warning'  => 0,
				'info'     => 0,
			);
			foreach ( $findings as $f ) {
				if ( isset( $counts[ $f['severity'] ] ) ) {
					++$counts[ $f['severity'] ];
				}
			}
			$keep              = $prev;
			$keep['findings']  = $findings;
			$keep['counts']    = $counts;
			$keep['score']     = self::score( $counts );
			$keep['rechecked'] = gmdate( 'c' );
			$keep['source']    = 'manual';
		}
		unset( $keep['how_to_fix'], $keep['passed'] );
		update_option( self::OPTION, $keep, false );
	}

	/**
	 * A simple score: 100, minus 12 per critical, 4 per warning and 1 per note.
	 *
	 * @param array $counts Counts by severity.
	 * @return int
	 */
	public static function score( array $counts ) {
		return max( 0, 100 - 12 * (int) $counts['critical'] - 4 * (int) $counts['warning'] - (int) $counts['info'] );
	}

	// ---------------------------------------------------------------- WordPress Site Health

	/**
	 * Site Health tests to run, keyed by id (as WordPress's own cron check selects them).
	 *
	 * @param bool $deep Include tests that need the network.
	 * @return array
	 */
	private static function core_tests( $deep ) {
		if ( ! class_exists( '\WP_Site_Health' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$tests = \WP_Site_Health::get_tests();
		$out   = array();
		foreach ( array( 'direct', 'async' ) as $kind ) {
			foreach ( (array) ( $tests[ $kind ] ?? array() ) as $key => $test ) {
				if ( ! empty( $test['skip_cron'] ) ) {
					continue; // WordPress itself skips these outside the browser.
				}
				if ( ! $deep && in_array( (string) $key, self::NETWORK_TESTS, true ) ) {
					continue;
				}
				if ( 'https_status' === $key && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
					continue; // As Site Health does on development sites.
				}
				$test['kind']         = $kind;
				$out[ (string) $key ] = $test;
			}
		}
		return $out;
	}

	/**
	 * Runs one Site Health test, or null when it has no direct runner.
	 *
	 * @param array $test Test definition.
	 * @return array|null
	 */
	private static function core_result( array $test ) {
		$health   = \WP_Site_Health::get_instance();
		$callback = null;
		if ( 'direct' === $test['kind'] && is_string( $test['test'] ?? null ) && method_exists( $health, 'get_test_' . $test['test'] ) ) {
			$callback = array( $health, 'get_test_' . $test['test'] );
		} elseif ( 'direct' === $test['kind'] && is_callable( $test['test'] ?? null ) ) {
			$callback = $test['test'];
		} elseif ( ! empty( $test['async_direct_test'] ) && is_callable( $test['async_direct_test'] ) ) {
			$callback = $test['async_direct_test'];
		}
		if ( ! $callback ) {
			return null;
		}
		try {
			$result = call_user_func( $callback );
		} catch ( \Throwable $e ) {
			return array(
				'label'       => (string) ( $test['label'] ?? 'Site Health test' ),
				'status'      => 'recommended',
				'badge'       => array( 'label' => 'Performance' ),
				'description' => 'The test stopped with an error: ' . $e->getMessage(),
			);
		}
		/** This filter is documented in wp-admin/includes/class-wp-site-health.php */
		$result = apply_filters( 'site_status_test_result', $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as Site Health does.
		return is_array( $result ) && isset( $result['status'] ) ? $result : null;
	}

	/**
	 * A finding from a Site Health result.
	 *
	 * @param string $key    Test id.
	 * @param array  $result Result.
	 * @return array
	 */
	private static function from_core( $key, array $result ) {
		$own      = in_array( $key, self::CORE_TESTS, true );
		$severity = 'critical' === $result['status'] ? 'critical' : ( in_array( $key, self::TUNING_TESTS, true ) ? 'info' : 'warning' );
		$f        = array(
			'id'       => 'core:' . $key,
			'severity' => $severity,
			'area'     => strtolower( (string) ( $result['badge']['label'] ?? 'site' ) ),
			'title'    => self::plain( (string) $result['label'], 160 ),
			'explain'  => self::plain( (string) ( $result['description'] ?? '' ), 600 ),
			'source'   => $own ? 'WordPress Site Health' : 'Site Health (a check added by another plugin)',
			'fix'      => $own ? self::core_fix( $key ) : array(
				'who'   => 'owner',
				'how'   => 'This check comes from another plugin on the site: follow its advice (Tools → Site Health shows the details), or ask PressHelm to look into the content or products it names.',
				'admin' => admin_url( 'site-health.php' ),
			),
		);
		$evidence = self::core_evidence( $key );
		if ( $evidence ) {
			$f['evidence'] = $evidence;
		}
		return $f;
	}

	/**
	 * Who can fix a Site Health finding, and how.
	 *
	 * @param string $key Test id.
	 * @return array
	 */
	private static function core_fix( $key ) {
		$pt   = static function ( array $tools, $how, $admin = '' ) {
			return array_filter(
				array(
					'who'   => 'power_tools',
					'tools' => $tools,
					'how'   => $how,
					'admin' => '' !== $admin ? admin_url( $admin ) : null,
				)
			);
		};
		$host = static function ( $how ) {
			return array(
				'who' => 'host',
				'how' => $how,
			);
		};
		switch ( $key ) {
			case 'wordpress_version':
				return $pt( array( 'core_update' ), 'Update WordPress (a backup point is made first).', 'update-core.php' );
			case 'plugin_version':
				return $pt( array( 'plugin_update', 'plugins_list' ), 'Update the plugins listed in evidence one at a time, checking the site after each; remove inactive plugins that are not needed.', 'plugins.php' );
			case 'theme_version':
				return $pt( array( 'wp' ), 'Update the themes listed in evidence (wp theme update <folder>); remove unused inactive themes, keeping one default theme.', 'themes.php' );
			case 'search_engine_visibility':
				return $pt( array(), 'Let search engines index the site (Settings → Reading, "Search engine visibility") — only if the site is live and meant to be found.', 'options-reading.php' );
			case 'scheduled_events':
				return $pt( array( 'cron_health', 'cron_run' ), 'Find out why scheduled tasks are late (cron_health) and run a stuck one once.' );
			case 'plugin_theme_auto_updates':
				return $pt( array( 'auto_updates' ), 'Turn automatic updates on or off for plugins and themes as the owner wants.', 'plugins.php' );
			case 'autoloaded_options':
				return array(
					'who'   => 'owner',
					'tools' => array( 'options_list' ),
					'how'   => 'List the largest autoloaded settings (options_list) and explain which plugin they belong to; removing a plugin\'s leftovers is the owner\'s decision.',
				);
			case 'debug_enabled':
				return $host( 'Turn off WP_DEBUG_DISPLAY (and WP_DEBUG on a live site) in wp-config.php, or ask the host to; visitors must not see PHP errors.' );
			case 'insecure_registration':
				return array(
					'who'   => 'owner',
					'how'   => 'Settings → General: set "New User Default Role" to Subscriber, or turn off "Anyone can register".',
					'admin' => admin_url( 'options-general.php' ),
				);
			default:
				return $host( 'This is a server setting: draft a short message the owner can send to their host, naming the problem and the fix WordPress suggests.' );
		}
	}

	/**
	 * Extra facts for a Site Health finding (which updates are waiting).
	 *
	 * @param string $key Test id.
	 * @return array
	 */
	private static function core_evidence( $key ) {
		$list = array();
		if ( 'plugin_version' === $key && function_exists( 'get_plugin_updates' ) ) {
			foreach ( array_slice( (array) get_plugin_updates(), 0, 20, true ) as $file => $data ) {
				$list[] = array(
					'plugin'    => dirname( (string) $file ),
					'name'      => self::plain( (string) ( $data->Name ?? $file ), 100 ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- WordPress plugin header field.
					'installed' => (string) ( $data->Version ?? '' ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- WordPress plugin header field.
					'available' => (string) ( $data->update->new_version ?? '' ),
				);
			}
		} elseif ( 'theme_version' === $key && function_exists( 'get_theme_updates' ) ) {
			foreach ( array_slice( (array) get_theme_updates(), 0, 20, true ) as $folder => $theme ) {
				$list[] = array(
					'theme'     => (string) $folder,
					'installed' => (string) $theme->get( 'Version' ),
					'available' => (string) ( $theme->update['new_version'] ?? '' ),
				);
			}
		}
		return $list;
	}

	// ---------------------------------------------------------------- PressHelm's own checks

	/**
	 * Title of a passed own check.
	 *
	 * @param string $key Check id.
	 * @return string
	 */
	private static function own_title( $key ) {
		$titles = array(
			'home_page'        => 'The home page loads for visitors without errors',
			'php_fatals'       => 'No PHP fatal errors in the last 24 hours',
			'broken_links'     => 'No broken internal links in recent pages and posts',
			'images_alt'       => 'Every image in the media library has alt text',
			'seo_descriptions' => 'Pages have SEO descriptions',
			'default_content'  => 'No leftover WordPress sample content',
			'tagline'          => 'The site has its own tagline',
			'permalinks'       => 'Readable page addresses (permalinks)',
			'admin_username'   => 'No user is called "admin"',
			'site_icon'        => 'The site has an icon (favicon)',
		);
		return $titles[ $key ] ?? $key;
	}

	/**
	 * The home page as a logged-out visitor gets it.
	 *
	 * @return array|true
	 */
	private static function check_home_page() {
		$view = PageView::view( array( 'max_chars' => 200 ) );
		if ( is_wp_error( $view ) ) {
			return array(
				'severity' => 'warning',
				'area'     => 'reliability',
				'title'    => 'The home page could not be checked',
				'explain'  => self::plain( $view->get_error_message(), 300 ),
				'fix'      => array(
					'who'   => 'presshelm',
					'tools' => array( 'page_view' ),
					'how'   => 'Open the home page with page_view to see what visitors get.',
				),
			);
		}
		if ( ! empty( $view['blocked'] ) ) {
			return null; // A CDN challenge answered; the page itself could not be seen from the server.
		}
		$status = (int) ( $view['status'] ?? 0 );
		$errors = (array) ( $view['php_errors'] ?? array() );
		if ( 0 === $status || $status >= 400 ) {
			return array(
				'severity' => 'critical',
				'area'     => 'reliability',
				'title'    => 0 === $status ? 'The home page does not answer' : 'The home page answers with an error (HTTP ' . $status . ')',
				'explain'  => 'Visitors and search engines cannot see the site right now. This usually comes from a plugin or theme error, the server, or a security rule.',
				'evidence' => array_filter(
					array(
						'status' => $status,
						'note'   => $view['note'] ?? null,
					)
				),
				'fix'      => array(
					'who'   => 'presshelm',
					'tools' => array( 'error_log_read', 'php_fatal_errors', 'page_view' ),
					'how'   => 'Read the error log and recent fatal errors to find the plugin or theme behind it, then propose the smallest fix (often deactivating or updating that plugin, with Power Tools).',
				),
			);
		}
		if ( $errors ) {
			return array(
				'severity' => 'critical',
				'area'     => 'reliability',
				'title'    => 'PHP errors are shown on the home page',
				'explain'  => 'Visitors see PHP error messages on the page. They look broken and can reveal server paths. Usually a plugin or theme is not compatible with this PHP or WordPress version, and debug display is on.',
				'evidence' => array_slice( $errors, 0, 5 ),
				'fix'      => array(
					'who'   => 'presshelm',
					'tools' => array( 'error_log_read', 'php_fatal_errors', 'plugin_update' ),
					'how'   => 'Find the plugin or theme in the message, update or replace it (Power Tools), and ask the host to turn off showing errors (WP_DEBUG_DISPLAY).',
				),
			);
		}
		$ms = (int) ( $view['ms'] ?? 0 );
		if ( $ms > 3000 ) {
			return array(
				'severity' => 'warning',
				'area'     => 'performance',
				'title'    => 'The home page is slow to answer (' . round( $ms / 1000, 1 ) . ' s from the server)',
				'explain'  => 'The server took more than 3 seconds to send the page, before the browser even starts drawing it. Visitors leave slow pages and Google ranks them lower. A page cache or a faster host usually fixes it.',
				'evidence' => array( 'ms' => $ms ),
				'fix'      => array(
					'who'   => 'presshelm',
					'tools' => array( 'speed_audit', 'cache_inspect' ),
					'how'   => 'Run speed_audit on the home page and cache_inspect, then explain the top 2-3 causes and offer the fixes PressHelm can make.',
				),
			);
		}
		return true;
	}

	/**
	 * PHP fatal errors of the last 24 hours in WordPress's debug.log.
	 *
	 * @return array|true|null
	 */
	private static function check_php_fatals() {
		$r            = Logs::recent_fatals( DAY_IN_SECONDS );
		$recent_email = ! empty( $r['fatal_email_at'] ) && (int) $r['fatal_email_at'] > time() - DAY_IN_SECONDS;
		if ( (int) $r['fatals'] < 1 && ! $recent_email ) {
			return true;
		}
		return array(
			'severity' => (int) $r['fatals'] >= 10 ? 'critical' : 'warning',
			'area'     => 'reliability',
			'title'    => (int) $r['fatals'] > 0 ? (int) $r['fatals'] . ' PHP fatal error(s) in the last 24 hours' : 'WordPress emailed a fatal-error notice in the last 24 hours',
			'explain'  => 'A fatal error stops a page from loading for whoever hit it (a visitor, a form, a checkout or a scheduled task). The error names the plugin or theme behind it.',
			'evidence' => array_filter(
				array(
					'last_at'  => $r['last_fatal_at'],
					'last'     => $r['last_fatal'],
					'email_at' => $recent_email ? gmdate( 'c', (int) $r['fatal_email_at'] ) : null,
				)
			),
			'fix'      => array(
				'who'   => 'presshelm',
				'tools' => array( 'error_log_read', 'php_fatal_errors', 'plugin_update' ),
				'how'   => 'Read the full error (error_log_read), name the plugin or theme, and propose the fix: usually an update, sometimes deactivating it or a PHP setting at the host.',
			),
		);
	}

	/**
	 * Internal links in recent posts and pages that lead to a missing page.
	 *
	 * @param float $deadline Time limit.
	 * @return array|true
	 */
	private static function check_broken_links( $deadline ) {
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		$q     = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => self::LINK_POSTS,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
			)
		);
		$home  = home_url( '/' );
		$links = array();
		foreach ( $q->posts as $post ) {
			foreach ( self::internal_links( (string) $post->post_content, $home ) as $url ) {
				if ( ! isset( $links[ $url ] ) ) {
					if ( count( $links ) >= 300 ) {
						break 2;
					}
					$links[ $url ] = array();
				}
				if ( count( $links[ $url ] ) < 5 && ! in_array( (int) $post->ID, $links[ $url ], true ) ) {
					$links[ $url ][] = (int) $post->ID;
				}
			}
		}
		$broken  = array();
		$fetched = 0;
		$unsure  = 0;
		foreach ( $links as $url => $posts ) {
			if ( self::resolves_locally( $url ) ) {
				continue;
			}
			if ( $fetched >= self::LINK_FETCH || microtime( true ) > $deadline - 5 ) {
				++$unsure;
				continue;
			}
			++$fetched;
			$r    = wp_remote_get(
				$url,
				array(
					'timeout'             => 5,
					'redirection'         => 3,
					'limit_response_size' => 2048,
					'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own loopback filter, used the same way core does.
				)
			);
			$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			if ( 404 === $code || 410 === $code ) {
				$broken[] = array(
					'url'      => $url,
					'http'     => $code,
					'found_in' => array_map(
						static function ( $id ) {
							return array(
								'id'    => $id,
								'title' => self::plain( get_the_title( $id ), 120 ),
							);
						},
						$posts
					),
				);
			} elseif ( 0 === $code ) {
				++$unsure;
			}
		}
		if ( ! $broken ) {
			return true;
		}
		return array(
			'severity' => count( $broken ) >= 5 ? 'warning' : 'info',
			'area'     => 'seo',
			'title'    => count( $broken ) . ' broken internal link(s) found',
			'explain'  => 'These links in your pages lead to "page not found". Visitors hit a dead end and search engines see a less cared-for site. Checked: links in the ' . count( $q->posts ) . ' most recently changed pages and posts' . ( $unsure ? ' (' . $unsure . ' address(es) could not be checked this time)' : '' ) . '.',
			'evidence' => array_slice( $broken, 0, self::EXAMPLES ),
			'fix'      => array(
				'who'   => 'presshelm',
				'tools' => array( 'content_text_search', 'content_text_edit', 'content_list' ),
				'how'   => 'For each link, find the page it should point to (content_list / content_text_search), then change the link with content_text_edit (preview first). If the page was removed on purpose, remove the link or ask the owner whether to add a redirect.',
			),
		);
	}

	/**
	 * Same-site link addresses in HTML (without fragments), at most 100.
	 *
	 * @param string $html Content.
	 * @param string $home Home URL.
	 * @return string[]
	 */
	public static function internal_links( $html, $home ) {
		if ( ! preg_match_all( '/<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1/is', $html, $m ) ) {
			return array();
		}
		$host_of   = static function ( $u ) {
			return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
		};
		$home_host = $host_of( $home );
		$out       = array();
		foreach ( $m[2] as $href ) {
			$href = trim( html_entity_decode( (string) $href, ENT_QUOTES ) );
			if ( '' === $href || '#' === $href[0] || preg_match( '#^(mailto|tel|javascript|data|sms|ftp):#i', $href ) || false !== strpos( $href, '{' ) || false !== strpos( $href, '[' ) ) {
				continue;
			}
			if ( 0 === strpos( $href, '//' ) ) {
				$href = ( is_ssl() ? 'https:' : 'http:' ) . $href;
			} elseif ( '/' === $href[0] ) {
				$href = rtrim( (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', $home ), '/' ) . $href;
			} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
				continue; // Relative paths without a slash are rare in saved content; skip rather than guess.
			}
			if ( $host_of( $href ) !== $home_host ) {
				continue;
			}
			$href = (string) preg_replace( '/#.*$/', '', $href );
			if ( '' !== $href && ! in_array( $href, $out, true ) ) {
				$out[] = $href;
			}
			if ( count( $out ) >= 100 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether an internal address surely exists without fetching it (home, a post, a file).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	private static function resolves_locally( $url ) {
		$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' === trim( $path, '/' ) || trailingslashit( $path ) === trailingslashit( $home_path ) ) {
			return true;
		}
		if ( url_to_postid( $url ) > 0 ) {
			return true;
		}
		$rel = '/' !== $home_path && 0 === strpos( $path, $home_path ) ? substr( $path, strlen( $home_path ) ) : $path;
		$rel = ltrim( rawurldecode( $rel ), '/' );
		if ( '' !== $rel && false === strpos( $rel, '..' ) && preg_match( '/\.[a-z0-9]{2,5}$/i', $rel ) ) {
			foreach ( array( ABSPATH, trailingslashit( dirname( WP_CONTENT_DIR ) ) ) as $root ) {
				if ( is_file( wp_normalize_path( $root . $rel ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Images in the media library without alt text.
	 *
	 * @return array|true
	 */
	private static function check_images_alt() {
		$q     = new \WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'post_mime_type'         => 'image',
				'posts_per_page'         => self::EXAMPLES,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one bounded count query in a read-only checkup.
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => '_wp_attachment_image_alt',
						'value' => '',
					),
				),
			)
		);
		$total = (int) $q->found_posts;
		if ( $total < 1 ) {
			return true;
		}
		return array(
			'severity' => $total >= 10 ? 'warning' : 'info',
			'area'     => 'accessibility',
			'title'    => $total . ' image(s) without alt text',
			'explain'  => 'Alt text describes an image for people using screen readers and for search engines (it helps images show up in Google Images). Since June 2025 the European Accessibility Act also expects it on many business sites.',
			'evidence' => array_map(
				static function ( $id ) {
					return array(
						'id'    => (int) $id,
						'file'  => wp_basename( (string) get_attached_file( (int) $id ) ),
						'title' => self::plain( get_the_title( (int) $id ), 100 ),
					);
				},
				$q->posts
			),
			'fix'      => array(
				'who'   => 'presshelm',
				'tools' => array( 'media_search', 'media_alt_update' ),
				'how'   => 'Look at each image (media_search gives the address), write a short factual description of what it shows, and save them together with media_alt_update (one approval, one undo). Skip purely decorative images.',
			),
		);
	}

	/**
	 * Published pages without an SEO description (only when an SEO plugin stores one).
	 *
	 * @return array|true|null
	 */
	private static function check_seo_descriptions() {
		$seo = Site::seo_keys();
		if ( ! $seo ) {
			return null;
		}
		$q     = new \WP_Query(
			array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => self::EXAMPLES,
				'orderby'                => 'menu_order title',
				'order'                  => 'ASC',
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one bounded count query in a read-only checkup.
					'relation' => 'OR',
					array(
						'key'     => $seo['description'],
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => $seo['description'],
						'value' => '',
					),
				),
			)
		);
		$total = (int) $q->found_posts;
		if ( $total < 1 ) {
			return true;
		}
		return array(
			'severity' => 'info',
			'area'     => 'seo',
			'title'    => $total . ' published page(s) without their own SEO description',
			'explain'  => 'The description is the text Google often shows under the page title in search results. Without one, ' . self::seo_name( $seo['plugin'] ) . ' falls back to its template or Google picks a snippet from the page, which is often less convincing.',
			'evidence' => array_map(
				static function ( $post ) {
					return array(
						'id'    => (int) $post->ID,
						'title' => self::plain( get_the_title( $post ), 120 ),
						'url'   => (string) get_permalink( $post ),
					);
				},
				$q->posts
			),
			'fix'      => array(
				'who'   => 'presshelm',
				'tools' => array( 'content_read', 'post_meta_update' ),
				'how'   => 'Read each page and write a description of 140-155 characters that says what the page offers and invites the click; save it as seo_description with post_meta_update.',
			),
		);
	}

	/**
	 * Readable SEO plugin name.
	 *
	 * @param string $slug Plugin key.
	 * @return string
	 */
	private static function seo_name( $slug ) {
		$names = array(
			'yoast'     => 'Yoast SEO',
			'rank-math' => 'Rank Math',
			'seopress'  => 'SEOPress',
		);
		return $names[ $slug ] ?? 'the SEO plugin';
	}

	/**
	 * WordPress's sample post and page still published.
	 *
	 * @return array|true
	 */
	private static function check_default_content() {
		$found = array();
		$post  = get_page_by_path( 'hello-world', OBJECT, 'post' );
		if ( $post && 'publish' === $post->post_status && false !== stripos( (string) $post->post_content, 'Welcome to WordPress' ) ) {
			$found[] = array(
				'id'    => (int) $post->ID,
				'type'  => 'post',
				'title' => self::plain( get_the_title( $post ), 100 ),
			);
		}
		$page = get_page_by_path( 'sample-page', OBJECT, 'page' );
		if ( $page && 'publish' === $page->post_status && false !== stripos( (string) $page->post_content, 'example page' ) ) {
			$found[] = array(
				'id'    => (int) $page->ID,
				'type'  => 'page',
				'title' => self::plain( get_the_title( $page ), 100 ),
			);
		}
		if ( ! $found ) {
			return true;
		}
		return array(
			'severity' => 'info',
			'area'     => 'content',
			'title'    => 'WordPress sample content is still published',
			'explain'  => 'The "Hello world!" post and the "Sample Page" come with every new WordPress site. Visitors and search engines can still find them, which makes the site look unfinished.',
			'evidence' => $found,
			'fix'      => array(
				'who'   => 'presshelm',
				'tools' => array( 'content_bulk_update' ),
				'how'   => 'Move them to the trash with content_bulk_update (status "trash"; undo puts them back) after the owner agrees.',
			),
		);
	}

	/**
	 * The default tagline.
	 *
	 * @return array|true
	 */
	private static function check_tagline() {
		$tagline = trim( (string) get_option( 'blogdescription' ) );
		if ( ! in_array( $tagline, array( 'Just another WordPress site', __( 'Just another WordPress site' ) ), true ) ) { // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress's own default tagline, in the site language.
			return true;
		}
		return array(
			'severity' => 'info',
			'area'     => 'content',
			'title'    => 'The site still has WordPress\'s default tagline',
			'explain'  => '"' . $tagline . '" shows in browser tabs, search results and some themes. A short line about the business works much better.',
			'fix'      => array(
				'who'   => 'power_tools',
				'how'   => 'Suggest a tagline (or an empty one) and save it as the site tagline (Settings → General).',
				'admin' => admin_url( 'options-general.php' ),
			),
		);
	}

	/**
	 * Plain ?p=123 permalinks.
	 *
	 * @return array|true
	 */
	private static function check_permalinks() {
		if ( '' !== (string) get_option( 'permalink_structure' ) ) {
			return true;
		}
		return array(
			'severity' => 'warning',
			'area'     => 'seo',
			'title'    => 'Page addresses are plain numbers (?p=123)',
			'explain'  => 'Addresses like /?p=123 tell visitors and search engines nothing about the page. Addresses with the page name (/about-us/) are easier to share and rank better. WordPress redirects the old addresses itself.',
			'fix'      => array(
				'who'   => 'power_tools',
				'how'   => 'Set the permalink structure to /%postname%/ (Settings → Permalinks), then check a few pages with page_view.',
				'admin' => admin_url( 'options-permalink.php' ),
			),
		);
	}

	/**
	 * A user whose login is "admin".
	 *
	 * @return array|true
	 */
	private static function check_admin_username() {
		if ( ! username_exists( 'admin' ) ) {
			return true;
		}
		return array(
			'severity' => 'warning',
			'area'     => 'security',
			'title'    => 'A user is called "admin"',
			'explain'  => '"admin" is the first user name attackers try when guessing passwords. With a strong password and two-factor login the risk is small, but a different name removes it.',
			'fix'      => array(
				'who' => 'owner',
				'how' => 'Create a new administrator with another user name, log in as that user, then delete "admin" and give its content to the new user. Turn on two-factor login.',
			),
		);
	}

	/**
	 * A site icon (favicon).
	 *
	 * @return array|true
	 */
	private static function check_site_icon() {
		if ( has_site_icon() ) {
			return true;
		}
		return array(
			'severity' => 'info',
			'area'     => 'content',
			'title'    => 'The site has no icon (favicon)',
			'explain'  => 'The small icon shows in browser tabs, bookmarks and on phones\' home screens, and Google shows it next to the site in mobile search results.',
			'fix'      => array(
				'who'   => 'power_tools',
				'tools' => array( 'media_search' ),
				'how'   => 'Find the logo (a square image of at least 512 × 512 pixels) with media_search and set it as the site icon.',
				'admin' => admin_url( 'customize.php' ),
			),
		);
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Plain text from HTML, shortened.
	 *
	 * @param string $html Text or HTML.
	 * @param int    $max  Characters.
	 * @return string
	 */
	public static function plain( $html, $max ) {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $html, ENT_QUOTES, 'UTF-8' ) ) ) );
		return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…' : $text;
	}
}
