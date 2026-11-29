<?php

namespace PsfSearch\Integrations;

use PsfSearch\Engines\TNTSearchMySQL\Config;
use PsfSearch\Engines\TNTSearchMySQL\Indexer\Builder;
use PsfSearch\Engines\TNTSearchMySQL\Indexer\Searchable\Indexer as IndexerS;
use PsfSearch\Engines\TNTSearchMySQL\Indexer\Readable\Indexer as IndexerR;
use WP_CLI;

/**
 * Commands for maintaining the index.
 */
class WpCliPsfSearchIndex {
	/**
	 * Build index.
	 *
	 * ## OPTIONS
	 * [--show-logs]
	 * : Show indexer logs.
	 *
	 * [--hide-progress]
	 * : Hide progress bar.
	 *
	 * [--disable-parallel]
	 * : Disable parallel index build.
	 *
	 * [--memory-limit=<size>]
	 * : PHP memory limit for the build. With a limit, running out of memory stops the
	 * build with an error instead of the host killing it silently.
	 * ---
	 * default: 1024M
	 * ---
	 *
	 * [--restart]
	 * : Start a new build even if an unfinished one could be resumed.
	 */
	public function build( $args, $assocArgs ) {
		global $psfsearch_wp_cli_indexer_progress, $psfsearch_wp_cli_indexer_progress_value_before;

		$showLogs        = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'show-logs', false );
		$hideProgress    = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'hide-progress', false );
		$disablePallarel = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'disable-parallel', false );
		$restart         = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'restart', false );

		$this->acquireBuildLock();

		// Resuming a build started with --disable-parallel needs the same tables.
		$queue = get_option( Builder::DIRECT_QUEUE_OPTION_KEY );
		if ( ! $restart && is_array( $queue ) && ( $queue['role'] ?? '' ) === 'main' ) {
			$disablePallarel = true;
		}

		$this->setUpDirectRun( $assocArgs, $disablePallarel );

		if ( ! $restart && Builder::getResumableDirectBuild() !== null ) {
			WP_CLI::log( 'An unfinished build was found; continuing it (use --restart to start over).' );
			Builder::resumeDirectBuild();
			$this->reportResult( $showLogs );

			return;
		}

		WP_CLI::log( sprintf( 'Building the index ... This may take a while. Memory limit: %s', ini_get( 'memory_limit' ) ) );

		if ( ! $hideProgress ) {
			add_action(
				'psf_search/readable_index/bg_processing/before_task',
				function () {
					$this->indexerProgress();
				},
				PHP_INT_MAX - 10
			);

			add_action(
				'psf_search/searchable_index/bg_processing/before_task',
				function () {
					$this->indexerProgress();
				},
				PHP_INT_MAX - 10
			);

			add_action(
				'psf_search/taxonomy_index/bg_processing/before_task',
				function () {
					$this->indexerProgress();
				},
				PHP_INT_MAX - 10
			);

			add_action(
				'psf_search/variation_index/bg_processing/before_task',
				function () {
					$this->indexerProgress();
				},
				PHP_INT_MAX - 10
			);

			$psfsearch_wp_cli_indexer_progress_value_before = 0;
			$psfsearch_wp_cli_indexer_progress              = WP_CLI\Utils\make_progress_bar( 'Indexing:', 100 );

			$psfsearch_wp_cli_indexer_progress->tick( 0 );
		}

		Builder::buildIndex( false );

		if ( ! $hideProgress ) {
			$psfsearch_wp_cli_indexer_progress->finish();
		}

		$this->reportResult( $showLogs );
	}

	/**
	 * Continue an unfinished build, or do nothing. Meant for a scheduled task (cron).
	 *
	 * Hosting can stop long processes (on PSF's host, after about an hour). Run this every
	 * 15 minutes: each run indexes from where the previous one stopped, until the build
	 * completes. When there is no unfinished build, or another run is busy, it exits.
	 *
	 * ## OPTIONS
	 * [--memory-limit=<size>]
	 * : PHP memory limit for the run.
	 * ---
	 * default: 1024M
	 * ---
	 *
	 * [--show-logs]
	 * : Show indexer logs.
	 *
	 * ## EXAMPLES
	 *     wp psfsearch index continue
	 */
	public function continue( $args, $assocArgs ) {
		$showLogs = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'show-logs', false );

		if ( ! $this->acquireBuildLock( false ) ) {
			WP_CLI::log( gmdate( 'H:i:s' ) . '  Another index build is running; nothing to do.' );

			return;
		}

		// A build started with --disable-parallel writes to the main tables; resume it the same way.
		$queue = get_option( Builder::DIRECT_QUEUE_OPTION_KEY );
		$this->setUpDirectRun( $assocArgs, is_array( $queue ) && ( $queue['role'] ?? '' ) === 'main' );

		if ( Builder::getResumableDirectBuild() === null ) {
			WP_CLI::log( gmdate( 'H:i:s' ) . '  No unfinished build; nothing to do.' );

			return;
		}

		WP_CLI::log( gmdate( 'H:i:s' ) . '  Continuing the unfinished build.' );
		Builder::resumeDirectBuild();
		$this->reportResult( $showLogs );
	}

	/**
	 * One build at a time. MySQL named locks belong to the connection, so a process the
	 * host kills releases it automatically.
	 *
	 * @param bool $exitIfBusy Stop with an error when another build holds the lock.
	 *
	 * @return bool
	 */
	private function acquireBuildLock( $exitIfBusy = true ) {
		global $wpdb;

		$locked = (int) $wpdb->get_var( "SELECT GET_LOCK('psf_search_cli_build', 0)" ) === 1;

		if ( ! $locked && $exitIfBusy ) {
			WP_CLI::error( 'Another index build is running.' );
		}

		return $locked;
	}

	/**
	 * Direct (one-process) mode, memory limit, and one progress line per chunk.
	 *
	 * @param array $assocArgs
	 * @param bool  $disableParallel
	 */
	private function setUpDirectRun( $assocArgs, $disableParallel ) {
		add_filter(
			'psf_search/tnt/indexer_mode',
			function ( $mode ) {
				return 'direct';
			}
		);

		if ( $disableParallel && ! defined( 'PSF_SEARCH_PARALLEL_INDEX_BUILD' ) ) {
			define( 'PSF_SEARCH_PARALLEL_INDEX_BUILD', false );
		}

		$memoryLimit = (string) WP_CLI\Utils\get_flag_value( $assocArgs, 'memory-limit', '1024M' );
		if ( $memoryLimit !== '' ) {
			ini_set( 'memory_limit', $memoryLimit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Blacklisted
		}

		add_action(
			'psf_search/indexer/direct_chunk_done',
			function ( $phase, $done, $total ) {
				WP_CLI::log(
					sprintf(
						'%s  %-10s %6d / %d  memory %d MB (peak %d MB)',
						gmdate( 'H:i:s' ),
						$phase,
						$done,
						$total,
						round( memory_get_usage( true ) / 1048576 ),
						round( memory_get_peak_usage( true ) / 1048576 )
					)
				);
			},
			10,
			3
		);
	}

	private function reportResult( $showLogs ) {
		if ( $showLogs ) {
			$this->showLogs( Config::getIndexRole() );
		}

		$status = Builder::getInfo( 'status', Config::getIndexRole() );

		if ( $status === 'completed' ) {
			WP_CLI::success( 'Indexing completed.' );
		} elseif ( $status === 'error' ) {
			WP_CLI::error( 'Indexing failed due to an error.' );
		} else {
			WP_CLI::error( sprintf( 'Unknown error. Indexing status: %s', $status ) );
		}
	}

	/**
	 * Update the indicated posts in the index.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : One or more IDs of posts to update in index (comma-separated).
	 *
	 * [--hide-progress]
	 * : Hide progress bar.
	 */
	public function update( $args, $assocArgs ) {
		$this->actionInIndex( 'update', $args, $assocArgs );
	}

	/**
	 * Delete the indicated posts in the index.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : One or more IDs of posts to delete in index (comma-separated).
	 *
	 * [--hide-progress]
	 * : Hide progress bar.
	 */
	public function delete( $args, $assocArgs ) {
		$this->actionInIndex( 'delete', $args, $assocArgs );
	}

	/**
	 * Show indexer logs.
	 *
	 * ## OPTIONS
	 *
	 * [--index-role=<role>]
	 * : Index role: 'main' or 'tmp' (if parallel index building enabled). Default: 'main'.
	 *
	 * @subcommand show-logs
	 */
	public function showIndexerLogs( $args, $assocArgs ) {
		$this->showLogs( $this->getIndexRole( $assocArgs ) );
	}

	/**
	 * Get indexer info value or values.
	 *
	 * ## OPTIONS
	 *
	 * [<key>]
	 * : Indexer info key.
	 * ---
	 * options:
	 *   - build_id
	 *   - status
	 *   - plugin_version
	 *   - start_ts
	 *   - end_ts
	 *   - total_products_for_indexing
	 *   - total_non_products_for_indexing
	 * ---
	 *
	 * [--index-role=<role>]
	 * : Index role: 'main' or 'tmp' (if parallel index building enabled). Default: 'main'.
	 *
	 * @subcommand get-info
	 */
	public function getInfo( $args, $assocArgs ) {
		list( $key ) = $args;

		if ( ! empty( $key ) ) {
			$value = Builder::getInfo( $key, $this->getIndexRole( $assocArgs ) );
			WP_CLI::print_value( $value );
		} else {
			$infoKeys = [
				'build_id',
				'status',
				'plugin_version',
				'start_ts',
				'end_ts',
				'total_products_for_indexing',
				'total_non_products_for_indexing',
			];
			$items    = [];
			foreach ( $infoKeys as $infoKey ) {
				$items[] = [
					'key'   => $infoKey,
					'value' => Builder::getInfo( $infoKey, $this->getIndexRole( $assocArgs ) ),
				];
			}
			WP_CLI\Utils\format_items( 'table', $items, [ 'key', 'value' ] );
		}
	}

	/**
	 * Update or delete the indicated posts in the index.
	 */
	private function actionInIndex( $action, $args, $assocArgs ) {
		$hideProgress = (bool) WP_CLI\Utils\get_flag_value( $assocArgs, 'hide-progress', false );

		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'The ID list is empty.' );
		}

		$ids     = preg_replace( '/\s+/', '', $args[0] );
		$ids     = explode( ',', $ids ?? '' );
		$postIDs = array_filter( $ids, 'ctype_digit' );

		if ( Builder::getInfo( 'status' ) !== 'completed' ) {
			WP_CLI::error( 'The index must be properly built to be able to update it.' );
		}

		$indexerR = new IndexerR();
		// We always update the product in the "main" index.
		$indexerS = new IndexerS( [ 'index_role' => 'main' ] );

		if ( ! $hideProgress ) {
			$label    = $action === 'update' ? 'Indexing' : 'Deleting';
			$progress = WP_CLI\Utils\make_progress_bar( $label . ':', count( $postIDs ) );
		}

		foreach ( $postIDs as $postID ) {
			if ( $action === 'update' ) {
				$indexerR->update( $postID, true, true );
				$indexerS->update( $postID );
			} elseif ( $action === 'delete' ) {
				$indexerR->delete( $postID );
				$indexerS->delete( $postID );
			}
			if ( ! $hideProgress ) {
				$progress->tick();
			} else {
				$label = $action === 'update' ? 'Indexed' : 'Deleted';
				WP_CLI::log( sprintf( $label . ' post %d.', $postID ) );
			}
		}

		if ( ! $hideProgress ) {
			$progress->finish();
		}
	}

	private function showLogs( $indexRole = 'main' ) {
		$logs = Builder::getLogs( $indexRole );
		foreach ( $logs as $log ) {
			if ( $log['error'] ) {
				WP_CLI::error( '[' . date( 'Y-m-d H:i:s', $log['time'] ) . '] ' . $log['message'], false );
			} else {
				WP_CLI::log( '[' . date( 'Y-m-d H:i:s', $log['time'] ) . '] ' . $log['message'] );
			}
		}
	}

	private function indexerProgress() {
		global $psfsearch_wp_cli_indexer_progress, $psfsearch_wp_cli_indexer_progress_value_before;

		$progress = ceil( Builder::getProgressBarValue() );
		if ( $progress - $psfsearch_wp_cli_indexer_progress_value_before > 0 ) {
			$psfsearch_wp_cli_indexer_progress->tick( $progress - $psfsearch_wp_cli_indexer_progress_value_before );
			$psfsearch_wp_cli_indexer_progress_value_before = $progress;
		}
	}

	private function getIndexRole( $assocArgs ) {
		$indexRole = 'main';

		if ( Config::isParallelBuildingEnabled() ) {
			$assocArgs = wp_parse_args(
				$assocArgs,
				[
					'index-role' => 'main',
				]
			);
			if ( in_array( $assocArgs['index-role'], [ 'main', 'tmp' ] ) ) {
				$indexRole = $assocArgs['index-role'];
			}
		}

		return $indexRole;
	}
}
