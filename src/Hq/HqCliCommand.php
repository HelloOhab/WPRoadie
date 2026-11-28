<?php
/**
 * `wp wproadie hq` commands: connect this site to WPRoadie HQ.
 *
 * @package WPRoadie
 */

namespace WPRoadie\Hq;

use WP_CLI;
use WPRoadie\Admin\AdapterInstaller;
use WPRoadie\Safety\Mode;
use WPRoadie\Server\Permission;
use WPRoadie\Safety\Settings;

defined( 'ABSPATH' ) || exit;

// WP-CLI passes ($args, $assoc_args) to every subcommand, used or not.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter

/**
 * Connects this site to WPRoadie HQ, which shows every site's status and
 * manages the team's connection passwords.
 */
final class HqCliCommand {

	/**
	 * Connects to HQ with the connection string HQ showed when the site was added.
	 *
	 * One command sets a site up for HQ: it makes sure the MCP Adapter is
	 * installed and active, connects, and optionally sets the mode and
	 * grants an administrator, so a whole fleet can be connected over SSH.
	 *
	 * ## OPTIONS
	 *
	 * <connection-string>
	 * : The string starting with "wproadie-hq:v1:". Quote it.
	 *
	 * [--mode=<mode>]
	 * : Set the WPRoadie mode too: staging, production or read_only.
	 *
	 * [--grant=<user>]
	 * : Let this administrator (ID, login or email) connect to WPRoadie.
	 *
	 * [--skip-adapter]
	 * : Do not install or activate the MCP Adapter.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wproadie hq connect 'wproadie-hq:v1:eyJ1cmwiOi...'
	 *     wp wproadie hq connect 'wproadie-hq:v1:eyJ1cmwiOi...' --mode=production --grant=abdul
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function connect( $args, $assoc_args ) {
		$mode = isset( $assoc_args['mode'] ) ? (string) $assoc_args['mode'] : '';
		if ( '' !== $mode && ! in_array( $mode, Mode::all(), true ) ) {
			WP_CLI::error( 'Mode must be one of: ' . implode( ', ', Mode::all() ) . '.' );
		}
		$grant = null;
		if ( isset( $assoc_args['grant'] ) ) {
			$grant = $this->user( (string) $assoc_args['grant'] );
			if ( ! user_can( $grant, 'manage_options' ) ) {
				WP_CLI::error( sprintf( '%s is not an administrator (needs manage_options).', $grant->user_login ) );
			}
		}

		if ( empty( $assoc_args['skip-adapter'] ) && 'none' !== AdapterInstaller::needed_action() ) {
			$adapter = AdapterInstaller::run();
			if ( is_wp_error( $adapter ) ) {
				WP_CLI::error( 'MCP Adapter: ' . $adapter->get_error_message() );
			}
			WP_CLI::log( sprintf( 'MCP Adapter %s (%s).', $adapter['status'], (string) ( $adapter['version'] ?? '' ) ) );
		}

		if ( '' !== $mode ) {
			Settings::set( 'mode', $mode );
			if ( 'constant' === Mode::source() ) {
				WP_CLI::warning( 'WPROADIE_MODE is defined in wp-config.php and overrides --mode.' );
			}
			WP_CLI::log( 'Mode is now ' . Mode::current() . '.' );
		}
		if ( $grant ) {
			Permission::grant( $grant->ID );
			WP_CLI::log( sprintf( '%s can now connect to WPRoadie.', $grant->user_login ) );
		}

		$connected = Pairing::connect( (string) $args[0] );
		if ( is_wp_error( $connected ) ) {
			WP_CLI::error( $connected->get_error_message() );
		}
		$config = $connected['config'];
		$sent   = $connected['heartbeat'];
		if ( is_wp_error( $sent ) ) {
			WP_CLI::warning( 'Saved, but the first heartbeat failed: ' . $sent->get_error_message() );
			return;
		}
		WP_CLI::success( sprintf( 'Connected to %s. HQ now shows this site.', $config['url'] ) );
	}

	/**
	 * A WordPress user by ID, login or email, or a CLI error.
	 *
	 * @return \WP_User
	 */
	private function user( string $id ) {
		$user = is_numeric( $id ) ? get_userdata( (int) $id ) : get_user_by( 'login', $id );
		if ( ! $user && ! is_numeric( $id ) ) {
			$user = get_user_by( 'email', $id );
		}
		if ( ! $user ) {
			WP_CLI::error( sprintf( 'User "%s" not found.', $id ) );
		}
		return $user;
	}

	/**
	 * Shows the HQ connection and the last heartbeat.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ) {
		$config = Connection::get();
		if ( ! $config ) {
			WP_CLI::log( 'Not connected to HQ.' );
			return;
		}
		$last = Heartbeat::last_result();
		$next = wp_next_scheduled( Heartbeat::CRON_HOOK );

		WP_CLI\Utils\format_items(
			'table',
			array(
				array(
					'Field' => 'HQ',
					'Value' => $config['url'],
				),
				array(
					'Field' => 'Site ID',
					'Value' => $config['site_id'],
				),
				array(
					'Field' => 'Configured by',
					'Value' => Connection::from_constants() ? 'wp-config.php constants' : 'wp wproadie hq connect',
				),
				array(
					'Field' => 'Last heartbeat',
					'Value' => $last ? gmdate( 'Y-m-d H:i:s', $last['at'] ) . ' UTC, ' . ( $last['ok'] ? 'accepted' : 'FAILED: ' . $last['error'] ) : 'never',
				),
				array(
					'Field' => 'Next heartbeat',
					'Value' => $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'not scheduled',
				),
			),
			array( 'Field', 'Value' )
		);
	}

	/**
	 * Sends a heartbeat to HQ now.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function heartbeat( $args, $assoc_args ) {
		$sent = Heartbeat::send();
		if ( is_wp_error( $sent ) ) {
			WP_CLI::error( $sent->get_error_message() );
		}
		WP_CLI::success( 'Heartbeat accepted by HQ.' );
	}

	/**
	 * Disconnects from HQ. HQ keeps the site until an admin removes it.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function disconnect( $args, $assoc_args ) {
		if ( Connection::from_constants() ) {
			WP_CLI::error( 'HQ is configured with constants in wp-config.php; remove them there.' );
		}
		Connection::disconnect();
		Heartbeat::unschedule();
		WP_CLI::success( 'Disconnected from HQ.' );
	}
}
