<?php
/**
 * "Follow Business Hours": a lighting schedule whose times come from the access control system's
 * opening hours (GET {access_control_url}/wp-json/fsbhoa/v1/business-hours, X-API-KEY = access
 * control API key from Settings > Lighting Control). The access control plugin is never called
 * directly: only over HTTP, so the two plugins don't depend on each other.
 *
 * Per schedule (option fsbhoa_lighting_business_hours): before = minutes on before opening,
 * after = minutes on after closing. The Go service re-reads /full-config every night at 3 AM, so
 * the next 7 days are filled in each time (one span per day, its own weekday bit).
 * If access control can't be reached: the last good answer (option ..._cache) for the days it
 * still covers; any other day uses the schedule's own fixed spans for that weekday.
 * Claude for dkeen, 2026-12-28.
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

const FSBHOA_LIGHTING_BH_OPTION = 'fsbhoa_lighting_business_hours';
const FSBHOA_LIGHTING_BH_CACHE  = 'fsbhoa_lighting_business_hours_cache';

/** [ schedule_id => [ 'before' => min, 'after' => min ], ... ] */
function fsbhoa_lighting_bh_settings() {
    $s = get_option( FSBHOA_LIGHTING_BH_OPTION, array() );
    return is_array( $s ) ? $s : array();
}

function fsbhoa_lighting_bh_save( $schedule_id, $follow, $before, $after ) {
    $s = fsbhoa_lighting_bh_settings();
    if ( $follow ) {
        $s[ (int) $schedule_id ] = array( 'before' => max( 0, min( 240, (int) $before ) ), 'after' => max( 0, min( 240, (int) $after ) ) );
    } else {
        unset( $s[ (int) $schedule_id ] );
    }
    update_option( FSBHOA_LIGHTING_BH_OPTION, $s, false );
}

/**
 * Opening hours for the next $days days: [ 'source' => text, 'days' => [ date => [ [open, close], ... ] ] ],
 * or null when neither access control nor a saved copy can say anything.
 */
function fsbhoa_lighting_bh_fetch( $days = 7 ) {
    static $memo = null;
    if ( $memo !== null ) return $memo;
    $opts  = get_option( 'fsbhoa_lighting_settings', array() );
    $base  = $opts['access_control_url'] ?? '';
    $key   = $opts['access_control_api_key'] ?? '';
    $today = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );

    if ( $base && $key ) {
        $url = trailingslashit( $base ) . 'wp-json/fsbhoa/v1/business-hours?' . http_build_query( array( 'from' => $today, 'days' => $days ) );
        $res = wp_remote_get( $url, array( 'timeout' => 8, 'headers' => array( 'X-API-KEY' => $key ), 'sslverify' => false ) );
        $body = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
        if ( ! is_wp_error( $res ) && wp_remote_retrieve_response_code( $res ) === 200 && isset( $body['days'] ) && is_array( $body['days'] ) ) {
            $map = array();
            foreach ( $body['days'] as $d ) {
                if ( ! empty( $d['date'] ) && isset( $d['periods'] ) && is_array( $d['periods'] ) ) {
                    $map[ $d['date'] ] = array_map( fn( $p ) => array( (string) $p['open'], (string) $p['close'] ), $d['periods'] );
                }
            }
            update_option( FSBHOA_LIGHTING_BH_CACHE, array( 'fetched' => time(), 'days' => $map ), false );
            return $memo = array( 'source' => 'access control', 'days' => $map );
        }
        error_log( 'FSBHOA LIGHTING: business hours not available from access control: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res ) ) );
    }
    $cache = get_option( FSBHOA_LIGHTING_BH_CACHE, array() );
    if ( ! empty( $cache['days'] ) ) {
        $left = array_filter( $cache['days'], fn( $date ) => $date >= $today, ARRAY_FILTER_USE_KEY );
        if ( $left ) return $memo = array( 'source' => 'saved copy from ' . wp_date( 'Y-m-d H:i', $cache['fetched'] ), 'days' => $left );
    }
    return $memo = null;
}

/** "08:00" +/- minutes, kept inside the day (spans can't cross midnight). */
function fsbhoa_lighting_bh_shift( $hhmm, $minutes ) {
    [ $h, $m ] = array_map( 'intval', explode( ':', $hhmm ) );
    $t = max( 0, min( 23 * 60 + 59, $h * 60 + $m + $minutes ) );
    return sprintf( '%02d:%02d', intdiv( $t, 60 ), $t % 60 );
}

/**
 * Spans for the next 7 days. $fixed = the schedule's own spans (fallback per weekday).
 * Returns [ spans, source ].
 */
function fsbhoa_lighting_bh_spans( $schedule_id, array $fixed, $before, $after ) {
    $hours = fsbhoa_lighting_bh_fetch();
    $tz    = wp_timezone();
    $day   = new DateTimeImmutable( 'today', $tz );
    $spans = array();
    $used_fixed = false;
    for ( $i = 0; $i < 7; $i++, $day = $day->modify( '+1 day' ) ) {
        $date = $day->format( 'Y-m-d' );
        $wd   = strtolower( $day->format( 'D' ) );
        if ( $hours && array_key_exists( $date, $hours['days'] ) ) {
            foreach ( $hours['days'][ $date ] as [ $open, $close ] ) {
                $on  = $open === '00:00' ? '00:00' : fsbhoa_lighting_bh_shift( $open, -$before );
                $off = $close === '24:00' ? '23:59' : fsbhoa_lighting_bh_shift( $close, $after );
                if ( $on < $off ) {
                    $spans[] = array( 'id' => 0, 'schedule_id' => (int) $schedule_id, 'days_of_week' => array( $wd ),
                        'on_trigger' => 'TIME', 'on_time' => $on, 'off_trigger' => 'TIME', 'off_time' => $off );
                }
            }
        } else {
            foreach ( $fixed as $f ) {
                if ( in_array( $wd, (array) $f['days_of_week'], true ) ) {
                    $spans[] = array_merge( $f, array( 'days_of_week' => array( $wd ) ) );
                    $used_fixed = true;
                }
            }
        }
    }
    if ( count( $spans ) > 14 ) {
        error_log( 'FSBHOA LIGHTING: business hours schedule ' . $schedule_id . ' needs ' . count( $spans ) . ' spans; the PLC holds 14, the rest are dropped.' );
    }
    $source = $hours ? $hours['source'] . ( $used_fixed ? ' (fixed times for days it does not cover)' : '' ) : 'fixed times (access control not reachable)';
    return array( $spans, $source );
}

/** Replaces the spans of "Follow Business Hours" schedules in the /full-config data. */
function fsbhoa_lighting_bh_apply( array $schedules ) {
    $settings = fsbhoa_lighting_bh_settings();
    foreach ( $schedules as &$s ) {
        if ( ! isset( $settings[ $s['id'] ] ) ) continue;
        $cfg = $settings[ $s['id'] ];
        [ $spans, $source ] = fsbhoa_lighting_bh_spans( $s['id'], $s['spans'], $cfg['before'], $cfg['after'] );
        $s['spans'] = $spans;
        $s['business_hours'] = array( 'before' => $cfg['before'], 'after' => $cfg['after'], 'source' => $source );
    }
    return $schedules;
}
