<?php
/**
 * Sumcoders Newsroom › E-paper: upload a day's PDF edition and manage recent editions.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Ecopy;
use EditorialOS\Newsroom\Editions;
use EditorialOS\Newsroom\Hubs;
use EditorialOS\Newsroom\Plugin;

defined( 'ABSPATH' ) || exit;

final class Pages_Epaper {

	public static function render() {
		$archive = get_post_type_archive_link( Hubs::CPT );
		Admin::head(
			'E-paper',
			'Generate the day’s e-copy from your published stories, or upload a print edition as a PDF. Readers browse covers at the e-paper archive and read the PDF in their browser. Subscribers-only editions are checked before the file is sent; the files are kept outside the media library, in a private folder with a random name.',
			( $archive ? '<a class="fna-btn" href="' . esc_url( $archive ) . '" target="_blank" rel="noopener">E-paper archive ↗</a>' : '' ) . '<a class="fna-btn" href="' . esc_url( admin_url( 'edit.php?post_type=' . Hubs::CPT ) ) . '">All editions</a>'
		);
		echo '<div class="fna-grid">';
		self::generate_card();
		echo '<section class="fna-card fna-span-2"><h2>Upload an edition</h2>';
		Admin::action_form( 'editorialos_epaper_upload', 'editorialos_epaper_upload', array(), 'enctype="multipart/form-data"' );
		echo '<label class="fna-field"><span>PDF file (up to ' . esc_html( size_format( wp_max_upload_size() ) ) . ')</span><input type="file" name="pdf" accept="application/pdf,.pdf" required></label>';
		echo '<label class="fna-field"><span>Edition date</span><input type="date" name="date" value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" required></label>';
		echo '<label class="fna-field"><span>Title (optional)</span><input type="text" name="title" maxlength="140" placeholder="Blank: “Edition of Monday 7 December 2026”"></label>';
		echo '<div class="fna-field"><span>Cover picture (front page image)</span><div class="fna-media" data-media><input type="hidden" name="cover" value="0"><span class="fna-media-preview">No image</span><button type="button" class="fna-btn" data-media-pick>Choose…</button><button type="button" class="fna-link" data-media-clear hidden>Remove</button></div></div>';
		echo '<label class="fna-check"><input type="checkbox" name="premium" value="1"> Subscribers only</label>';
		echo '<label class="fna-check"><input type="checkbox" name="draft" value="1"> Save as a draft (not visible yet)</label>';
		echo '<p><button class="fna-btn fna-btn--accent" data-busy="Uploading…">Upload edition</button></p></form></section>';

		echo '<section class="fna-card fna-span-2"><h2>Recent editions</h2>';
		$eds = Hubs::editions( 30 );
		if ( ! $eds ) {
			echo '<p class="fna-empty">No editions yet.</p>';
		} else {
			echo '<div class="fna-table-wrap"><table class="fna-table"><thead><tr><th>Date</th><th>Edition</th><th>Access</th><th></th></tr></thead><tbody>';
			foreach ( $eds as $e ) {
				$date = (string) get_post_meta( $e->ID, '_editorialos_ep_date', true );
				$file = Hubs::file_path( $e->ID );
				$gen  = get_post_meta( $e->ID, '_editorialos_ep_generated', true ) ? ' <span class="fna-badge fna-badge--info">' . ( get_post_meta( $e->ID, '_editorialos_ep_auto', true ) ? 'Daily e-copy' : 'Generated' ) . '</span>' . ( (int) get_post_meta( $e->ID, '_editorialos_ep_pages', true ) ? ' <span class="fna-muted">' . (int) get_post_meta( $e->ID, '_editorialos_ep_pages', true ) . ' pages</span>' : '' ) : '';
				echo '<tr><td>' . esc_html( $date ? wp_date( 'j M Y', strtotime( $date . ' 12:00' ) ) : '—' ) . '</td><td><strong>' . esc_html( get_the_title( $e ) ) . '</strong>' . ( 'publish' !== $e->post_status ? ' <span class="fna-badge fna-badge--off">' . esc_html( $e->post_status ) . '</span>' : '' ) . ( $file ? '' : ' <span class="fna-badge fna-badge--bad">PDF missing</span>' ) . $gen . '</td><td>' . ( Hubs::is_premium( $e->ID ) ? '<span class="fna-badge fna-badge--info">Subscribers</span>' : 'Everyone' ) . '</td><td class="fna-row-actions">'; // phpcs:ignore WordPress.Security.EscapeOutput -- $gen holds literals and an (int)
				echo '<a class="fna-btn fna-btn--sm" href="' . esc_url( get_permalink( $e ) ) . '" target="_blank" rel="noopener">View</a><a class="fna-btn fna-btn--sm" href="' . esc_url( (string) get_edit_post_link( $e->ID ) ) . '">Edit</a>';
				if ( current_user_can( 'delete_post', $e->ID ) ) {
					Admin::action_form( 'editorialos_epaper_delete', 'editorialos_epaper_delete_' . $e->ID, array( 'id' => $e->ID ), 'style="display:inline" data-confirm="Delete this edition and its PDF? This cannot be undone."' );
					echo '<button class="fna-btn fna-btn--sm fna-btn--danger">Delete</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section></div>';
	}

	private static function select( $name, array $opts, $val ) {
		$o = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $opts as $k => $label ) {
			$o .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( (string) $val, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $o . '</select>';
	}

	private static function check( $name, $on, $label ) {
		return '<label class="fna-check"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $on, true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	/** Generate an e-copy + daily e-copy settings. */
	private static function generate_card() {
		$o     = Ecopy::options();
		$fonts = Ecopy::fonts();
		echo '<section class="fna-card fna-span-2" id="fn-ecopy"><h2>Generate an e-copy</h2>';
		echo '<p class="fna-muted">Builds a newspaper-style PDF from stories already published on the site: a front page with the masthead, the lead story and teasers pointing to inside pages, then section pages with stories in columns. It is saved as an edition below, with a cover picture made from the front page.</p>';
		if ( empty( $fonts['serif'] ) || empty( $fonts['serifb'] ) ) {
			echo '<div class="fna-notice fna-notice--warn"><p>No fonts were found on this server for the e-copy. Upload <code>DejaVuSerif.ttf</code> and <code>DejaVuSerif-Bold.ttf</code> to <code>wp-content/uploads/editorialos-fonts/</code>.</p></div>';
		}
		Admin::action_form( 'editorialos_ecopy_generate', 'editorialos_ecopy_generate', array(), 'data-ecopy' );
		echo '<div class="fna-cols">';

		echo '<div class="fna-col"><h3 class="fna-h2">Edition</h3>';
		echo '<label class="fna-field"><span>Edition date</span><input type="date" name="date" value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '" required></label>';
		echo '<label class="fna-field"><span>Title (optional)</span><input type="text" name="title" maxlength="140" placeholder="Blank: “Edition of …”"></label>';
		if ( Plugin::on( 'editions' ) ) {
			$langs = array( '' => 'English' );
			foreach ( Editions::LANGS as $code => $l ) {
				$langs[ $code ] = $l[0] . ' (' . $l[1] . ')';
			}
			echo '<label class="fna-field"><span>Language edition</span>' . self::select( 'ec[lang]', $langs, $o['lang'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		}
		echo self::check( 'premium', $o['premium'], 'Subscribers only' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'draft', false, 'Save as a draft (not visible yet)' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'replace', true, 'Replace an earlier generated e-copy for this date' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';

		echo '<div class="fna-col"><h3 class="fna-h2">Layout</h3>';
		echo '<label class="fna-field"><span>Paper size</span>' . self::select( 'ec[paper]', array_map( static fn( $p ) => $p[0], Ecopy::PAPERS ), $o['paper'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<label class="fna-field"><span>Columns</span>' . self::select( 'ec[columns]', array( 0 => 'Automatic for the paper size', 2 => '2', 3 => '3', 4 => '4', 5 => '5', 6 => '6' ), $o['columns'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<label class="fna-field"><span>Story length</span>' . self::select( 'ec[words]', Ecopy::LENGTHS, $o['words'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<label class="fna-field"><span>Masthead</span>' . self::select( 'ec[masthead]', array( 'name' => 'Publication name in type', 'logo' => 'Logo (Settings › Brand)' ), $o['masthead'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'ec[images]', $o['images'], 'Include story pictures' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'ec[gray]', $o['gray'], 'Black and white' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'ec[new_page]', $o['new_page'], 'Start each section on a new page' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></div>';

		echo '<h3 class="fna-h2">Stories</h3>';
		echo '<p><label class="fna-check"><input type="radio" name="ec[mode]" value="auto"' . checked( 'pick' !== $o['mode'], true, false ) . '> Choose automatically by date and section</label> &nbsp; <label class="fna-check"><input type="radio" name="ec[mode]" value="pick"' . checked( 'pick' === $o['mode'], true, false ) . '> Pick the stories myself</label></p>';
		echo '<div data-ecopy-mode="auto"><div class="fna-cols"><div class="fna-col">';
		echo '<label class="fna-field"><span>Which stories</span>' . self::select( 'ec[window]', Ecopy::WINDOWS, $o['window'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<label class="fna-field"><span>Stories per section (most recent first)</span><input type="number" name="ec[per_section]" min="1" max="20" value="' . (int) $o['per_section'] . '"></label>';
		echo '<label class="fna-field"><span>Most stories in the edition</span><input type="number" name="ec[max]" min="1" max="80" value="' . (int) $o['max'] . '"></label>';
		echo '</div><div class="fna-col"><div class="fna-field"><span>Sections, in this order (none ticked: every category, biggest first)</span><input type="hidden" name="ec[sections][]" value=""><div class="fna-chips fna-chips--scroll">';
		$cats = get_categories( array( 'hide_empty' => false, 'orderby' => 'name' ) );
		$pos  = array_flip( (array) $o['sections'] );
		usort( $cats, static fn( $a, $b ) => ( $pos[ $a->term_id ] ?? 999 ) <=> ( $pos[ $b->term_id ] ?? 999 ) ?: strcasecmp( $a->name, $b->name ) );
		foreach ( $cats as $c ) {
			if ( 'uncategorized' === $c->slug ) {
				continue;
			}
			printf( '<label class="fna-chip"><input type="checkbox" name="ec[sections][]" value="%d" %s> %s</label>', (int) $c->term_id, checked( isset( $pos[ $c->term_id ] ), true, false ), esc_html( ( $c->parent ? '— ' : '' ) . $c->name ) );
		}
		echo '</div></div>';
		echo self::check( 'ec[others]', $o['others'], 'Add other stories under “More news”' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></div></div>';

		echo '<div data-ecopy-mode="pick"><div class="fna-field"><span>Stories from the last four days, in the order they will appear</span><div class="fna-chips fna-chips--scroll" style="display:block;max-height:280px">';
		$recent = Ecopy::recent();
		if ( ! $recent ) {
			echo '<p class="fna-empty">No stories published in the last four days.</p>';
		}
		foreach ( $recent as $p ) {
			$cat = get_the_category( $p->ID );
			printf( '<label class="fna-check" style="display:block;margin:4px 0"><input type="checkbox" name="picked[]" value="%d"> %s <span class="fna-muted">— %s, %s</span></label>', (int) $p->ID, esc_html( get_the_title( $p ) ), esc_html( $cat ? $cat[0]->name : '' ), esc_html( get_the_date( 'j M H:i', $p ) ) );
		}
		echo '</div></div></div>';

		echo '<p class="fna-inline-btns"><button class="fna-btn fna-btn--accent" data-busy="Generating…">Generate e-copy</button> <button class="fna-btn" name="preview" value="1" formtarget="_blank">Preview PDF</button> ' . self::check( 'remember', false, 'Keep these settings as the defaults (also used by the daily e-copy)' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</form>';
		\EditorialOS\Newsroom\Assets::script( 'ecopy-mode' );
		echo '</section>';

		// Daily e-copy.
		echo '<section class="fna-card fna-span-2"><h2>Daily e-copy</h2>';
		echo '<p class="fna-muted">Generates today’s edition automatically, once a day after the hour you choose, with the default settings above (tick “Keep these settings as the defaults” when generating to change them). An edition someone uploaded or generated by hand for the day is never replaced.</p>';
		Admin::action_form( 'editorialos_ecopy_auto', 'editorialos_ecopy_auto' );
		$hours = array();
		for ( $h = 0; $h < 24; $h++ ) {
			$hours[ $h ] = sprintf( '%02d:00', $h );
		}
		echo '<div class="fna-cols"><div class="fna-col">';
		echo '<label class="fna-check"><input type="checkbox" name="auto" value="1"' . checked( ! empty( $o['auto'] ), true, false ) . '> Generate an e-copy every day</label>';
		echo '<label class="fna-field"><span>After (site time, ' . esc_html( wp_timezone_string() ) . ')</span>' . self::select( 'auto_hour', $hours, $o['auto_hour'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div><div class="fna-col">';
		echo '<label class="fna-field"><span>Which stories</span>' . self::select( 'auto_window', Ecopy::WINDOWS, $o['auto_window'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<label class="fna-field"><span>When it is ready</span>' . self::select( 'auto_status', array( 'publish' => 'Publish it', 'draft' => 'Keep it as a draft for an editor to check' ), $o['auto_status'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo self::check( 'premium', $o['premium'], 'Subscribers only' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div></div>';
		$last = (string) get_option( Ecopy::LAST, '' );
		echo '<p><button class="fna-btn">Save daily e-copy</button>' . ( $last ? ' <span class="fna-muted">Last daily run: ' . esc_html( wp_date( 'j M Y', strtotime( $last . ' 12:00' ) ) ) . '</span>' : '' ) . '</p></form></section>';
	}
}
