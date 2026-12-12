<?php
/**
 * Digests & campaigns: list, editor (stories, audience segment, preview, test, schedule, send, export)
 * and the automatic daily digest settings.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Digest;
use EditorialOS\Newsroom\Newsletter;
use EditorialOS\Newsroom\Plugin;
use EditorialOS\Newsroom\Settings;

defined( 'ABSPATH' ) || exit;

final class Pages_Digests {

	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification -- navigation only
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$edit = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0;
		// phpcs:enable
		if ( ! Plugin::on( 'newsletter' ) ) {
			Admin::head( 'Digests & campaigns' );
			echo '<div class="fna-notice fna-notice--warn">Digests are sent to your newsletter subscribers. Switch on the Newsletter module under <a href="' . esc_url( admin_url( 'admin.php?page=editorialos-settings&tab=modules' ) ) . '">Settings › Modules</a> first.</div>';
			return;
		}
		if ( 'new' === $view || $edit ) {
			self::editor( $edit );
			return;
		}
		$new = '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'admin.php?page=editorialos-digests&view=new' ) ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> New campaign</a>';
		Admin::head( 'Digests & campaigns', 'Send a selection of stories to your subscribers, or to a segment of them. Emails go out from this site in the background, ' . (int) Settings::get( 'digest_batch', 40 ) . ' a minute. Only confirmed subscribers receive them, each with their own unsubscribe link.', $new );
		echo '<nav class="fna-subtabs">';
		foreach ( array( '' => 'Campaigns', 'auto' => 'Automatic digest' ) as $k => $l ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( admin_url( 'admin.php?page=editorialos-digests' . ( $k ? '&view=' . $k : '' ) ) ), $k === $view ? 'is-active' : '', esc_html( $l ) );
		}
		echo '</nav>';
		if ( 'auto' === $view ) {
			self::auto();
			return;
		}
		$stats = Newsletter::stats();
		echo '<div class="fna-stats">';
		Admin::stat( 'Confirmed subscribers', $stats['subscribed'], admin_url( 'admin.php?page=editorialos-subscribers' ) );
		Admin::stat( 'Waiting for confirmation', $stats['pending'] );
		Admin::stat( 'Automatic digest', Settings::get( 'digest_auto', false ) ? 'Daily at ' . Settings::get( 'digest_time', '06:00' ) : 'Off', admin_url( 'admin.php?page=editorialos-digests&view=auto' ) );
		echo '</div>';

		$ids = get_posts( array( 'post_type' => Digest::TYPE, 'post_status' => 'publish', 'posts_per_page' => 100, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) );
		echo '<section class="fna-card">';
		if ( ! $ids ) {
			echo '<p class="fna-empty">No campaigns yet. Create one, or switch on the automatic daily digest.</p></section>';
			return;
		}
		$tone = array( 'draft' => 'off', 'scheduled' => 'info', 'sending' => 'info', 'sent' => 'ok', 'cancelled' => 'bad' );
		$lists = Settings::lists();
		echo '<table class="fna-table"><thead><tr><th>Subject</th><th>Status</th><th>Audience</th><th>Sent</th><th>Date</th><th></th></tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$c = Digest::get( $id );
			$aud = $c['lists'] ? implode( ', ', array_intersect_key( $lists, array_flip( $c['lists'] ) ) ) : 'All subscribers';
			$aud .= $c['after'] ? ' · joined since ' . $c['after'] : '';
			$aud .= $c['source'] ? ' · from ' . $c['source'] : '';
			$prog = in_array( $c['status'], array( 'sending', 'sent', 'cancelled' ), true ) ? number_format_i18n( $c['sent'] ) . ' / ' . number_format_i18n( $c['total'] ) . ( $c['failed'] ? ' (' . number_format_i18n( $c['failed'] ) . ' failed)' : '' ) : '—';
			$date = 'scheduled' === $c['status'] ? 'Sends ' . wp_date( 'j M, H:i', $c['send_at'] ) : ( $c['done'] ? wp_date( 'j M Y, H:i', $c['done'] ) : ( $c['started'] ? 'Started ' . wp_date( 'j M, H:i', $c['started'] ) : 'Edited ' . human_time_diff( $c['modified'] ) . ' ago' ) );
			$editable = in_array( $c['status'], array( 'draft', 'scheduled' ), true );
			echo '<tr><td><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-digests&edit=' . $id ) ) . '"><strong>' . esc_html( $c['subject'] ) . '</strong></a>' . ( $c['auto'] ? ' <span class="fna-badge fna-badge--info">Automatic</span>' : '' ) . '<div class="fna-row-links">' . (int) count( $c['stories'] ) . ' stories</div></td>';
			echo '<td><span class="fna-badge fna-badge--' . esc_attr( $tone[ $c['status'] ] ?? 'off' ) . '">' . esc_html( Digest::STATUSES[ $c['status'] ] ?? $c['status'] ) . '</span></td><td>' . esc_html( $aud ) . '</td><td>' . esc_html( $prog ) . '</td><td>' . esc_html( $date ) . '</td><td class="fna-row-actions">';
			echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-digests&edit=' . $id ) ) . '">' . ( $editable ? 'Edit' : 'View' ) . '</a>';
			$acts = array( 'duplicate' => array( 'Duplicate', '' ) );
			if ( 'scheduled' === $c['status'] ) {
				$acts['unschedule'] = array( 'Unschedule', '' );
			}
			if ( in_array( $c['status'], array( 'scheduled', 'sending' ), true ) ) {
				$acts['cancel'] = array( 'Stop', 'Stop this campaign? Emails already sent cannot be recalled.' );
			}
			if ( 'sending' !== $c['status'] ) {
				$acts['delete'] = array( 'Delete', 'Delete this campaign? This cannot be undone.' );
			}
			foreach ( $acts as $do => $a ) {
				Admin::action_form( 'editorialos_campaign_action', 'editorialos_campaign', array( 'campaign' => $id, 'do' => $do ), 'style="display:inline"' . ( $a[1] ? ' data-confirm="' . esc_attr( $a[1] ) . '"' : '' ) );
				echo '<button class="fna-btn fna-btn--sm' . ( in_array( $do, array( 'delete', 'cancel' ), true ) ? ' fna-btn--danger' : '' ) . '">' . esc_html( $a[0] ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	private static function editor( $id ) {
		$c = $id ? Digest::get( $id ) : null;
		if ( $id && ! $c ) {
			Admin::head( 'Campaign not found' );
			return;
		}
		$c        = $c ? $c : array( 'id' => 0, 'subject' => '', 'preheader' => '', 'intro' => '', 'stories' => array(), 'lists' => array(), 'after' => '', 'source' => '', 'status' => 'draft', 'send_at' => 0, 'sent' => 0, 'total' => 0, 'failed' => 0 );
		$editable = in_array( $c['status'], array( 'draft', 'scheduled' ), true );
		$back     = '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-digests' ) ) . '">All campaigns</a>';
		if ( $c['id'] ) {
			foreach ( array( 'mailchimp' => 'Mailchimp', 'brevo' => 'Brevo', 'plain' => 'HTML' ) as $esp => $l ) {
				$back .= ' <a class="fna-btn fna-btn--sm" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=editorialos_campaign_export&campaign=' . $c['id'] . '&esp=' . $esp ), 'editorialos_campaign_export' ) ) . '" title="Download the email to send it from ' . esc_attr( $l ) . '">Export for ' . esc_html( $l ) . '</a>';
			}
		}
		Admin::head( $c['id'] ? ( $editable ? 'Edit campaign' : 'Campaign' ) : 'New campaign', $editable ? 'Save as you go: the preview shows the last saved version.' : 'This campaign has been sent or is sending, so it can no longer be changed. Duplicate it from the list to reuse it.', $back );
		if ( ! $editable ) {
			echo '<div class="fna-stats">';
			Admin::stat( 'Status', Digest::STATUSES[ $c['status'] ] ?? $c['status'] );
			Admin::stat( 'Sent', $c['sent'], '', 'of ' . number_format_i18n( $c['total'] ) );
			Admin::stat( 'Failed', $c['failed'] );
			echo '</div>';
		}

		$lists = Settings::lists();
		Admin::form_open( 'digest', 'id="fn-camp"' );
		echo '<input type="hidden" name="campaign" value="' . (int) $c['id'] . '"><input type="hidden" name="stories" value="' . esc_attr( implode( ',', $c['stories'] ) ) . '" data-camp-ids>';
		echo '<div class="fna-grid"><section class="fna-card fna-span-2"><h2>Email</h2><fieldset ' . disabled( $editable, false, false ) . ' style="border:0;padding:0;margin:0">';
		echo '<label class="fna-field"><span>Subject</span><input type="text" name="subject" maxlength="200" value="' . esc_attr( $c['subject'] ) . '" placeholder="' . esc_attr( ( Settings::get( 'brand_name' ) ? Settings::get( 'brand_name' ) : get_bloginfo( 'name' ) ) . ': ' . wp_date( 'j F Y' ) ) . '"></label>';
		echo '<label class="fna-field"><span>Preview text (shown after the subject in inboxes)</span><input type="text" name="preheader" maxlength="200" value="' . esc_attr( $c['preheader'] ) . '"></label>';
		echo '<label class="fna-field"><span>Introduction (optional)</span><textarea name="intro" rows="4">' . esc_textarea( $c['intro'] ) . '</textarea></label>';

		echo '<h2 style="margin-top:20px">Stories</h2><ol class="fna-rank fna-camp-list" data-camp-list></ol><p class="fna-empty" data-camp-empty hidden>No stories yet. Search below or fill automatically.</p>';
		echo '<label class="fna-field"><span>Add a story</span><input type="search" placeholder="Search published stories…" data-camp-q autocomplete="off"></label><ul class="fna-camp-results" data-camp-res></ul>';
		echo '<div class="fna-card" style="background:var(--fa-chip);margin-top:12px"><strong>Fill automatically</strong> <span class="fna-muted">(replaces the list)</span><div style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-top:8px">';
		echo '<label class="fna-field" style="margin:0"><span>Stories</span><select name="auto_source">';
		foreach ( Digest::SOURCES as $k => $l ) {
			printf( '<option value="%s">%s</option>', esc_attr( $k ), esc_html( $l ) );
		}
		echo '</select></label><label class="fna-field" style="margin:0"><span>How many</span><input type="number" name="auto_count" min="1" max="20" value="8" style="width:80px"></label><label class="fna-field" style="margin:0"><span>Only from sections</span><select name="auto_cats[]" multiple size="3">';
		foreach ( get_categories( array( 'hide_empty' => true ) ) as $cat ) {
			printf( '<option value="%d">%s</option>', (int) $cat->term_id, esc_html( $cat->name ) );
		}
		echo '</select></label><button class="fna-btn" name="intent" value="autofill">Fill</button></div></div>';
		echo '</fieldset></section>';

		echo '<section class="fna-card fna-span-2"><h2>Audience</h2><fieldset ' . disabled( $editable, false, false ) . ' style="border:0;padding:0;margin:0"><p class="fna-muted">Only confirmed subscribers. Leave everything blank to send to all of them.</p><div class="fna-field"><span>Lists</span><div class="fna-chips">';
		foreach ( $lists as $k => $l ) {
			printf( '<label class="fna-chip"><input type="checkbox" name="lists[]" value="%s" %s> %s</label>', esc_attr( $k ), checked( in_array( $k, $c['lists'], true ), true, false ), esc_html( $l ) );
		}
		echo '</div></div><label class="fna-field"><span>Joined on or after</span><input type="date" name="after" value="' . esc_attr( $c['after'] ) . '"></label>';
		echo '<label class="fna-field"><span>Signed up from (source)</span><select name="source"><option value="">Anywhere</option>';
		$srcs = Digest::sources();
		if ( $c['source'] && ! in_array( $c['source'], $srcs, true ) ) {
			$srcs[] = $c['source'];
		}
		foreach ( $srcs as $s ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $s ), selected( $c['source'], $s, false ), esc_html( $s ) );
		}
		echo '</select></label>';
		$n = Digest::count( $c );
		echo '<p><strong>' . esc_html( number_format_i18n( $n ) ) . '</strong> ' . ( 1 === $n ? 'subscriber matches' : 'subscribers match' ) . ' ' . ( $c['id'] ? 'the saved audience' : 'everyone' ) . '.</p></fieldset>';

		if ( $editable ) {
			echo '<h2 style="margin-top:20px">Send</h2>';
			if ( 'scheduled' === $c['status'] ) {
				echo '<div class="fna-notice fna-notice--info">Scheduled for ' . esc_html( wp_date( 'l j F Y, H:i', $c['send_at'] ) ) . '.</div>';
			}
			echo '<div style="display:flex;flex-wrap:wrap;gap:8px"><button class="fna-btn" name="intent" value="save">Save</button><button class="fna-btn" name="intent" value="test">Save &amp; send a test to me</button></div>';
			echo '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-top:12px"><label class="fna-field" style="margin:0"><span>Send at (site time)</span><input type="datetime-local" name="send_at" value="' . esc_attr( $c['send_at'] ? wp_date( 'Y-m-d\TH:i', $c['send_at'] ) : '' ) . '"></label><button class="fna-btn" name="intent" value="schedule">Schedule</button>';
			echo '<button class="fna-btn fna-btn--accent" name="intent" value="send" data-confirm="Send this campaign now to ' . esc_attr( number_format_i18n( $n ) ) . ' subscribers? (Save first if you changed the audience.)">Send now</button></div>';
			if ( 'none' !== Settings::get( 'esp', 'none' ) ) {
				echo '<p class="fna-muted" style="margin-top:12px">Your list syncs to ' . esc_html( ucfirst( (string) Settings::get( 'esp' ) ) ) . '. To send from there instead, save, use “Export for ' . esc_html( ucfirst( (string) Settings::get( 'esp' ) ) ) . '” above and paste the HTML into a new campaign (its unsubscribe tag is already in place).</p>';
			}
		}
		echo '</section></div></form>';

		if ( $c['id'] ) {
			echo '<section class="fna-card"><h2>Preview</h2><iframe title="Email preview" sandbox="" style="width:100%;height:760px;border:1px solid var(--fa-line);border-radius:8px;background:#fff" srcdoc="' . esc_attr( Digest::html( $c ) ) . '"></iframe></section>';
		}
		self::script( $editable );
	}

	private static function script( $editable ) {
		$cfg = array( 'rest' => esc_url_raw( rest_url( 'editorialos/v1/campaign-stories' ) ), 'nonce' => wp_create_nonce( 'wp_rest' ), 'editable' => $editable );
		?>
		<?php \EditorialOS\Newsroom\Assets::style( 'campaign' ); ?>
		<?php \EditorialOS\Newsroom\Assets::script( 'campaign', array( 'editorialoscamp' => $cfg ) ); ?>
		<?php
	}

	private static function auto() {
		$lists  = Settings::lists();
		$chosen = array_filter( array_map( 'trim', explode( ',', (string) Settings::get( 'digest_lists', '' ) ) ) );
		echo '<section class="fna-card"><p class="fna-muted">Every day after the chosen time (within the hour), Sumcoders Newsroom builds a digest from your stories and sends it to the chosen lists. Each one appears in the Campaigns list, where you can stop it while it sends.' . ( Settings::get( 'digest_auto', false ) ? ' Last sent: ' . esc_html( (string) get_option( 'editorialos_digest_last', 'not yet' ) ) . '.' : '' ) . '</p>';
		Admin::form_open( 'digest_auto' );
		Admin::fields( 'digest', array( 'digest_auto', 'digest_time' ) );
		echo '<div class="fna-row"><label>To these lists</label><div><input type="hidden" name="digest_lists[]" value=""><div class="fna-chips">';
		foreach ( $lists as $k => $l ) {
			printf( '<label class="fna-chip"><input type="checkbox" name="digest_lists[]" value="%s" %s> %s</label>', esc_attr( $k ), checked( in_array( $k, $chosen, true ), true, false ), esc_html( $l ) );
		}
		echo '</div><p class="fna-muted">None ticked: every confirmed subscriber.</p></div></div>';
		Admin::fields( 'digest', array( 'digest_source', 'digest_count', 'digest_subject', 'digest_intro', 'digest_batch', 'digest_from_name', 'digest_from_email' ) );
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form></section>';
	}
}
