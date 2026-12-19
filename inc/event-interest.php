<?php
/**
 * Blusiast — Event Interest ("Interested" / saved events)
 * inc/event-interest.php
 *
 * Lets logged-in members mark an event as "Interested". Saved events show
 * up in the member portal, and admins can see / email interested members
 * from the CRM.
 *
 * Table: {prefix}bl_event_interests
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'BL_INTEREST_DB_VERSION', '1.0' );


// ─────────────────────────────────────────
// 1. DB
// ─────────────────────────────────────────

add_action( 'after_switch_theme', 'blusiast_interest_install_db' );
add_action( 'init',               'blusiast_interest_install_db' );

function blusiast_interest_install_db() {
    if ( get_option( 'blusiast_interest_db_version' ) === BL_INTEREST_DB_VERSION ) return;

    global $wpdb;
    $table   = $wpdb->prefix . 'bl_event_interests';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table (
        id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        event_id    BIGINT UNSIGNED NOT NULL,
        wp_user_id  BIGINT UNSIGNED NOT NULL,
        member_id   BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY event_user (event_id,wp_user_id),
        KEY wp_user_id (wp_user_id)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta( $sql );

    update_option( 'blusiast_interest_db_version', BL_INTEREST_DB_VERSION );
}


// ─────────────────────────────────────────
// 2. HELPERS
// ─────────────────────────────────────────

function blusiast_is_interested( $event_id, $wp_user_id = 0 ) {
    $wp_user_id = $wp_user_id ?: get_current_user_id();
    if ( ! $wp_user_id ) return false;
    global $wpdb;
    return (bool) $wpdb->get_var( $wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}bl_event_interests WHERE event_id = %d AND wp_user_id = %d LIMIT 1",
        $event_id, $wp_user_id
    ) );
}

function blusiast_interest_count( $event_id ) {
    global $wpdb;
    return (int) $wpdb->get_var( $wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}bl_event_interests WHERE event_id = %d",
        $event_id
    ) );
}

/** Interest counts for every event, keyed by event_id. */
function blusiast_interest_counts_all() {
    global $wpdb;
    $rows = $wpdb->get_results(
        "SELECT event_id, COUNT(*) AS total FROM {$wpdb->prefix}bl_event_interests GROUP BY event_id"
    );
    $out = [];
    foreach ( (array) $rows as $r ) $out[ (int) $r->event_id ] = (int) $r->total;
    return $out;
}

/**
 * People interested in an event: first_name, last_name, email, created_at.
 * Uses the member record when there is one, otherwise the WP user.
 */
function blusiast_get_interested_people( $event_id ) {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        "SELECT i.created_at,
                COALESCE( NULLIF(m.first_name,''), um_f.meta_value, u.display_name ) AS first_name,
                COALESCE( NULLIF(m.last_name,''),  um_l.meta_value, '' )             AS last_name,
                COALESCE( m.email, u.user_email )                                    AS email
         FROM {$wpdb->prefix}bl_event_interests i
         LEFT JOIN {$wpdb->users} u     ON u.ID = i.wp_user_id
         LEFT JOIN {$wpdb->prefix}bl_members m ON m.email = u.user_email
         LEFT JOIN {$wpdb->usermeta} um_f ON um_f.user_id = i.wp_user_id AND um_f.meta_key = 'first_name'
         LEFT JOIN {$wpdb->usermeta} um_l ON um_l.user_id = i.wp_user_id AND um_l.meta_key = 'last_name'
         WHERE i.event_id = %d
         ORDER BY i.created_at DESC",
        $event_id
    ) );
}

/**
 * Upcoming events the current user saved (WP_Post objects, soonest first).
 * An event counts as upcoming until its end date (or start date) has passed.
 */
