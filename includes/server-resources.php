<?php
/**
 * Aggregate diagnostics for the bound administrator status surfaces.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * Keep unavailable denominators distinct from an empty allocation.
 *
 * @param int|null $used Occupied units.
 * @param int|null $total Capacity.
 */
function percent( ?int $used, ?int $total ): ?float {
	return null !== $used && $total > 0 ? round( 100 * $used / $total, 2 ) : null;
}

/**
 * Only accept these kernel counters, reported in KiB.
 *
 * @param string $text Linux memory accounting.
 */
function server( string $text ): array {
	$values = array();
	foreach ( array( 'MemTotal', 'MemAvailable', 'MemFree', 'SwapTotal', 'SwapFree' ) as $name ) {
		$values[ $name ] = preg_match( '/^' . $name . ':[ \t]+([0-9]{1,15})[ \t]+kB$/m', $text, $match ) ? (int) $match[1] * 1024 : null;
	}
	$result = array( 'free_bytes' => $values['MemFree'] );
	foreach ( array(
		'ram'  => 'MemAvailable',
		'swap' => 'SwapFree',
	) as $key => $field ) {
		$total                               = $values[ 'ram' === $key ? 'MemTotal' : 'SwapTotal' ];
		$free                                = $values[ $field ];
		$used                                = null !== $free && null !== $total && $free <= $total ? $total - $free : null;
		$result[ $key . '_total_bytes' ]     = $total;
		$result[ $key . '_available_bytes' ] = $free;
		$result[ $key . '_used_bytes' ]      = $used;
		$result[ $key . '_percent' ]         = percent( $used, $total );
	}
	return $result;
}

/**
 * Select numeric aggregates only, even if the provider supplies file details.
 *
 * @param array $raw PHP status aggregates.
 */
function cache( array $raw ): array {
	$stats   = $raw['opcache_statistics'] ?? array();
	$memory  = $raw['memory_usage'] ?? array();
	$strings = $raw['interned_strings_usage'] ?? array();
	$result  = array();
	foreach ( array( 'opcache_enabled', 'cache_full', 'restart_pending', 'restart_in_progress' ) as $key ) {
		$result[ $key ] = is_bool( $raw[ $key ] ?? null ) ? $raw[ $key ] : null;
	}
	foreach ( array( 'start_time', 'last_restart_time', 'oom_restarts', 'hash_restarts', 'manual_restarts', 'hits', 'misses', 'blacklist_misses', 'num_cached_scripts', 'num_cached_keys', 'max_cached_keys' ) as $key ) {
		$result[ $key ] = is_int( $stats[ $key ] ?? null ) ? $stats[ $key ] : null;
	}
	foreach ( array( 'used', 'free', 'wasted' ) as $key ) {
		$result[ $key . '_bytes' ] = $memory[ $key . '_memory' ] ?? null;
	}
	$total                         = isset( $memory['used_memory'], $memory['free_memory'], $memory['wasted_memory'] ) ? array_sum( array( $result['used_bytes'], $result['free_bytes'], $result['wasted_bytes'] ) ) : null;
	$result['total_bytes']         = $total;
	$result['memory_percent']      = percent( null === $total ? null : $total - $result['free_bytes'], $total );
	$result['wasted_percent']      = percent( $result['wasted_bytes'], $total );
	$result['keys_percent']        = percent( $result['num_cached_keys'], $result['max_cached_keys'] );
	$result['strings_total_bytes'] = $strings['buffer_size'] ?? null;
	$result['strings_used_bytes']  = $strings['used_memory'] ?? null;
	$result['strings_free_bytes']  = $strings['free_memory'] ?? null;
	$result['strings_count']       = $strings['number_of_strings'] ?? null;
	$result['strings_percent']     = percent( $result['strings_used_bytes'], $result['strings_total_bytes'] );
	$requests                      = isset( $stats['hits'], $stats['misses'] ) ? $stats['hits'] + $stats['misses'] : null;
	$result['hit_percent']         = percent( $result['hits'], $requests );
	$result['miss_percent']        = percent( $result['misses'], $requests );
	return $result;
}

/**
 * Evaluate each capacity separately. Historical restarts alone do not indicate current pressure.
 *
 * @param string $scope Diagnostic group.
 * @param array  $metrics Selected readings.
 */
