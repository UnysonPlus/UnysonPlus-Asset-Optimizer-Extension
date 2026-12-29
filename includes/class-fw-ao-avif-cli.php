<?php if ( ! defined( 'FW' ) ) { die( 'Forbidden' ); }

/**
 * `wp fw-ao avif` - convert the media library to AVIF from the command line.
 *
 * The background job converts a few images every five minutes, which suits a site
 * that is already running. A big library that wants doing now is what this is for:
 * it has no time budget and no page to keep responsive, so it just works through
 * everything. Expect roughly two seconds per file.
 */
// class_exists() as well as the constant: something other than WP-CLI can define
// WP_CLI (a test harness did exactly that), and registering a command against a
// class that is not there is a fatal error.
if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) && ! class_exists( 'FW_AO_Avif_CLI' ) ) :

class FW_AO_Avif_CLI {

	/**
	 * Convert images in the media library to AVIF.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Stop after this many attachments. Default: no limit.
	 *
	 * [--restart]
	 * : Start again from the beginning of the library instead of carrying on from
	 * where the background job got to.
	 *
	 * [--status]
	 * : Report how much is left and exit without converting anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp fw-ao avif --status
	 *     wp fw-ao avif
	 *     wp fw-ao avif --limit=50
	 *     wp fw-ao avif --restart
	 *
	 * @when after_wp_load
	 */
	public function __invoke( $args, $assoc ) {
		if ( ! class_exists( 'FW_AO_Avif' ) ) {
			WP_CLI::error( 'The Asset Optimizer extension is not active.' );
		}
		if ( ! FW_AO_Avif::supported() ) {
			WP_CLI::error( wp_strip_all_tags( FW_AO_Avif::unsupported_reason() ) );
		}

		if ( ! empty( $assoc['restart'] ) ) {
			update_option( FW_AO_Avif::CURSOR_OPTION, 0, false );
			WP_CLI::log( 'Starting again from the beginning of the library.' );
		}

		$pending = FW_AO_Avif::pending_count();
		if ( ! empty( $assoc['status'] ) ) {
			WP_CLI::success( sprintf( '%d image attachment(s) still to check.', $pending ) );
			return;
		}
		if ( ! $pending ) {
			WP_CLI::success( 'Nothing left to convert.' );
			return;
		}

		$limit     = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 0;
		$progress  = \WP_CLI\Utils\make_progress_bar( 'Converting to AVIF', $limit ? min( $limit, $pending ) : $pending );
		$files     = 0;
		$done      = 0;
		$started   = microtime( true );

		// Short passes, repeated until everything is done. A pass may finish no whole
		// attachment (it was working through the theme's crops, or through one image
		// with many sizes): that is progress, not the end. Stop only when the work is
		// done, the limit is reached, or a pass looked at nothing at all.
		while ( true ) {
			$result = FW_AO_Avif::run_queue( 5 );
			$files += $result['converted'];
			$done  += $result['attachments'];
			if ( $result['attachments'] ) {
				$progress->tick( $result['attachments'] );
			}
			if ( $result['done'] || empty( $result['checked'] ) || ( $limit && $done >= $limit ) ) {
				break;
			}
		}
		$progress->finish();

		WP_CLI::success( sprintf(
			'%d file(s) written from %d attachment(s) in %s. %d attachment(s) still to check.',
			$files,
			$done,
			human_time_diff( (int) $started, (int) microtime( true ) ) ?: '0 seconds',
			FW_AO_Avif::pending_count()
		) );
	}
}

WP_CLI::add_command( 'fw-ao avif', 'FW_AO_Avif_CLI' );

endif;