function blusiast_get_my_interested_events( $wp_user_id = 0 ) {
    $wp_user_id = $wp_user_id ?: get_current_user_id();
    if ( ! $wp_user_id ) return [];

    global $wpdb;
    $ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT event_id FROM {$wpdb->prefix}bl_event_interests WHERE wp_user_id = %d",
        $wp_user_id
    ) );
    if ( ! $ids ) return [];

    $events = get_posts( [
        'post_type'      => 'bl_event',
        'post_status'    => 'publish',
        'post__in'       => array_map( 'intval', $ids ),
        'posts_per_page' => -1,
        'meta_key'       => 'event_date',
        'orderby'        => 'meta_value',
        'order'          => 'ASC',
    ] );

    $today = current_time( 'Y-m-d' );
    return array_values( array_filter( $events, function ( $ev ) use ( $today ) {
        $start = function_exists( 'get_field' ) ? get_field( 'event_date',     $ev->ID ) : '';
        $end   = function_exists( 'get_field' ) ? get_field( 'event_end_date', $ev->ID ) : '';
        $last  = $end ?: $start;
        return ! $last || date( 'Y-m-d', strtotime( $last ) ) >= $today;
    } ) );
}


// ─────────────────────────────────────────
// 3. AJAX — TOGGLE INTEREST
// ─────────────────────────────────────────

add_action( 'wp_ajax_blusiast_toggle_interest', 'blusiast_toggle_interest' );

function blusiast_toggle_interest() {
    check_ajax_referer( 'blusiast_interest_nonce', 'nonce' );

    $event_id = absint( $_POST['event_id'] ?? 0 );
    $event    = $event_id ? get_post( $event_id ) : null;
    if ( ! $event || $event->post_type !== 'bl_event' || $event->post_status !== 'publish' ) {
        wp_send_json_error( [ 'message' => 'Event not found.' ], 404 );
    }

    blusiast_interest_install_db();

    global $wpdb;
    $table   = $wpdb->prefix . 'bl_event_interests';
    $user_id = get_current_user_id();

    if ( blusiast_is_interested( $event_id, $user_id ) ) {
        $wpdb->delete( $table, [ 'event_id' => $event_id, 'wp_user_id' => $user_id ], [ '%d', '%d' ] );
        $interested = false;
    } else {
        $member = function_exists( 'blusiast_get_or_create_member' ) ? blusiast_get_or_create_member() : null;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO $table (event_id, wp_user_id, member_id, created_at) VALUES (%d, %d, %d, %s)",
            $event_id, $user_id, $member ? (int) $member->id : 0, current_time( 'mysql' )
        ) );
        $interested = true;
    }

    wp_send_json_success( [
        'interested' => $interested,
        'count'      => blusiast_interest_count( $event_id ),
    ] );
}


// ─────────────────────────────────────────
// 4. FRONT-END BUTTON
// ─────────────────────────────────────────

/**
 * Echo the "Interested" button for an event.
 * Logged-out visitors get a link to sign in instead.
 *
 * @param int   $event_id
 * @param array $args {
 *     @type bool   $wrap        Wrap in a .bl-interest div (default true).
 *     @type bool   $show_count  Show "N members interested" (default true).
 *     @type string $style       Extra inline style for the wrapper.
 * }
 */