function assess( string $scope, array $metrics ): array {
	$warnings = array();
	foreach ( array( 'ram', 'swap', 'memory', 'keys', 'strings', 'peak' ) as $name ) {
		$value = $metrics[ $name . '_percent' ] ?? null;
		if ( $value >= 85 ) {
			$warnings[ $scope . '_' . $name . '_high' ] = $value >= 95 ? 'critical' : 'warning';
		}
	}
	foreach ( array( 'cache_full', 'restart_pending', 'restart_in_progress' ) as $flag ) {
		if ( ! empty( $metrics[ $flag ] ) ) {
			$warnings[ 'opcache_' . $flag ] = 'critical';
		}
	}
	if ( ( $metrics['hits'] ?? 0 ) + ( $metrics['misses'] ?? 0 ) >= 1000 && ( $metrics['hit_percent'] ?? 100 ) < 90 ) {
		$warnings['opcache_hit_rate_low'] = 'warning';
	}
	if ( false === ( $metrics['opcache_enabled'] ?? null ) ) {
		$warnings['opcache_disabled'] = 'warning';
	}
	$missing = array_keys( $metrics, null, true );
	$state   = count( $metrics ) === count( $missing ) ? 'unavailable' : ( $missing ? 'partial' : 'available' );
	return array(
		'state'       => $state,
		'health'      => $warnings ? ( in_array( 'critical', $warnings, true ) ? 'critical' : 'warning' ) : ( $missing ? $state : 'ok' ),
		'warnings'    => $warnings,
		'unavailable' => $missing,
		'metrics'     => $metrics,
	);
}

/** No script list, configuration dump, shell, remote call or persisted samples. */
function snapshot(): array {
	$text = '';
	$raw  = false;
	// Avoid probing paths outside the host's permitted roots.
	$roots = (string) ini_get( 'open_basedir' );
	if ( 'Linux' === PHP_OS && ( '' === $roots || array_intersect( array( '/', '/proc', '/proc/', '/proc/meminfo' ), explode( PATH_SEPARATOR, $roots ) ) ) ) {
		try {
			$text = ( new \SplFileObject( '/proc/meminfo', 'r' ) )->fread( 16384 );
		} catch ( \RuntimeException $exception ) {
			$text = '';
		}
	}
	$prefix = (string) ini_get( 'opcache.restrict_api' );
	if ( function_exists( 'opcache_get_status' ) && ( '' === $prefix || str_starts_with( get_included_files()[0] ?? '', $prefix ) ) ) {
		$raw = opcache_get_status( false );
	}
	$opcache = cache( false === $raw ? array() : $raw );
	foreach ( array( 'max_accelerated_files', 'memory_consumption', 'interned_strings_buffer' ) as $key ) {
		$value                           = ini_get( 'opcache.' . $key );
		$opcache[ 'configured_' . $key ] = is_numeric( $value ) ? (int) $value : null;
	}
	$limit    = ini_get( 'memory_limit' );
	$bytes    = ini_parse_quantity( $limit );
	$used     = memory_get_usage( true );
	$peak     = memory_get_peak_usage( true );
	$request  = array(
		'allocated_bytes'    => $used,
		'peak_bytes'         => $peak,
		'limit_bytes'        => $bytes,
		'current_percent'    => percent( $used, $bytes ),
		'peak_percent'       => percent( $peak, $bytes ),
		'wp_limit_bytes'     => defined( 'WP_MEMORY_LIMIT' ) ? ini_parse_quantity( (string) WP_MEMORY_LIMIT ) : null,
		'wp_max_limit_bytes' => defined( 'WP_MAX_MEMORY_LIMIT' ) ? ini_parse_quantity( (string) WP_MAX_MEMORY_LIMIT ) : null,
	);
	$instance = assess( 'opcache', $opcache );
	if ( ! $raw ) {
		$instance['reason'] = ! function_exists( 'opcache_get_status' ) ? 'api_unavailable' : ( ! ini_get( 'opcache.enable' ) || ( 'cli' === PHP_SAPI && ! ini_get( 'opcache.enable_cli' ) ) ? 'disabled' : 'status_unavailable' );
		if ( 'disabled' === $instance['reason'] ) {
			$instance['metrics']['opcache_enabled']   = false;
			$instance['unavailable']                  = array_values( array_diff( $instance['unavailable'], array( 'opcache_enabled' ) ) );
			$instance['warnings']['opcache_disabled'] = 'warning';
		}
		$instance['state']  = 'unavailable';
		$instance['health'] = 'unavailable';
	}
	return array(
		'sampled_at_utc' => gmdate( 'c' ),
		'server'         => assess( 'server', server( false === $text ? '' : $text ) ),
		'opcache'        => $instance,
		'request'        => assess( 'request', $request ),
	);
}

/**
 * Format raw measurements without losing the distinction between zero and missing.
 *
 * @param string $key Measurement name.
 * @param mixed  $value Selected reading.
 */
function display( string $key, mixed $value ): string {
	return match ( true ) {
		null === $value => 'Unavailable',
		is_bool( $value ) => $value ? 'Yes' : 'No',
		str_ends_with( $key, '_bytes' ) => -1 === $value ? 'Unlimited' : number_format( $value / 1048576, 2 ) . ' MiB',
		str_ends_with( $key, '_percent' ) => $value . '%',
		str_ends_with( $key, '_time' ) => $value ? gmdate( 'Y-m-d H:i:s', $value ) . ' UTC' : 'None recorded',
		default => number_format( $value ),
	};
}

/**
 * A normal administrator GET samples again without repeating a settings POST.
 *
 * @param array $sample Current aggregate snapshot.
 */
