<?php

namespace ImageSeoWP\Actions;

use ImageSeoWP\Helpers\SafeReplace;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Repairs data that versions 3.1.0 to 3.2.18 broke.
 *
 * Those versions renamed image URLs with a plain SQL REPLACE(). Where another
 * plugin stored the URL inside serialized data and the new name had a
 * different length, that value became unreadable.
 *
 * A row is repaired only when we can prove we broke it: it is unreadable now,
 * it contains the new name of an image that ImageSEO renamed (from the
 * rename's own record), and putting the old name back makes it readable again
 * exactly. The repaired row holds the new name, stored safely. The broken
 * value is kept as a backup and each repair is logged. Everything else is left
 * as it is and only counted.
 *
 * Runs once, in the background, in small batches.
 */
class SerializedRepair {

	const STATE  = 'imageseo_serialized_repair';
	const LOG    = 'imageseo_serialized_repair_log';
	const HOOK   = 'imageseo_serialized_repair_batch';
	const BATCH  = 300;
	const MAXLOG = 2000;
	const LOCK   = 'imageseo_serialized_repair_lock';

	public function hooks() {
		add_action( 'init', array( $this, 'maybeSchedule' ), 20 );
		add_action( self::HOOK, array( $this, 'runBatch' ) );
	}

	public static function mode() {
		if ( ! defined( 'IMAGESEO_SERIALIZED_REPAIR' ) ) {
			return 'repair';
		}
		// Anything unexpected means: only count.
		return in_array( IMAGESEO_SERIALIZED_REPAIR, array( 'repair', 'count', 'off' ), true ) ? IMAGESEO_SERIALIZED_REPAIR : 'count';
	}

	public function maybeSchedule() {
		if ( 'off' === self::mode() || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$state = get_option( self::STATE );
		if ( is_array( $state ) && 'done' === ( $state['status'] ?? '' ) ) {
			return;
		}

		if ( is_array( $state ) && 'running' === ( $state['status'] ?? '' ) ) {
			$this->maybeRestart( $state );
			return;
		}

		global $wpdb;
		$renamedAny = $wpdb->get_var( "SELECT 1 FROM $wpdb->postmeta WHERE meta_key = '_old_wp_attachment_metadata' LIMIT 1" );
		if ( ! $renamedAny ) {
			update_option( self::STATE, array( 'status' => 'done', 'reason' => 'no renames on this site', 'finished' => time() ), true );
			return;
		}

		if ( ! as_next_scheduled_action( self::HOOK, array(), 'imageseo' ) && ! as_schedule_single_action( time() + 60, self::HOOK, array(), 'imageseo' ) ) {
			return; // Action Scheduler not ready: try again on a later request.
		}

		update_option(
			self::STATE,
			array(
				'status'   => 'running',
				'mode'     => self::mode(),
				'table'    => 'postmeta',
				'after'    => 0,
				'batch'    => self::BATCH,
				'scanned'  => 0,
				'repaired' => 0,
				'unproven' => 0,
				'skipped'  => 0,
				'started'  => time(),
				'touched'  => time(),
			),
			true
		);
	}

	/**
	 * A run makes progress at least every few minutes. If it has not for 15
	 * minutes (a batch hit a fatal error, timeout or memory limit, or the next
	 * batch was never scheduled), schedule it again. Rows already repaired are
	 * readable now, so going over them again changes nothing. A batch that
	 * keeps failing is made smaller each time; a single row that still fails
	 * is skipped and counted.
	 */
	private function maybeRestart( array $state ) {
		if ( ( time() - (int) ( $state['touched'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			return; // A batch is running right now.
		}

		$batch = (int) ( $state['batch'] ?? self::BATCH );
		if ( $batch > 1 ) {
			$state['batch'] = max( 1, intdiv( $batch, 4 ) );
		} else {
			$next = $this->nextCandidateId( $state );
			if ( $next ) {
				$state['after'] = $next;
				$state['skipped'] = (int) ( $state['skipped'] ?? 0 ) + 1;
			}
			$state['batch'] = self::BATCH;
		}
		$state['restarts'] = (int) ( $state['restarts'] ?? 0 ) + 1;
		$state['touched']  = time();

		if ( as_next_scheduled_action( self::HOOK, array(), 'imageseo' ) || as_schedule_single_action( time() + 30, self::HOOK, array(), 'imageseo' ) ) {
			update_option( self::STATE, $state, true );
		}
	}

	/** The id of the next row the batch query would read (used to skip one row). */
	private function nextCandidateId( array $state ) {
		global $wpdb;
		$uploadsPath = wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$q           = $this->tableParts( $state['table'] );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are ours.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT {$q['id']} FROM {$q['table']} WHERE {$q['id']} > %d AND ({$q['column']} LIKE 'a:%%' OR {$q['column']} LIKE 'O:%%' OR {$q['column']} LIKE 's:%%') AND {$q['column']} LIKE %s ORDER BY {$q['id']} LIMIT 1", (int) $state['after'], '%' . $wpdb->esc_like( (string) $uploadsPath . '/' ) . '%' ) );
	}

	private function tableParts( $table ) {
		global $wpdb;
		$isPosts = 'posts' === $table;
		return array(
			'isPosts' => $isPosts,
			'table'   => $isPosts ? $wpdb->posts : $wpdb->postmeta,
			'id'      => $isPosts ? 'ID' : 'meta_id',
			'column'  => $isPosts ? 'post_content' : 'meta_value',
			'owner'   => $isPosts ? 'ID' : 'post_id',
			'label'   => $isPosts ? 'post_type' : 'meta_key',
		);
	}

	public function runBatch() {
		global $wpdb;

		$state = get_option( self::STATE );
		if ( 'off' === self::mode() || ! is_array( $state ) || 'running' !== ( $state['status'] ?? '' ) ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		$state['touched'] = time();
		$log              = array();
		$batch            = max( 1, (int) ( $state['batch'] ?? self::BATCH ) );

		$uploadsPath = wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		if ( ! $uploadsPath ) {
			$this->finish( $state, 'no uploads path' );
			delete_transient( self::LOCK );
			return;
		}

		$q       = $this->tableParts( $state['table'] );
		$isPosts = $q['isPosts'];
		$table   = $q['table'];
		$id      = $q['id'];
		$column  = $q['column'];
		$owner   = $q['owner'];
		$label   = $q['label'];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are ours.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $id AS id, $owner AS post_id, $label AS label, $column AS value FROM $table WHERE $id > %d AND ($column LIKE 'a:%%' OR $column LIKE 'O:%%' OR $column LIKE 's:%%') AND $column LIKE %s ORDER BY $id LIMIT %d", (int) $state['after'], '%' . $wpdb->esc_like( $uploadsPath . '/' ) . '%', $batch ) );

		foreach ( $rows as $row ) {
			$state['after'] = (int) $row->id;
			$state['scanned']++;

			$result = $this->repairValue( $row->value, array( $this, 'mapFor' ), $uploadsPath );
			if ( null === $result ) {
				continue; // Readable, or contains none of our new names.
			}
			if ( false === $result['value'] ) {
				$state['unproven']++;
				$log[] = $this->logEntry( $state['table'], $row, 'unproven', array() );
				continue;
			}
			if ( 'repair' !== self::mode() ) {
				$state['repaired']++;
				$log[] = $this->logEntry( $state['table'], $row, 'would-repair', $result['pairs'] );
				continue;
			}

			// Keep the broken value (no backup, no repair), then write only if the
			// row did not change meanwhile.
			$backupKey = 'imageseo_srb_' . $state['table'] . '_' . $row->id;
			$added     = add_option( $backupKey, array( 'before' => $row->value, 'after' => md5( $result['value'] ) ), '', false );
			$kept      = get_option( $backupKey );
			if ( ! $added && ( ! is_array( $kept ) || ( $kept['before'] ?? null ) !== $row->value ) ) {
				$state['unproven']++;
				$log[] = $this->logEntry( $state['table'], $row, 'no-backup-skipped', array() );
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$written = $wpdb->query( $wpdb->prepare( "UPDATE $table SET $column = %s WHERE $id = %d AND BINARY $column = %s", $result['value'], $row->id, $row->value ) );
			if ( $written ) {
				$state['repaired']++;
				SafeReplace::clearCache( $isPosts, (int) $row->post_id );
				$log[] = $this->logEntry( $state['table'], $row, 'repaired', $result['pairs'], md5( $result['value'] ) );
			} elseif ( $added ) {
				delete_option( $backupKey );
			}
		}

		$this->saveLog( $log );

		if ( count( $rows ) < $batch ) {
			if ( 'postmeta' === $state['table'] ) {
				$state['table'] = 'posts';
				$state['after'] = 0;
			} else {
				$this->finish( $state, '' );
				return;
			}
		}

		update_option( self::STATE, $state, true );
		delete_transient( self::LOCK );
		as_schedule_single_action( time() + 5, self::HOOK, array(), 'imageseo' );
	}

	/**
	 * null: nothing to do. array('value' => false): broken and holds one of our
	 * new names, but we cannot prove we broke it. Otherwise the repaired value.
	 */
	public function repairValue( $value, $map, $uploadsPath ) {
		if ( ! is_serialized( $value ) || SafeReplace::unpack( $value )['ok'] ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		if ( false !== @unserialize( $value, array( 'allowed_classes' => false ) ) ) {
			return null; // Readable, just not something we change (objects etc.).
		}

		$prefix = $uploadsPath . '/';
		if ( ! preg_match_all( '#' . preg_quote( $prefix, '#' ) . '([^"\'\s<>\\\\]+?\.(?:jpe?g|png|webp|gif))(?![A-Za-z0-9_.-])#i', $value, $found ) ) {
			return null;
		}

		if ( is_callable( $map ) ) {
			$map = call_user_func( $map, array_unique( $found[1] ) );
		}
		$back = array();
		$fwd  = array();
		foreach ( array_unique( $found[1] ) as $path ) {
			if ( isset( $map[ $path ] ) ) {
				$back[ $prefix . $path ]          = $prefix . $map[ $path ];
				$fwd[ $prefix . $map[ $path ] ]   = $prefix . $path;
			}
		}
		if ( ! $back ) {
			return null;
		}
		// Two new names that map to one old name, or an old name already present
		// in the row (another site's copy, or another image that had that name):
		// putting names back and forward again could change the wrong address.
		if ( count( array_unique( $back ) ) !== count( $back ) ) {
			return array( 'value' => false );
		}
		foreach ( $back as $oldFull ) {
			if ( false !== strpos( $value, $oldFull ) ) {
				return array( 'value' => false );
			}
		}

		// Proof: with the old names back, the value must be readable exactly.
		$restored = strtr( $value, $back );
		if ( ! SafeReplace::unpack( $restored )['ok'] ) {
			return array( 'value' => false );
		}

		$repaired = SafeReplace::replaceInValue( $restored, $fwd );
		if ( null === $repaired || ! SafeReplace::unpack( $repaired )['ok'] ) {
			return array( 'value' => false );
		}

		return array( 'value' => $repaired, 'pairs' => $back );
	}

	/**
	 * new relative path => old relative path, for the given new paths only,
	 * from the record each rename saved (_old_wp_attachment_metadata = the
	 * metadata before the last rename). Only rows that are unreadable reach
	 * this, so it runs rarely; nothing is cached between batches.
	 */
	public function mapFor( array $paths ) {
		global $wpdb;

		$ids = array();
		foreach ( $paths as $path ) {
			// The attachment's main file shares the name before the size suffix.
			$stem = preg_replace( '/(-\d+x\d+)?\.(jpe?g|png|webp|gif)$/i', '', $path );
			$stem = preg_replace( '/-scaled$/', '', $stem );
			if ( '' === $stem ) {
				continue;
			}
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 20", $wpdb->esc_like( $stem ) . '%' ) ) as $id ) {
				$ids[ (int) $id ] = true;
			}
		}

		$map = array();
		foreach ( array_keys( $ids ) as $attachmentId ) {
			$old = get_post_meta( $attachmentId, '_old_wp_attachment_metadata', true );
			$now = get_post_meta( $attachmentId, '_wp_attachment_metadata', true );
			if ( empty( $old['file'] ) || empty( $now['file'] ) ) {
				continue;
			}
			$oldDir = dirname( $old['file'] );
			$nowDir = dirname( $now['file'] );
			$oldDir = '.' === $oldDir ? '' : $oldDir . '/';
			$nowDir = '.' === $nowDir ? '' : $nowDir . '/';

			$pairs = array( $old['file'] => $now['file'] );
			foreach ( (array) ( $old['sizes'] ?? array() ) as $size => $data ) {
				if ( ! empty( $data['file'] ) && ! empty( $now['sizes'][ $size ]['file'] ) ) {
					$pairs[ $oldDir . $data['file'] ] = $nowDir . $now['sizes'][ $size ]['file'];
				}
			}
			foreach ( $pairs as $oldPath => $newPath ) {
				if ( $oldPath !== $newPath ) {
					// A name renamed to by two attachments cannot be told apart: drop it.
					$map[ $newPath ] = array_key_exists( $newPath, $map ) && $map[ $newPath ] !== $oldPath ? null : $oldPath;
				}
			}
		}

		return array_filter( $map );
	}

	private function logEntry( $table, $row, $what, array $pairs, $afterHash = '' ) {
		return array(
			'after'   => $afterHash,
			'time'    => time(),
			'result'  => $what,
			'table'   => $table,
			'id'      => (int) $row->id,
			'post_id' => (int) $row->post_id,
			'label'   => (string) $row->label,
			'names'   => array_values( $pairs ),
		);
	}

	/**
	 * The list shown to admins: at most MAXLOG entries, repaired ones first
	 * (they can be restored). Exact counts are kept in the state, and each
	 * repaired row's backup is self-contained, so nothing depends on the list.
	 */
	private function saveLog( array $entries ) {
		if ( ! $entries ) {
			return;
		}
		$log = get_option( self::LOG, array() );
		foreach ( $entries as $entry ) {
			if ( count( $log ) < self::MAXLOG ) {
				$log[] = $entry;
				continue;
			}
			if ( 'repaired' !== $entry['result'] ) {
				continue;
			}
			// Full: a repaired entry replaces the oldest entry that is not a repair.
			foreach ( $log as $i => $old ) {
				if ( 'repaired' !== ( $old['result'] ?? '' ) ) {
					unset( $log[ $i ] );
					$log[] = $entry;
					break;
				}
			}
		}
		update_option( self::LOG, array_values( $log ), false );
	}

	/**
	 * Put a repaired row back to its backup (the value before the repair).
	 * Only when the row still holds exactly what the repair wrote, so later
	 * edits are never overwritten. The backup is kept.
	 *
	 * @return string restored | already | changed | missing | failed
	 */
	public static function restore( $table, $id ) {
		global $wpdb;

		$id = (int) $id;
		if ( ! in_array( $table, array( 'postmeta', 'posts' ), true ) ) {
			return 'missing';
		}
		$key    = 'imageseo_srb_' . $table . '_' . $id;
		$backup = get_option( $key, null );
		if ( ! is_array( $backup ) || ! isset( $backup['before'], $backup['after'] ) ) {
			return 'missing';
		}
		if ( ! empty( $backup['restored'] ) ) {
			return 'already';
		}

		$isPosts = 'posts' === $table;
		$tbl     = $isPosts ? $wpdb->posts : $wpdb->postmeta;
		$idCol   = $isPosts ? 'ID' : 'meta_id';
		$col     = $isPosts ? 'post_content' : 'meta_value';
		$owner   = $isPosts ? 'ID' : 'post_id';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names are ours.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT $owner AS post_id, $col AS value FROM $tbl WHERE $idCol = %d", $id ) );
		if ( ! $row ) {
			return 'missing';
		}
		if ( md5( $row->value ) !== $backup['after'] ) {
			return 'changed';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$written = $wpdb->query( $wpdb->prepare( "UPDATE $tbl SET $col = %s WHERE $idCol = %d AND BINARY $col = %s", $backup['before'], $id, $row->value ) );
		if ( false === $written ) {
			return 'failed';
		}
		if ( ! $written ) {
			return 'changed';
		}
		SafeReplace::clearCache( $isPosts, (int) $row->post_id );

		// The backup stays; it is marked so the same restore is not offered again.
		$backup['restored'] = time();
		update_option( $key, $backup, false );

		$log = get_option( self::LOG, array() );
		foreach ( $log as $i => $entry ) {
			if ( ( $entry['table'] ?? '' ) === $table && (int) ( $entry['id'] ?? 0 ) === $id && 'repaired' === ( $entry['result'] ?? '' ) ) {
				$log[ $i ]['result']   = 'restored';
				$log[ $i ]['restored'] = time();
			}
		}
		update_option( self::LOG, $log, false );

		return 'restored';
	}

	private function finish( array $state, $reason ) {
		delete_transient( self::LOCK );
		$state['status']   = 'done';
		$state['finished'] = time();
		if ( $reason ) {
			$state['reason'] = $reason;
		}
		update_option( self::STATE, $state, true );
	}
}