function blusiast_interest_button( $event_id, $args = [] ) {
    $args = wp_parse_args( $args, [ 'wrap' => true, 'show_count' => true, 'style' => '' ] );

    $count = $args['show_count'] ? blusiast_interest_count( $event_id ) : 0;
    $label_count = $count
        ? sprintf( _n( '%d member interested', '%d members interested', $count, 'blusiast' ), $count )
        : '';

    if ( $args['wrap'] ) {
        echo '<div class="bl-interest"' . ( $args['style'] ? ' style="' . esc_attr( $args['style'] ) . '"' : '' ) . '>';
    }

    if ( is_user_logged_in() ) {
        $on = blusiast_is_interested( $event_id );
        printf(
            '<button type="button" class="bl-btn bl-btn--sm bl-interest-btn%s" data-event-id="%d" aria-pressed="%s">'
            . '<span class="bl-interest-btn__icon" aria-hidden="true">%s</span> '
            . '<span class="bl-interest-btn__label">%s</span></button>',
            $on ? ' is-on' : '',
            (int) $event_id,
            $on ? 'true' : 'false',
            $on ? '★' : '☆',
            $on ? esc_html__( 'Interested', 'blusiast' ) : esc_html__( "I'm Interested", 'blusiast' )
        );
    } else {
        $login_url = function_exists( 'blusiast_portal_url' ) ? blusiast_portal_url( 'login' ) : wp_login_url( get_permalink( $event_id ) );
        printf(
            '<a href="%s" class="bl-btn bl-btn--sm bl-interest-btn" title="%s"><span class="bl-interest-btn__icon" aria-hidden="true">☆</span> %s</a>',
            esc_url( $login_url ),
            esc_attr__( 'Sign in to save this event to your dashboard', 'blusiast' ),
            esc_html__( "I'm Interested", 'blusiast' )
        );
    }

    if ( $args['show_count'] ) {
        printf(
            '<span class="bl-interest-count" data-event-id="%d"%s>%s</span>',
            (int) $event_id,
            $count ? '' : ' style="display:none;"',
            esc_html( $label_count )
        );
    }

    if ( $args['wrap'] ) echo '</div>';
}


// ─────────────────────────────────────────
// 5. FRONT-END CSS + JS (event pages + member portal)
// ─────────────────────────────────────────

add_action( 'wp_footer', 'blusiast_interest_assets' );