function render( array $sample ): void {
	$messages = array(
		'server_ram_high'             => 'Available RAM is low.',
		'server_swap_high'            => 'Swap space is running low.',
		'opcache_memory_high'         => 'OPcache memory is nearly exhausted.',
		'opcache_keys_high'           => 'Few key slots remain for new scripts.',
		'opcache_strings_high'        => 'The interned strings buffer has little room left.',
		'opcache_cache_full'          => 'PHP reports a full cache.',
		'opcache_hit_rate_low'        => 'The cumulative hit rate is low.',
		'opcache_restart_pending'     => 'A restart is pending.',
		'opcache_restart_in_progress' => 'A restart is in progress.',
		'opcache_disabled'            => 'OPcache is disabled.',
		'request_peak_high'           => 'Peak allocation is close to the PHP limit.',
	);
	$panels   = array(
		'server'  => array( 'Shared server', 'RAM includes reclaimable memory as available. The host view can span several sites or differ from your container allowance. Zero swap capacity means no swap is configured.', array( 'ram', 'swap' ) ),
		'opcache' => array( 'OPcache instance', 'Keys and interned strings can fill while memory remains free. Memory occupied includes wasted space. Compare hits and misses across samples with the same start and restart history. Other sites may share these counters.', array( 'memory', 'keys', 'strings', 'hit' ) ),
		'request' => array( 'This PHP request', 'Allocated memory and peak so far for this diagnostic request only. Percentages use the active PHP limit. WordPress limits are configuration targets.', array( 'current', 'peak' ) ),
	);
	echo '<section id="cwc-resources" aria-labelledby="cwc-resources-heading"><h2 id="cwc-resources-heading">Server Resources and OPcache</h2>';
	// A fragment-only navigation reuses the current document. Vary the query on every render.
	$refresh = admin_url( 'options-general.php?page=church-website-connector&cwc_refresh=' . random_int( 1, PHP_INT_MAX ) . '#cwc-resources' );
	echo '<p><a class="button" href="' . esc_url( $refresh ) . '">Refresh readings</a> ' . esc_html( $sample['sampled_at_utc'] ) . ' · Refresh reloads this page. Save any settings first.</p>';
	echo '<p>Capacity warnings begin at 85% and become critical at 95%. A hit rate below 90% after 1,000 lookups merits review. Missing readings can reflect hosting restrictions or an undefined percentage.</p>';
	echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:12px">';
	foreach ( $panels as $scope => list( $title, $description, $bars ) ) {
		$group  = $sample[ $scope ];
		$colour = match ( $group['health'] ) {
			'ok' => '#006b1b', 'critical' => '#b32d2e', default => '#805600',
		};
		echo '<div style="background:white;border:1px solid #c3c4c7;padding:16px;overflow-wrap:anywhere"><h3>' . esc_html( $title ) . '</h3>';
		echo '<strong style="color:' . esc_attr( $colour ) . '">' . esc_html( ucfirst( $group['health'] ) ) . '</strong>';
		echo '<p>' . esc_html( $description ) . '</p>';
		foreach ( $group['warnings'] as $code => $level ) {
			echo '<p><strong>' . esc_html( ucfirst( $level ) . ' — ' . $messages[ $code ] ) . '</strong></p>';
		}
		foreach ( $bars as $name ) {
			$key   = $name . '_percent';
			$value = $group['metrics'][ $key ];
			$label = match ( $name ) {
				'hit' => 'Hit rate', 'ram' => 'RAM', default => ucfirst( $name ) };
			echo '<p>' . esc_html( $label . ' · ' . display( $key, $value ) );
			if ( null !== $value ) {
				$code  = 'hit' === $name ? 'opcache_hit_rate_low' : $scope . '_' . $name . '_high';
				$level = $group['warnings'][ $code ] ?? 'ok';
				$fill  = match ( $level ) {
					'critical' => '#b32d2e', 'warning' => '#996800', default => '#006b1b',
				};
				$width = (string) min( 100, $value );
				echo '<span role="meter" aria-label="' . esc_attr( $title . ' ' . $label ) . '" aria-valuenow="' . esc_attr( $width ) . '" aria-valuetext="' . esc_attr( display( $key, $value ) . ' ' . $level ) . '" style="display:block;background:#e2e4e7;border-radius:4px;margin-top:5px;overflow:hidden"><span style="display:block;height:9px;background:' . esc_attr( $fill ) . ';width:' . esc_attr( $width ) . '%"></span></span>';
			}
			echo '</p>';
		}
		echo '<details><summary style="cursor:pointer">All readings</summary><dl>';
		foreach ( $group['metrics'] as $key => $value ) {
			$label = str_replace( array( '_bytes', '_' ), array( '', ' ' ), $key );
			$unit  = in_array( $key, array( 'configured_memory_consumption', 'configured_interned_strings_buffer' ), true ) ? ' (MiB)' : '';
			echo '<dt>' . esc_html( ucfirst( $label ) . $unit ) . '</dt><dd><strong>' . esc_html( display( $key, $value ) ) . '</strong></dd>';
		}
		echo '</dl></details></div>';
	}
	echo '</div></section>';
}
