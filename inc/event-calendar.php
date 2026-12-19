<?php
/**
 * Blusiast — "Add to Calendar" for events
 * inc/event-calendar.php
 *
 *  - Google Calendar: pre-filled calendar.google.com link
 *  - Apple / Outlook: downloadable .ics file at  /?bl_ics=<event_id>
 *
 * Event times come from the free-text "Time" field (e.g. "9:00am – Close",
 * "10am - 6pm"). If a start time can't be read, the event is added as
 * all-day. If an end time can't be read, it defaults to 3 hours after start.
 */

if ( ! defined( 'ABSPATH' ) ) exit;


// ─────────────────────────────────────────
// 1. BUILD EVENT CALENDAR DATA
// ─────────────────────────────────────────

/** Parse a single time like "9am", "9:30 PM", "18:00". Returns "H:i" or ''. */
function blusiast_cal_parse_time( $str ) {
    $str = strtolower( trim( $str ) );
    $str = str_replace( '.', '', $str );            // "p.m." → "pm"
    if ( ! preg_match( '/^(\d{1,2})(?::(\d{2}))?\s*(am|pm|a|p)?$/', $str, $m ) ) return '';
    $h   = (int) $m[1];
    $min = isset( $m[2] ) && $m[2] !== '' ? (int) $m[2] : 0;
    $ap  = $m[3] ?? '';
    if ( $ap !== '' ) {
        if ( $h < 1 || $h > 12 ) return '';
        $is_pm = $ap[0] === 'p';
        if ( $h === 12 ) $h = $is_pm ? 12 : 0;
        elseif ( $is_pm ) $h += 12;
    }
    if ( $h > 23 || $min > 59 ) return '';
    return sprintf( '%02d:%02d', $h, $min );
}

/**
 * Everything needed to build calendar entries for an event, or null if the
 * event has no date.
 */
function blusiast_event_calendar_data( $event_id ) {
    $get   = function ( $key ) use ( $event_id ) {
        return function_exists( 'get_field' ) ? get_field( $key, $event_id ) : get_post_meta( $event_id, $key, true );
    };
    $start_date = $get( 'event_date' );
    if ( ! $start_date ) return null;

    $start_date = date( 'Y-m-d', strtotime( $start_date ) );
    $end_date   = $get( 'event_end_date' ) ? date( 'Y-m-d', strtotime( $get( 'event_end_date' ) ) ) : $start_date;
    if ( $end_date < $start_date ) $end_date = $start_date;

    // Split "9:00am – 6pm" / "10am to Close" into start + end parts
    $time_text  = (string) $get( 'event_time' );
    $parts      = preg_split( '/\s*(?:–|—|-|\bto\b)\s*/iu', trim( $time_text ), 2 );
    $start_time = blusiast_cal_parse_time( $parts[0] ?? '' );
    $end_time   = $start_time ? blusiast_cal_parse_time( $parts[1] ?? '' ) : '';

    $tz     = wp_timezone();
    $all_day = ! $start_time;

    if ( $all_day ) {
        $start = new DateTime( $start_date, $tz );
        $end   = ( new DateTime( $end_date, $tz ) )->modify( '+1 day' ); // all-day end is exclusive
    } else {
        $start = new DateTime( "$start_date $start_time", $tz );
        if ( $end_time ) {
            $end = new DateTime( "$end_date $end_time", $tz );
            if ( $end <= $start ) $end->modify( '+1 day' ); // e.g. "8pm – 1am"
        } else {
            $end = ( clone $start )->modify( '+3 hours' );
            if ( $end_date !== $start_date ) $end = new DateTime( "$end_date $start_time", $tz );
        }
    }

    $url     = get_permalink( $event_id );
    $excerpt = wp_strip_all_tags( get_the_excerpt( $event_id ) );
    $details = trim( ( $excerpt ? $excerpt . "\n\n" : '' )
             . ( $time_text ? 'Time: ' . $time_text . "\n" : '' )
             . 'Event details: ' . $url );

    return [
        'id'       => (int) $event_id,
        'title'    => html_entity_decode( get_the_title( $event_id ), ENT_QUOTES, 'UTF-8' ),
        'location' => (string) $get( 'event_location' ),
        'details'  => $details,
        'url'      => $url,
        'all_day'  => $all_day,
        'start'    => $start,
        'end'      => $end,
    ];
}


// ─────────────────────────────────────────
// 2. GOOGLE CALENDAR LINK
// ─────────────────────────────────────────

function blusiast_google_calendar_url( $event_id ) {
    $d = blusiast_event_calendar_data( $event_id );
    if ( ! $d ) return '';

    if ( $d['all_day'] ) {
        $dates = $d['start']->format( 'Ymd' ) . '/' . $d['end']->format( 'Ymd' );
    } else {
        $utc   = new DateTimeZone( 'UTC' );
        $dates = ( clone $d['start'] )->setTimezone( $utc )->format( 'Ymd\THis\Z' ) . '/'
               . ( clone $d['end'] )->setTimezone( $utc )->format( 'Ymd\THis\Z' );
    }

    return 'https://calendar.google.com/calendar/render?' . http_build_query( [
        'action'   => 'TEMPLATE',
        'text'     => $d['title'],
        'dates'    => $dates,
        'details'  => $d['details'],
        'location' => $d['location'],
    ], '', '&', PHP_QUERY_RFC3986 );
}


// ─────────────────────────────────────────
// 3. .ICS FILE (Apple Calendar / Outlook)
// ─────────────────────────────────────────

function blusiast_ics_url( $event_id ) {
    return add_query_arg( 'bl_ics', (int) $event_id, home_url( '/' ) );
}

