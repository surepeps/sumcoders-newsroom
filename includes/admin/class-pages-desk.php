<?php
/**
 * Live Coverage and Breaking News desks.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Content;
use EditorialOS\Newsroom\Live;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Desk {

	public static function live() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! Content::meta( $post_id, 'live' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			Admin::head( 'Live coverage', 'Stories marked “This is a live blog” in the story box. Open a desk to post timestamped updates; readers’ pages pick them up within a minute.', '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'post-new.php' ) ) . '">Start a live story</a>' );
			$stories = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => array( 'publish', 'draft', 'pending', 'future' ), 'posts_per_page' => 50, 'meta_query' => array( array( 'key' => '_editorialos_live', 'value' => '1' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			echo '<section class="fna-card">';
			if ( ! $stories ) {
				echo '<p class="fna-empty">No live stories yet. Open a story, tick <em>This is a live blog</em> in the Sumcoders Newsroom story box and publish it; then come back here to post updates.</p>';
			} else {
				echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Story</th><th>Status</th><th>Updates</th><th>Last update</th><th></th></tr></thead><tbody>';
				foreach ( $stories as $s ) {
					$closed = Content::meta( $s->ID, 'live_closed' );
					$last   = Live::updates( $s->ID, 0, 1 );
					printf(
						'<tr><td><strong>%s</strong></td><td>%s</td><td>%d</td><td>%s</td><td class="fna-right">%s</td></tr>',
						esc_html( get_the_title( $s ) ),
						'publish' !== $s->post_status ? '<span class="fna-badge fna-badge--off">Not published</span>' : ( $closed ? '<span class="fna-badge fna-badge--off">Ended</span>' : '<span class="fna-badge fna-badge--live">Live</span>' ),
						(int) Live::count( $s->ID ),
						$last ? esc_html( human_time_diff( strtotime( Live::format( $last[0] )['time'] ) ) . ' ago' ) : '—',
						'publish' === $s->post_status ? '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-live&post=' . $s->ID ) ) . '">Open desk</a>' : '<a class="fna-btn fna-btn--sm" href="' . esc_url( (string) get_edit_post_link( $s->ID ) ) . '">Edit</a>'
					);
				}
				echo '</tbody></table></div>';
			}
			echo '</section>';
			return;
		}

		$closed   = Content::meta( $post_id, 'live_closed' );
		$verifier = current_user_can( 'editorialos_review' );
		echo '<a class="fna-back" href="' . esc_url( admin_url( 'admin.php?page=editorialos-live' ) ) . '">← Live coverage</a>';
		Admin::head( get_the_title( $post ), $closed ? 'Coverage has ended — readers see the updates as an archive. Reopen it from the story box.' : '<span class="fna-badge fna-badge--live">Live</span> Readers’ pages pick up new updates within a minute.', '<a class="fna-btn" href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">View story ↗</a><a class="fna-btn" href="' . esc_url( (string) get_edit_post_link( $post_id ) ) . '">Edit story</a>' );
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Post an update</h2>';
		Admin::action_form( 'editorialos_live_add', 'editorialos_live_' . $post_id, array( 'post_id' => $post_id ) );
		echo '<label class="fna-field"><span>Headline (optional)</span><input type="text" name="headline" maxlength="255"></label><div class="fna-field"><span>Update</span>';
		wp_editor( '', 'editorialos_live_body', array( 'textarea_name' => 'body', 'media_buttons' => current_user_can( 'upload_files' ), 'teeny' => true, 'textarea_rows' => 7 ) );
		echo '</div><div class="fna-inline"><label class="fna-field"><span>Kind</span><select name="kind">';
		foreach ( Live::KINDS as $k => $def ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( trim( $def[1] . ' ' . $def[0] ) . ( $def[2] ? ' — listed in key events' : '' ) ) );
		}
		echo '</select></label><label class="fna-field"><span>Video link (optional)</span><input type="url" name="video_url" placeholder="YouTube, X, Facebook, TikTok… link"></label></div>';
		if ( current_user_can( 'upload_files' ) ) {
			echo '<div class="fna-field"><span>Picture (optional)</span><div class="fna-media" data-media><input type="hidden" name="media_id" value="0"><span class="fna-media-preview">No image</span><button type="button" class="fna-btn" data-media-pick>Choose…</button><button type="button" class="fna-link" data-media-clear hidden>Remove</button></div></div>';
		}
		echo '<label class="fna-check"><input type="checkbox" name="pinned" value="1"> Pin to the top</label>';
		if ( $verifier ) {
			echo '<label class="fna-check"><input type="checkbox" name="verified" value="1"> Mark as verified (readers see a “Verified” tick)</label>';
		}
		echo '<p><button class="fna-btn fna-btn--accent" data-busy="Posting…">Post update</button></p></form></section>';
		self::board_form( $post_id );
		echo '<section class="fna-card fna-span-2"><h2>Updates <span class="fna-muted">(' . (int) Live::count( $post_id ) . ')</span></h2>';
		$rows = Live::updates( $post_id, 0, 200 );
		if ( ! $rows ) {
			echo '<p class="fna-empty">No updates yet.</p>';
		}
		foreach ( $rows as $r ) {
			$u = Live::format( $r );
			$kind = $u['kind'] ?? 'update';
			echo '<article class="fna-update' . ( $u['pinned'] ? ' is-pinned' : '' ) . '"><header><time>' . esc_html( wp_date( 'H:i · j M', strtotime( $u['time'] ) ) ) . '</time>' . ( 'update' !== $kind ? '<span class="fna-badge fna-badge--info">' . esc_html( Live::KINDS[ $kind ][0] ) . '</span>' : '' ) . ( $u['pinned'] ? '<span class="fna-badge">Pinned</span>' : '' ) . ( ! empty( $u['verified'] ) ? '<span class="fna-badge fna-badge--ok">Verified</span>' : '' ) . '<span class="fna-muted">' . esc_html( $u['author'] ) . '</span></header>';
			if ( $u['headline'] ) {
				echo '<h3>' . esc_html( $u['headline'] ) . '</h3>';
			}
			echo '<div class="fna-update-body">' . wp_kses_post( $u['html'] ) . ( ! empty( $r->video_url ) ? '<p class="fna-muted">Video: <a href="' . esc_url( $r->video_url ) . '" target="_blank" rel="noopener">' . esc_html( $r->video_url ) . '</a></p>' : '' ) . '</div><footer>';
			$acts = array( 'editorialos_live_pin' => $u['pinned'] ? 'Unpin' : 'Pin' );
			if ( $verifier ) {
				$acts['editorialos_live_verify'] = empty( $u['verified'] ) ? 'Mark verified' : 'Remove verified';
			}
			$acts['editorialos_live_delete'] = 'Delete';
			foreach ( $acts as $action => $label ) {
				Admin::action_form( $action, 'editorialos_live_row_' . $u['id'], array( 'post_id' => $post_id, 'update_id' => $u['id'] ), 'editorialos_live_delete' === $action ? 'data-confirm="Delete this update? Readers will no longer see it."' : '' );
				echo '<button class="fna-link' . ( 'editorialos_live_delete' === $action ? ' fna-link--danger' : '' ) . '">' . esc_html( $label ) . '</button></form>';
			}
			echo '</footer></article>';
		}
		echo '</section></div>';
	}

	/** Scoreboard (two sides) or tally (parties / candidates) shown above the updates. */
	private static function board_form( $post_id ) {
		$b = Live::board( $post_id );
		$s = $b['score'];
		$t = $b['tally'];
		$rows = implode( "\n", array_map( static fn( $r ) => $r['name'] . ' | ' . ( $r['color'] ? $r['color'] . ' | ' : '' ) . (int) $r['votes'], (array) $t['rows'] ) );
		echo '<section class="fna-card fna-span-2"><h2>Scoreboard</h2><p class="fna-muted">Optional box above the updates: a score for a match, or running totals for an election or vote. Readers’ pages refresh it within a minute.' . ( $b['updated'] ? ' Last changed ' . esc_html( human_time_diff( $b['updated'] ) ) . ' ago.' : '' ) . '</p>';
		Admin::action_form( 'editorialos_live_board', 'editorialos_live_board_' . $post_id, array( 'post_id' => $post_id ) );
		echo '<label class="fna-field"><span>Show</span><select name="board[mode]" data-fn-board-mode>';
		foreach ( array( 'none' => 'Nothing', 'score' => 'A score (two sides)', 'tally' => 'A tally (parties, candidates or options)' ) as $k => $l ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $b['mode'], $k, false ), esc_html( $l ) );
		}
		echo '</select></label>';
		echo '<fieldset data-fn-board="score"' . ( 'score' === $b['mode'] ? '' : ' hidden' ) . '><div class="fna-inline">';
		printf( '<label class="fna-field"><span>Home side</span><input type="text" name="board[home]" maxlength="60" value="%s"></label>', esc_attr( $s['home'] ) );
		printf( '<label class="fna-field"><span>Score</span><input type="text" name="board[home_score]" maxlength="8" size="4" value="%s"></label>', esc_attr( $s['home_score'] ) );
		printf( '<label class="fna-field"><span>Score</span><input type="text" name="board[away_score]" maxlength="8" size="4" value="%s"></label>', esc_attr( $s['away_score'] ) );
		printf( '<label class="fna-field"><span>Away side</span><input type="text" name="board[away]" maxlength="60" value="%s"></label>', esc_attr( $s['away'] ) );
		echo '</div>';
		printf( '<label class="fna-field"><span>Status</span><input type="text" name="board[status]" maxlength="30" value="%s" placeholder="e.g. 67′, HT, FT, Day 2"></label>', esc_attr( $s['status'] ) );
		echo '</fieldset><fieldset data-fn-board="tally"' . ( 'tally' === $b['mode'] ? '' : ' hidden' ) . '>';
		printf( '<label class="fna-field"><span>Title</span><input type="text" name="board[title]" maxlength="120" value="%s" placeholder="e.g. Presidential election — collated results"></label>', esc_attr( $t['title'] ) );
		printf( '<label class="fna-field"><span>One per line: name | colour (optional) | votes</span><textarea name="board[rows]" rows="5" class="fna-code" placeholder="APC | #1e8449 | 8794726&#10;PDP | #c0392b | 6984520">%s</textarea></label>', esc_textarea( $rows ) );
		echo '<div class="fna-inline">';
		printf( '<label class="fna-field"><span>Reporting</span><input type="text" name="board[reporting]" maxlength="10" size="5" value="%s"></label>', esc_attr( $t['reporting'] ) );
		printf( '<label class="fna-field"><span>of</span><input type="text" name="board[total]" maxlength="10" size="5" value="%s"></label>', esc_attr( $t['total'] ) );
		printf( '<label class="fna-field"><span>Units</span><input type="text" name="board[unit]" maxlength="30" value="%s" placeholder="states, LGAs, polling units"></label>', esc_attr( $t['unit'] ) );
		echo '</div></fieldset><p><button class="fna-btn fna-btn--accent">Save scoreboard</button></p></form>';
		\EditorialOS\Newsroom\Assets::script( 'desk-board' );
		echo '</section>';
	}

	public static function breaking() {
		$flash  = Live::flash();
		$active = Live::breaking( 20 );
		$hours  = (int) Settings::get( 'breaking_hours', 12 );
		$arch   = home_url( '/breaking/' );
		Admin::head( 'Breaking news', sprintf( 'A story flagged breaking runs in the ticker for %d hours (change it in Settings › Breaking), or until the time you set. Urgent stories also fill the red flash banner when no banner text is set.', $hours ), '<a class="fna-btn" href="' . esc_url( $arch ) . '" target="_blank" rel="noopener">Breaking archive ↗</a>' );

		echo '<div class="fna-grid">';
		// Flash banner
		echo '<section class="fna-card fna-span-2"><h2>Flash banner</h2><p class="fna-muted">A red banner across the top of every page, for the one story everyone must see.' . ( $flash ? ' <strong>Showing now:</strong> ' . esc_html( $flash['text'] ) : '' ) . '</p>';
		Admin::action_form( 'editorialos_flash', 'editorialos_flash' );
		echo '<label class="fna-field"><span>Text</span><input type="text" name="flash_text" maxlength="200" value="' . esc_attr( (string) Settings::get( 'flash_text', '' ) ) . '" placeholder="e.g. Central bank cuts rates by 50 basis points"></label>';
		echo '<label class="fna-field"><span>Link</span><input type="url" name="flash_url" value="' . esc_attr( (string) Settings::get( 'flash_url', '' ) ) . '" placeholder="https://"></label>';
		echo '<label class="fna-field"><span>Expires after</span><select name="flash_hours"><option value="0">Never</option>';
		foreach ( array( 1, 3, 6, 12, 24 ) as $h ) {
			printf( '<option value="%d" %s>%d hour%s</option>', (int) $h, selected( 3, $h, false ), (int) $h, 1 === $h ? '' : 's' );
		}
		echo '</select></label><div class="fna-inline-btns"><button class="fna-btn fna-btn--accent">' . ( Settings::get( 'flash_text' ) ? 'Update banner' : 'Go live' ) . '</button>';
		if ( Settings::get( 'flash_text' ) ) {
			echo '<button class="fna-btn" name="clear" value="1" data-confirm="Take the flash banner down?">Remove</button>';
		}
		echo '</div></form>';
		if ( Settings::get( 'flash_text' ) && Settings::get( 'flash_until' ) ) {
			echo '<p class="fna-muted">' . ( (int) Settings::get( 'flash_until' ) > time() ? 'Expires in ' . esc_html( human_time_diff( (int) Settings::get( 'flash_until' ) ) ) . '.' : 'Expired.' ) . '</p>';
		}
		echo '</section>';

		// Flag a story
		$recent = get_posts( array( 'post_type' => Content::story_types(), 'post_status' => array( 'publish', 'future', 'pending', 'draft' ), 'posts_per_page' => 40, 'no_found_rows' => true ) );
		echo '<section class="fna-card fna-span-2"><h2>Flag a story as breaking</h2>';
		Admin::action_form( 'editorialos_breaking_set', 'editorialos_breaking_set' );
		echo '<label class="fna-field"><span>Story</span><select name="post_id" required><option value="">Choose a recent story…</option>';
		foreach ( $recent as $p ) {
			printf( '<option value="%d">%s%s</option>', (int) $p->ID, esc_html( wp_html_excerpt( get_the_title( $p ), 90, '…' ) ), 'publish' === $p->post_status ? '' : esc_html( ' (' . $p->post_status . ')' ) );
		}
		echo '</select></label><div class="fna-inline"><label class="fna-field"><span>Priority</span><select name="priority">';
		foreach ( Live::PRIORITIES as $k => $l ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
		}
		echo '</select></label><label class="fna-field"><span>In the ticker for</span><select name="hours"><option value="0">Default (' . (int) $hours . ' h)</option>';
		foreach ( array( 1, 2, 3, 6, 12, 24, 48 ) as $h ) {
			printf( '<option value="%d">%d hour%s</option>', (int) $h, (int) $h, 1 === $h ? '' : 's' );
		}
		echo '</select></label><div class="fna-inline-btns"><button class="fna-btn fna-btn--accent">Flag as breaking</button></div></div></form></section>';

		// Active
		echo '<section class="fna-card fna-span-4"><h2>In the ticker now <span class="fna-muted">(' . count( $active ) . ')</span></h2>';
		if ( ! $active ) {
			echo '<p class="fna-empty">Nothing is breaking right now.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Story</th><th>Priority</th><th>Flagged</th><th>Leaves the ticker</th><th></th></tr></thead><tbody>';
			foreach ( $active as $p ) {
				$at    = (int) get_post_meta( $p->ID, '_editorialos_breaking_at', true );
				$at    = $at ? $at : (int) get_post_time( 'U', true, $p );
				$until = Content::meta( $p->ID, 'breaking_until' );
				$end   = $until ? (int) get_gmt_from_date( $until . ':00', 'U' ) : $at + $hours * HOUR_IN_SECONDS;
				$pr    = Content::meta( $p->ID, 'priority' ) ? Content::meta( $p->ID, 'priority' ) : 'normal';
				echo '<tr><td><a class="fna-strong" href="' . esc_url( get_permalink( $p ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $p ) ) . '</a></td><td><span class="fna-badge fna-badge--' . ( 'urgent' === $pr ? 'live' : ( 'high' === $pr ? 'warn' : 'off' ) ) . '">' . esc_html( ucfirst( $pr ) ) . '</span></td><td>' . esc_html( human_time_diff( $at ) ) . ' ago</td><td>in ' . esc_html( human_time_diff( $end ) ) . '</td><td class="fna-right">';
				Admin::action_form( 'editorialos_breaking_set', 'editorialos_breaking_set', array( 'post_id' => $p->ID, 'off' => 1 ), 'class="fna-mini-form"' );
				echo '<button class="fna-btn fna-btn--sm">Take out</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';

		// Recent breaking history
		$q = new \WP_Query( Live::archive_query_args( 1 ) + array( 'no_found_rows' => true ) );
		echo '<section class="fna-card fna-span-4"><h2>Breaking archive</h2>';
		if ( ! $q->posts ) {
			echo '<p class="fna-empty">No story has been flagged breaking yet.</p>';
		} else {
			echo '<ul class="fna-feed">';
			foreach ( $q->posts as $p ) {
				printf( '<li><span class="fna-dot fna-dot--live"></span><div><a href="%s">%s</a><small>%s</small></div></li>', esc_url( (string) get_edit_post_link( $p->ID ) ), esc_html( get_the_title( $p ) ), esc_html( get_the_date( 'j M Y H:i', $p ) ) );
			}
			echo '</ul>';
		}
		echo '</section></div>';
	}
}
