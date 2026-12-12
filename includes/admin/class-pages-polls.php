<?php
/**
 * Polls & quizzes: list, editor, results; most reacted stories.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Engage;

defined( 'ABSPATH' ) || exit;

final class Pages_Polls {

	public static function render() {
		$edit    = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$results = isset( $_GET['results'] ) ? absint( $_GET['results'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $edit ) {
			self::editor( 'new' === $edit ? 0 : absint( $edit ) );
			return;
		}
		if ( $results ) {
			self::results( $results );
			return;
		}
		self::index();
	}

	private static function index() {
		Admin::head( 'Polls & quizzes', 'Ask readers a question or test what they know. Embed a poll with its shortcode, or attach it to a story in the story box. Reactions under stories are set under Settings › Polls & reactions.', '<a class="fna-btn fna-btn--accent" href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls&edit=new' ) ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> New poll or quiz</a>' );
		$polls = get_posts( array( 'post_type' => Engage::CPT, 'post_status' => array( 'publish', 'draft' ), 'numberposts' => 200, 'orderby' => 'date', 'order' => 'DESC' ) );
		echo '<div class="fna-grid"><section class="fna-card fna-span-3"><h2>All polls and quizzes</h2>';
		if ( ! $polls ) {
			echo '<p class="fna-empty">No polls yet. Create one to start asking readers.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Title</th><th>Type</th><th>Status</th><th>Taking part</th><th>Shortcode</th><th></th></tr></thead><tbody>';
			foreach ( $polls as $p ) {
				$poll  = Engage::get( $p->ID );
				$state = Engage::state( $poll );
				$tone  = array( 'open' => 'ok', 'scheduled' => 'info', 'closed' => 'off' );
				echo '<tr><td><a href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls&edit=' . $p->ID ) ) . '"><strong>' . esc_html( $p->post_title ) . '</strong></a><div class="fna-row-links">' . count( $poll['questions'] ) . ' question' . ( 1 === count( $poll['questions'] ) ? '' : 's' ) . '</div></td>';
				echo '<td>' . esc_html( 'quiz' === $poll['type'] ? 'Quiz' : 'Poll' ) . '</td>';
				echo '<td><span class="fna-badge fna-badge--' . esc_attr( $tone[ $state ] ) . '">' . esc_html( ucfirst( $state ) ) . '</span></td>';
				echo '<td>' . esc_html( number_format_i18n( Engage::voters( $p->ID ) ) ) . '</td>';
				echo '<td><code>[editorialos_poll id=' . (int) $p->ID . ']</code></td><td class="fna-row-actions">';
				echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls&results=' . $p->ID ) ) . '">Results</a>';
				echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls&edit=' . $p->ID ) ) . '">Edit</a>';
				Admin::action_form( 'editorialos_poll_toggle', 'editorialos_poll_toggle_' . $p->ID, array( 'poll_id' => $p->ID ), 'style="display:inline"' );
				echo '<button class="fna-btn fna-btn--sm">' . ( $poll['closed'] ? 'Reopen' : 'Close' ) . '</button></form>';
				Admin::action_form( 'editorialos_poll_delete', 'editorialos_poll_delete_' . $p->ID, array( 'poll_id' => $p->ID ), 'style="display:inline" data-confirm="Delete this poll and all its votes? Stories it is attached to will simply stop showing it."' );
				echo '<button class="fna-btn fna-btn--sm fna-btn--danger">Delete</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section><section class="fna-card"><h2>Most reacted (7 days)</h2>';
		$top = Engage::top_reacted( 7, 8 );
		if ( ! $top ) {
			echo '<p class="fna-empty">No reactions yet.</p>';
		} else {
			echo '<ol class="fna-list">';
			foreach ( $top as $pid => $n ) {
				$t = get_the_title( $pid );
				echo '<li><a href="' . esc_url( (string) get_permalink( $pid ) ) . '" target="_blank" rel="noopener">' . esc_html( $t ? $t : '#' . $pid ) . '</a> <span class="fna-muted">· ' . esc_html( number_format_i18n( $n ) ) . '</span></li>';
			}
			echo '</ol>';
		}
		echo '</section></div>';
	}

	private static function editor( $id ) {
		$poll = $id ? Engage::get( $id ) : null;
		if ( $id && ( ! $poll || ! current_user_can( 'edit_post', $id ) ) ) {
			Admin::head( 'Poll not found', 'It may have been deleted.' );
			return;
		}
		$poll   = $poll ? $poll : array( 'id' => 0, 'title' => '', 'type' => 'poll', 'intro' => '', 'questions' => array( array( 'q' => '', 'options' => array( '', '' ) ) ), 'opens' => '', 'closes' => '' );
		$locked = $id && Engage::voters( $id ) > 0;
		Admin::head( $id ? 'Edit: ' . $poll['title'] : 'New poll or quiz', $locked ? 'People have voted, so the questions and answers are locked. You can still change the title, introduction and dates.' : 'A poll counts opinions. A quiz has a right answer for each question and shows the reader a score at the end.', '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls' ) ) . '">Back to polls</a>' );
		echo '<section class="fna-card">';
		Admin::form_open( 'poll', 'data-fna-poll' );
		echo '<input type="hidden" name="poll_id" value="' . (int) $poll['id'] . '">';
		echo '<label class="fna-field"><span>Title</span><input type="text" name="title" required maxlength="200" value="' . esc_attr( $poll['title'] ) . '"></label>';
		echo '<label class="fna-field"><span>Introduction (optional)</span><textarea name="intro" rows="2" maxlength="500">' . esc_textarea( $poll['intro'] ) . '</textarea></label>';
		echo '<div class="fna-field"><span>Type</span><div class="fna-chips">';
		foreach ( array( 'poll' => 'Poll — opinions, no right answer', 'quiz' => 'Quiz — right answers and a score' ) as $k => $l ) {
			printf( '<label class="fna-chip"><input type="radio" name="type" value="%s" %s %s data-fna-polltype> %s</label>', esc_attr( $k ), checked( $poll['type'], $k, false ), $locked ? 'disabled' : '', esc_html( $l ) );
		}
		if ( $locked ) {
			echo '<input type="hidden" name="type" value="' . esc_attr( $poll['type'] ) . '">';
		}
		echo '</div></div>';
		echo '<div class="fna-grid"><label class="fna-field fna-span-2"><span>Opens (optional)</span><input type="datetime-local" name="opens" value="' . esc_attr( str_replace( ' ', 'T', $poll['opens'] ) ) . '"></label><label class="fna-field fna-span-2"><span>Closes (optional)</span><input type="datetime-local" name="closes" value="' . esc_attr( str_replace( ' ', 'T', $poll['closes'] ) ) . '"></label></div>';
		echo '<h2>Questions</h2><div data-fna-questions>';
		foreach ( $poll['questions'] as $i => $q ) {
			self::question( $i, $q, $poll['type'], $locked );
		}
		echo '</div>';
		if ( ! $locked ) {
			echo '<p><button type="button" class="fna-btn" data-fna-addq>Add a question</button></p>';
			echo '<template data-fna-qtpl>';
			self::question( '__Q__', array( 'q' => '', 'options' => array( '', '' ) ), $poll['type'], false );
			echo '</template>';
		}
		echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save</button></div></form></section>';
		?>
		<?php \EditorialOS\Newsroom\Assets::style( 'polls' ); ?>
		<?php \EditorialOS\Newsroom\Assets::script( 'polls' ); ?>
		<?php
	}

	private static function question( $i, array $q, $type, $locked ) {
		$ro = $locked ? ' readonly' : '';
		echo '<div class="fna-pollq"><label class="fna-field"><span>Question</span><input type="text" name="q[' . esc_attr( (string) $i ) . '][q]" maxlength="300" value="' . esc_attr( (string) ( $q['q'] ?? '' ) ) . '"' . $ro . '></label><div class="fna-field"><span>Answers <em data-quiz>(tick the right one)</em></span><div data-opts>'; // phpcs:ignore WordPress.Security.EscapeOutput -- $ro is a literal
		foreach ( (array) ( $q['options'] ?? array() ) as $k => $o ) {
			echo '<div class="fna-pollq__opt"><input data-quiz type="radio" name="q[' . esc_attr( (string) $i ) . '][correct]" value="' . esc_attr( (string) $k ) . '" ' . checked( isset( $q['correct'] ) && (int) $q['correct'] === (int) $k, true, false ) . ( $locked ? ' disabled' : '' ) . ' aria-label="Right answer"><input type="text" name="q[' . esc_attr( (string) $i ) . '][options][' . esc_attr( (string) $k ) . ']" maxlength="160" value="' . esc_attr( (string) $o ) . '"' . $ro . '>' . ( $locked ? '' : '<button type="button" class="fna-btn fna-btn--sm" data-fna-delopt aria-label="Remove answer">×</button>' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div>';
		if ( $locked && isset( $q['correct'] ) ) {
			echo '<input type="hidden" name="q[' . esc_attr( (string) $i ) . '][correct]" value="' . (int) $q['correct'] . '">';
		}
		if ( ! $locked ) {
			echo '<button type="button" class="fna-btn fna-btn--sm" data-fna-addopt>Add an answer</button>';
		}
		echo '</div><label class="fna-field" data-quiz><span>Explanation shown after answering (quiz)</span><textarea name="q[' . esc_attr( (string) $i ) . '][explain]" rows="2" maxlength="500">' . esc_textarea( (string) ( $q['explain'] ?? '' ) ) . '</textarea></label>';
		if ( ! $locked ) {
			echo '<button type="button" class="fna-btn fna-btn--sm fna-btn--danger" data-fna-delq>Remove question</button>';
		}
		echo '</div>';
	}

	private static function results( $id ) {
		$poll = Engage::get( $id );
		if ( ! $poll ) {
			Admin::head( 'Poll not found' );
			return;
		}
		$people = Engage::voters( $id );
		Admin::head( 'Results: ' . $poll['title'], ucfirst( Engage::state( $poll ) ) . ' · ' . ( 'quiz' === $poll['type'] ? 'Quiz' : 'Poll' ), '<a class="fna-btn" href="' . esc_url( admin_url( 'admin.php?page=editorialos-polls' ) ) . '">Back to polls</a>' );
		echo '<div class="fna-stats">';
		Admin::stat( 'People taking part', $people );
		if ( 'quiz' === $poll['type'] ) {
			$avg = Engage::average( $poll );
			Admin::stat( 'Average score', null === $avg ? '—' : $avg . ' / ' . count( $poll['questions'] ) );
		}
		echo '</div>';
		$tally = Engage::tally( $id );
		foreach ( $poll['questions'] as $i => $q ) {
			$total = array_sum( $tally[ $i ] ?? array() );
			echo '<section class="fna-card"><h2>' . esc_html( ( $i + 1 ) . '. ' . $q['q'] ) . '</h2><p class="fna-muted">' . esc_html( number_format_i18n( $total ) ) . ' answers</p><table class="fna-table"><tbody>';
			foreach ( $q['options'] as $k => $o ) {
				$n   = $tally[ $i ][ $k ] ?? 0;
				$pct = $total ? round( 100 * $n / $total ) : 0;
				$ok  = 'quiz' === $poll['type'] && isset( $q['correct'] ) && (int) $q['correct'] === (int) $k;
				echo '<tr><td style="width:40%">' . esc_html( $o ) . ( $ok ? ' <span class="fna-badge fna-badge--ok">Right answer</span>' : '' ) . '</td><td><div style="background:var(--fa-line);border-radius:4px;height:10px;overflow:hidden"><div style="height:100%;width:' . (int) $pct . '%;background:var(--fa-accent)"></div></div></td><td style="width:120px;text-align:right">' . (int) $pct . '% · ' . esc_html( number_format_i18n( $n ) ) . '</td></tr>';
			}
			echo '</tbody></table></section>';
		}
	}
}