function blusiast_ics_escape( $text ) {
    $text = str_replace( [ '\\', ';', ',' ], [ '\\\\', '\;', '\,' ], $text );
    return str_replace( [ "\r\n", "\n", "\r" ], '\n', $text );
}

/** Fold lines longer than 75 octets per RFC 5545. */
function blusiast_ics_fold( $line ) {
    $out = '';
    while ( strlen( $line ) > 75 ) {
        $cut = 75;
        // don't split a multi-byte UTF-8 character
        while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) $cut--;
        $out  .= substr( $line, 0, $cut ) . "\r\n ";
        $line  = substr( $line, $cut );
    }
    return $out . $line;
}

add_action( 'template_redirect', 'blusiast_serve_ics' );

function blusiast_serve_ics() {
    if ( empty( $_GET['bl_ics'] ) ) return;

    $event_id = absint( $_GET['bl_ics'] );
    $post     = get_post( $event_id );
    if ( ! $post || $post->post_type !== 'bl_event' || $post->post_status !== 'publish' ) return;

    $d = blusiast_event_calendar_data( $event_id );
    if ( ! $d ) return;

    $utc = new DateTimeZone( 'UTC' );
    if ( $d['all_day'] ) {
        $dtstart = 'DTSTART;VALUE=DATE:' . $d['start']->format( 'Ymd' );
        $dtend   = 'DTEND;VALUE=DATE:'   . $d['end']->format( 'Ymd' );
    } else {
        $dtstart = 'DTSTART:' . ( clone $d['start'] )->setTimezone( $utc )->format( 'Ymd\THis\Z' );
        $dtend   = 'DTEND:'   . ( clone $d['end'] )->setTimezone( $utc )->format( 'Ymd\THis\Z' );
    }

    $host  = wp_parse_url( home_url(), PHP_URL_HOST );
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//Blusiast//Events//EN',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:bl-event-' . $d['id'] . '@' . $host,
        'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
        $dtstart,
        $dtend,
        'SUMMARY:' . blusiast_ics_escape( $d['title'] ),
        'DESCRIPTION:' . blusiast_ics_escape( $d['details'] ),
        'LOCATION:' . blusiast_ics_escape( $d['location'] ),
        'URL:' . $d['url'],
        'END:VEVENT',
        'END:VCALENDAR',
    ];

    $filename = sanitize_title( $d['title'] ) ?: 'blusiast-event';

    nocache_headers();
    header( 'Content-Type: text/calendar; charset=utf-8' );
    header( 'Content-Disposition: inline; filename="' . $filename . '.ics"' );
    echo implode( "\r\n", array_map( 'blusiast_ics_fold', $lines ) ) . "\r\n";
    exit;
}


// ─────────────────────────────────────────
// 4. BUTTON (dropdown — no JS needed)
// ─────────────────────────────────────────

function blusiast_add_to_calendar_button( $event_id, $args = [] ) {
    $args = wp_parse_args( $args, [ 'class' => '', 'align' => 'left', 'up' => false ] );
    if ( $args['up'] ) $args['class'] .= ' bl-cal--up';
    $google = blusiast_google_calendar_url( $event_id );
    if ( ! $google ) return; // no date set yet

    static $css_done = false;
    if ( ! $css_done ) {
        $css_done = true;
        ?>
        <style>
        .bl-cal{position:relative;display:inline-block;}
        .bl-cal > summary{list-style:none;cursor:pointer;background:transparent;border:1px solid var(--surface-3,#333);color:var(--white,#fff);gap:6px;}
        .bl-cal > summary::-webkit-details-marker{display:none;}
        .bl-cal > summary:hover,.bl-cal[open] > summary{border-color:var(--red,#c00);}
        .bl-cal__menu{position:absolute;top:calc(100% + 6px);left:0;z-index:50;min-width:210px;background:var(--surface-1,#111);border:1px solid var(--surface-3,#333);border-radius:10px;padding:6px;box-shadow:0 10px 30px rgba(0,0,0,.5);text-align:left;}
        .bl-cal--right .bl-cal__menu{left:auto;right:0;}
        .bl-cal--center .bl-cal__menu{left:50%;transform:translateX(-50%);}
        .bl-cal--up .bl-cal__menu{top:auto;bottom:calc(100% + 6px);}
        .event-card:has(.bl-cal[open]){overflow:visible;}
        .bl-cal__menu a{display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:6px;color:var(--white,#fff);font-size:14px;font-weight:600;text-decoration:none;}
        .bl-cal__menu a:hover{background:var(--surface-2,#1a1a1a);}
        </style>
        <script>
        document.addEventListener('click', function(e){
            document.querySelectorAll('details.bl-cal[open]').forEach(function(d){
                if (!d.contains(e.target) || e.target.closest('.bl-cal__menu a')) d.removeAttribute('open');
            });
        });
        </script>
        <?php
    }
    ?>
    <details class="bl-cal bl-cal--<?php echo esc_attr( $args['align'] ); ?> <?php echo esc_attr( $args['class'] ); ?>">
        <summary class="bl-btn bl-btn--sm"><span aria-hidden="true">📅</span> Add to Calendar</summary>
        <div class="bl-cal__menu">
            <a href="<?php echo esc_url( blusiast_ics_url( $event_id ) ); ?>">🍎 Apple Calendar</a>
            <a href="<?php echo esc_url( $google ); ?>" target="_blank" rel="noopener">📆 Google Calendar</a>
            <a href="<?php echo esc_url( blusiast_ics_url( $event_id ) ); ?>">✉️ Outlook / Other (.ics)</a>
        </div>
    </details>
    <?php
}
