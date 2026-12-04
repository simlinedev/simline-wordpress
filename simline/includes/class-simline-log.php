<?php
/**
 * Texts sent from this site.
 *
 * @package Simline
 */

defined( 'ABSPATH' ) || exit;

/**
 * The `{prefix}simline_texts` table: one row per text this site asked Simline to send. It is
 * the send queue's job record (the scheduled action only carries the row id, no personal
 * data), maps Simline message ids back to orders for delivery updates, and feeds the
 * Overview page. Rows older than 90 days are deleted daily.
 */
class Simline_Log {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'simline_db_version';
	const RETENTION_DAYS    = 90;

	/**
	 * Order of message states; a webhook never moves a row backwards.
	 */
	const RANK = array(
		'pending'    => 0,
		'queued'     => 1,
		'dispatched' => 2,
		'accepted'   => 3,
		'sent'       => 4,
		'delivered'  => 5,
		'failed'     => 5,
		'skipped'    => 5,
	);

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'simline_texts';
	}

	/**
	 * Creates or upgrades the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				source varchar(32) NOT NULL,
				context varchar(100) NOT NULL DEFAULT '',
				order_id bigint(20) unsigned NULL,
				to_number varchar(20) NOT NULL,
				body text NOT NULL,
				idempotency_key varchar(191) NOT NULL DEFAULT '',
				message_id varchar(64) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'pending',
				final tinyint(1) NOT NULL DEFAULT 0,
				api_attempt smallint(5) unsigned NOT NULL DEFAULT 0,
				tries smallint(5) unsigned NOT NULL DEFAULT 0,
				error_code varchar(64) NOT NULL DEFAULT '',
				error_message text NULL,
				PRIMARY KEY  (id),
				KEY message_id (message_id),
				KEY idempotency_key (idempotency_key),
				KEY order_id (order_id),
				KEY created_at (created_at)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Inserts a row and returns its id (0 on failure).
	 *
	 * @param array $row Columns.
	 * @return int
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array_merge(
			array(
				'created_at' => $now,
				'updated_at' => $now,
				'status'     => 'pending',
			),
			$row
		);
		$ok  = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Updates a row.
	 *
	 * @param int   $id     Row id.
	 * @param array $fields Columns.
	 * @return void
	 */
	public static function update( $id, array $fields ) {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, always fresh.
	}

	/**
	 * A row by id.
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * A row by Simline message id (`msg_…`).
	 *
	 * @param string $message_id Message id.
	 * @return array|null
	 */
	public static function find_by_message_id( $message_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE message_id = %s ORDER BY id DESC LIMIT 1', $table, (string) $message_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether a text with this idempotency key was already queued.
	 *
	 * @param string $key Idempotency key.
	 * @return bool
	 */
	public static function exists_for_key( $key ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE idempotency_key = %s LIMIT 1', $table, (string) $key ) );
	}

	/**
	 * Most recent rows.
	 *
	 * @param int $limit Rows.
	 * @return array[]
	 */
	public static function recent( $limit = 10 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, max( 1, (int) $limit ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Texts about an order, newest first.
	 *
	 * @param int $order_id Order id.
	 * @return array[]
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 20', $table, (int) $order_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts for the last `$days` days: total handed to Simline, delivered, failed, by source.
	 *
	 * @param int $days Days.
	 * @return array{total:int,delivered:int,failed:int,sources:array<string,int>}
	 */
	public static function stats( $days = 30 ) {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * max( 1, (int) $days ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT source, status, COUNT(*) AS n FROM %i WHERE created_at >= %s AND message_id <> '' GROUP BY source, status", $table, $since ), ARRAY_A );
		$stats = array(
			'total'     => 0,
			'delivered' => 0,
			'failed'    => 0,
			'sources'   => array(),
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$n               = (int) $row['n'];
			$stats['total'] += $n;
			if ( 'delivered' === $row['status'] ) {
				$stats['delivered'] += $n;
			} elseif ( 'failed' === $row['status'] ) {
				$stats['failed'] += $n;
			}
			$source                      = (string) $row['source'];
			$stats['sources'][ $source ] = ( isset( $stats['sources'][ $source ] ) ? $stats['sources'][ $source ] : 0 ) + $n;
		}
		return $stats;
	}

	/**
	 * Deletes rows older than the retention period.
	 *
	 * @return void
	 */
	public static function purge() {
		global $wpdb;
		$table = self::table();
		$days  = (int) apply_filters( 'simline_log_retention_days', self::RETENTION_DAYS );
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * max( 1, $days ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $since ) );
	}

	/**
	 * Whether moving from `$from` to `$to` goes forward.
	 *
	 * @param string $from        Current status.
	 * @param string $to          New status.
	 * @param int    $from_try    Current API attempt.
	 * @param int    $to_try      New API attempt.
	 * @return bool
	 */
	public static function is_forward( $from, $to, $from_try = 0, $to_try = 0 ) {
		if ( $to_try > $from_try ) {
			return true;
		}
		if ( $to_try < $from_try ) {
			return false;
		}
		$a = isset( self::RANK[ $from ] ) ? self::RANK[ $from ] : 0;
		$b = isset( self::RANK[ $to ] ) ? self::RANK[ $to ] : 0;
		return $b > $a;
	}
}