function blusiast_interest_assets() {
    if ( ! is_singular( 'bl_event' ) && ! is_page( 'member-portal' ) && ! is_post_type_archive( 'bl_event' ) ) return;
    ?>
    <style>
    .bl-interest{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:16px;}
    .bl-interest-btn{background:transparent;border:1px solid var(--surface-3,#333);color:var(--white,#fff);cursor:pointer;gap:6px;}
    .bl-interest-btn:hover{border-color:var(--red,#c00);}
    .bl-interest-btn.is-on{background:var(--red,#c00);border-color:var(--red,#c00);}
    .bl-interest-btn__icon{font-size:15px;line-height:1;}
    .bl-interest-btn[disabled]{opacity:.6;cursor:wait;}
    .bl-interest-count{font-size:13px;color:var(--gray-1,#888);}
    </style>
    <script>
    (function(){
        var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
        var nonce   = <?php echo wp_json_encode( wp_create_nonce( 'blusiast_interest_nonce' ) ); ?>;

        document.addEventListener('click', function(e){
            var btn = e.target.closest('button.bl-interest-btn');
            if (!btn) return;
            e.preventDefault();
            var eventId = btn.getAttribute('data-event-id');
            btn.disabled = true;

            var body = new URLSearchParams({ action:'blusiast_toggle_interest', nonce:nonce, event_id:eventId });
            fetch(ajaxUrl, { method:'POST', credentials:'same-origin', body:body })
                .then(function(r){ return r.json(); })
                .then(function(res){
                    btn.disabled = false;
                    if (!res || !res.success) { alert((res && res.data && res.data.message) || 'Something went wrong. Please try again.'); return; }

                    // Portal "Remove" buttons drop the whole row
                    var row = btn.closest('[data-interest-row]');
                    if (row && !res.data.interested) { row.remove(); return; }

                    // Update every button for this event on the page (e.g. hero + ticket box)
                    var on = res.data.interested;
                    document.querySelectorAll('button.bl-interest-btn[data-event-id="'+eventId+'"]').forEach(function(b){
                        if (b.closest('[data-interest-row]')) return;
                        b.classList.toggle('is-on', on);
                        b.setAttribute('aria-pressed', on ? 'true' : 'false');
                        var icon  = b.querySelector('.bl-interest-btn__icon');
                        var label = b.querySelector('.bl-interest-btn__label');
                        if (icon)  icon.textContent  = on ? '★' : '☆';
                        if (label) label.textContent = on ? 'Interested' : "I'm Interested";
                    });

                    document.querySelectorAll('.bl-interest-count[data-event-id="'+eventId+'"]').forEach(function(el){
                        var c = res.data.count;
                        el.textContent = c ? c + (c === 1 ? ' member interested' : ' members interested') : '';
                        el.style.display = c ? '' : 'none';
                    });
                })
                .catch(function(){ btn.disabled = false; alert('Something went wrong. Please try again.'); });
        });
    })();
    </script>
    <?php
}


// ─────────────────────────────────────────
// 6. MEMBER PORTAL — "Saved Events" card
// ─────────────────────────────────────────

/**
 * Echo the member's saved (interested) upcoming events as a portal card.
 *
 * @param int $limit  Max events to show (0 = all).
 */
function blusiast_portal_saved_events_card( $limit = 0 ) {
    $events = blusiast_get_my_interested_events();
    $total  = count( $events );
    if ( $limit ) $events = array_slice( $events, 0, $limit );
    ?>
    <div class="portal-card">
        <div class="portal-card__title"><span class="portal-card__title-dot"></span> Events I'm Interested In</div>
        <?php if ( $events ) : ?>
        <div class="portal-event-list">
            <?php foreach ( $events as $ev ) :
                $date  = function_exists( 'get_field' ) ? get_field( 'event_date',     $ev->ID ) : '';
                $loc   = function_exists( 'get_field' ) ? get_field( 'event_location', $ev->ID ) : '';
                $time  = function_exists( 'get_field' ) ? get_field( 'event_time',     $ev->ID ) : '';
                $soon  = function_exists( 'get_field' ) ? get_field( 'event_tickets_coming_soon', $ev->ID ) : false;
                $sold  = function_exists( 'get_field' ) ? get_field( 'event_sold_out',            $ev->ID ) : false;
                $fmt   = blusiast_format_event_date( $date );
            ?>
            <div class="portal-event-item" data-interest-row>
                <div class="portal-event-item__date">
                    <span class="portal-event-item__month"><?php echo esc_html( $fmt['month'] ?? '' ); ?></span>
                    <span class="portal-event-item__day"><?php echo esc_html( $fmt['day'] ?? 'TBD' ); ?></span>
                </div>
                <div class="portal-event-item__info">
                    <div class="portal-event-item__name"><a href="<?php echo esc_url( get_permalink( $ev->ID ) ); ?>" style="color:inherit;"><?php echo esc_html( $ev->post_title ); ?></a></div>
                    <div class="portal-event-item__meta">
                        <?php echo esc_html( implode( ' · ', array_filter( [ $loc, $time ] ) ) ); ?>
                    </div>
                    <div style="font-size:12px;margin-top:4px;color:<?php echo $sold ? 'var(--gray-1)' : ( $soon ? '#f5a623' : '#5cb85c' ); ?>;">
                        <?php echo $sold ? 'Sold out' : ( $soon ? 'Tickets coming soon' : 'Tickets available' ); ?>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-shrink:0;">
                    <a href="<?php echo esc_url( get_permalink( $ev->ID ) ); ?>" class="bl-btn bl-btn--primary bl-btn--sm">View</a>
                    <button type="button" class="bl-btn bl-btn--ghost bl-btn--sm bl-interest-btn" data-event-id="<?php echo (int) $ev->ID; ?>" title="Remove from my saved events">✕</button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ( $limit && $total > $limit ) : ?>
            <p style="margin-top:12px;"><a href="?tab=events" data-panel="events" style="color:var(--red);">See all <?php echo (int) $total; ?> saved events →</a></p>
        <?php endif; ?>
        <?php else : ?>
            <p class="bl-body-md" style="color:var(--gray-1);">
                Nothing saved yet. Tap <strong>☆ I'm Interested</strong> on any event to keep it here.
                <a href="<?php echo esc_url( get_post_type_archive_link( 'bl_event' ) ); ?>" style="color:var(--red);">Browse events →</a>
            </p>
        <?php endif; ?>
    </div>
    <?php
}
