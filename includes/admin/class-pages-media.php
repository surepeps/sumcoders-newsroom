<?php
/**
 * Sumcoders Newsroom › Media Library: the WordPress library with newsroom fields — filter by type, media category,
 * missing alt text / credit and unused files; edit alt text, credit, copyright and category in place;
 * bulk-assign categories and credits; rescan where files are used.
 *
 * @package EditorialOS\Newsroom
 */

namespace EditorialOS\Newsroom\Admin;

use EditorialOS\Newsroom\Media;

defined( 'ABSPATH' ) || exit;

final class Pages_Media {

	const ISSUES = array(
		''         => 'Any',
		'noalt'    => 'Missing alt text',
		'nocredit' => 'Missing credit',
		'unused'   => 'Not used anywhere',
	);

	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification -- read-only filters
		$f = array(
			'type'  => isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '',
			's'     => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'cat'   => isset( $_GET['cat'] ) ? absint( $_GET['cat'] ) : 0,
			'issue' => isset( $_GET['issue'] ) ? sanitize_key( wp_unslash( $_GET['issue'] ) ) : '',
			'view'  => isset( $_GET['view'] ) && 'grid' === $_GET['view'] ? 'grid' : 'list',
			'paged' => isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1,
		);
		// phpcs:enable
		$f['type']  = isset( Media::TYPES[ $f['type'] ] ) ? $f['type'] : '';
		$f['issue'] = isset( self::ISSUES[ $f['issue'] ] ) ? $f['issue'] : '';
		return $f;
	}

	private static function url( array $f, array $change = array() ) {
		$q = array_filter( array_merge( $f, $change, array( 'page' => 'editorialos-media' ) ), static fn( $v ) => '' !== $v && 0 !== $v && null !== $v );
		if ( isset( $q['paged'] ) && 1 === (int) $q['paged'] ) {
			unset( $q['paged'] );
		}
		if ( isset( $q['view'] ) && 'list' === $q['view'] ) {
			unset( $q['view'] );
		}
		return add_query_arg( $q, admin_url( 'admin.php' ) );
	}

	public static function render() {
		$f     = self::filters();
		$can   = Media::can_manage();
		$terms = get_terms( array( 'taxonomy' => Media::TAX, 'hide_empty' => false ) );
		$terms = is_wp_error( $terms ) ? array() : $terms;

		$actions = '<a class="fna-btn" href="' . esc_url( admin_url( 'media-new.php' ) ) . '"><span class="dashicons dashicons-upload" aria-hidden="true"></span> Upload</a>';
		if ( current_user_can( 'upload_files' ) ) {
			$actions .= ' <a class="fna-btn" href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=' . Media::TAX . '&post_type=attachment' ) ) . '">Media categories</a>';
		}
		Admin::head( 'Media Library', 'Every picture, video, audio file and document, with credits, copyright and where each one is used.', $actions );

		// A usage rescan in progress continues itself (one batch per request).
		$rescan = isset( $_GET['editorialos_rescan'] ) ? absint( $_GET['editorialos_rescan'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $rescan && $can ) {
			$total = isset( $_GET['editorialos_rescan_total'] ) ? absint( $_GET['editorialos_rescan_total'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="fna-notice fna-notice--info"><strong>Rescanning usage…</strong> ' . esc_html( number_format_i18n( $rescan ) ) . ' of ' . esc_html( number_format_i18n( $total ) ) . ' posts checked. Keep this page open.</div>';
			Admin::action_form( 'editorialos_media_rescan', 'editorialos_media_rescan', array( 'offset' => $rescan ), 'id="fn-media-rescan-next"' );
			echo '<noscript><button class="fna-btn fna-btn--accent">Continue</button></noscript></form>'; \EditorialOS\Newsroom\Assets::script( 'media-rescan' );
			return;
		}

		$c = Media::counts();
		echo '<div class="fna-stats">';
		Admin::stat( 'All media', $c['all'], self::url( array(), array() ) );
		Admin::stat( 'Images', $c['image'], self::url( array(), array( 'type' => 'image' ) ) );
		Admin::stat( 'Videos', $c['video'], self::url( array(), array( 'type' => 'video' ) ) );
		Admin::stat( 'Audio', $c['audio'], self::url( array(), array( 'type' => 'audio' ) ) );
		Admin::stat( 'Missing alt text', $c['noalt'], self::url( array(), array( 'issue' => 'noalt' ) ) );
		Admin::stat( 'Missing credit', $c['nocredit'], self::url( array(), array( 'issue' => 'nocredit' ) ) );
		Admin::stat( 'Not used', $c['unused'], self::url( array(), array( 'issue' => 'unused' ) ), get_option( 'editorialos_media_scanned' ) ? '' : 'Rescan usage for an exact figure' );
		echo '</div>';

		echo '<nav class="fna-subtabs">';
		foreach ( Media::TYPES as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( self::url( $f, array( 'type' => $k, 'paged' => 1 ) ) ), $k === $f['type'] ? 'is-active' : '', esc_html( $label ) );
		}
		echo '</nav>';

		// Filters (GET).
		echo '<form method="get" class="fna-card fna-media-filters"><input type="hidden" name="page" value="editorialos-media">';
		if ( $f['type'] ) {
			echo '<input type="hidden" name="type" value="' . esc_attr( $f['type'] ) . '">';
		}
		if ( 'grid' === $f['view'] ) {
			echo '<input type="hidden" name="view" value="grid">';
		}
		echo '<label class="fna-field"><span>Search</span><input type="search" name="s" value="' . esc_attr( $f['s'] ) . '" placeholder="File name, title or caption"></label>';
		echo '<label class="fna-field"><span>Media category</span><select name="cat"><option value="0">All categories</option>';
		foreach ( $terms as $t ) {
			printf( '<option value="%d" %s>%s (%d)</option>', (int) $t->term_id, selected( $f['cat'], (int) $t->term_id, false ), esc_html( $t->name ), (int) $t->count );
		}
		echo '</select></label><label class="fna-field"><span>Show</span><select name="issue">';
		foreach ( self::ISSUES as $k => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $f['issue'], $k, false ), esc_html( $label ) );
		}
		echo '</select></label><div class="fna-media-filters__go"><button class="fna-btn fna-btn--accent">Filter</button> <a class="fna-link" href="' . esc_url( admin_url( 'admin.php?page=editorialos-media' ) ) . '">Reset</a></div>';
		echo '<div class="fna-media-view">View: <a href="' . esc_url( self::url( $f, array( 'view' => 'list' ) ) ) . '" class="' . ( 'list' === $f['view'] ? 'is-active' : '' ) . '">List</a> · <a href="' . esc_url( self::url( $f, array( 'view' => 'grid' ) ) ) . '" class="' . ( 'grid' === $f['view'] ? 'is-active' : '' ) . '">Grid</a></div></form>';

		if ( 'unused' === $f['issue'] && ! get_option( 'editorialos_media_scanned' ) ) {
			echo '<div class="fna-notice fna-notice--info">Files used by stories written before the media manager was switched on are only known after a usage rescan.</div>';
		}

		$q = new \WP_Query( Media::query_args( $f ) );

		Admin::form_open( 'media', 'class="fna-media-form"' );
		echo '<section class="fna-card">';
		if ( ! $q->have_posts() ) {
			echo '<p class="fna-empty">No media matches these filters.</p></section></form>';
			self::rescan_card( $can );
			self::style();
			return;
		}

		// Bulk bar.
		echo '<div class="fna-media-bulk"><label class="fna-check"><input type="checkbox" data-fna-media-all> Select all on this page</label>';
		echo '<select name="bulk_cat"><option value="0">Media category…</option>';
		foreach ( $terms as $t ) {
			printf( '<option value="%d">%s</option>', (int) $t->term_id, esc_html( $t->name ) );
		}
		echo '</select><input type="text" name="bulk_new" placeholder="or a new category" maxlength="80">';
		echo '<button class="fna-btn" name="bulk" value="assign">Add to category</button><button class="fna-btn" name="bulk" value="remove">Remove from category</button>';
		echo '<span class="fna-media-bulk__sep"></span><input type="text" name="bulk_credit" placeholder="Credit for selected" maxlength="200"><input type="text" name="bulk_copyright" placeholder="Copyright for selected" maxlength="200"><button class="fna-btn" name="bulk" value="credit">Set credit</button></div>';

		if ( 'grid' === $f['view'] ) {
			echo '<ul class="fna-media-grid">';
			while ( $q->have_posts() ) {
				$q->the_post();
				$id   = get_the_ID();
				$used = count( Media::used_in( $id ) );
				$alt  = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
				$img  = wp_attachment_is_image( $id );
				echo '<li class="fna-media-tile"><label class="fna-media-tile__sel"><input type="checkbox" name="sel[]" value="' . (int) $id . '"><span class="screen-reader-text">Select</span></label>';
				echo '<a class="fna-media-tile__img" href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . ( $img ? wp_get_attachment_image( $id, 'thumbnail', false, array( 'alt' => '' ) ) : '<span class="dashicons dashicons-media-' . esc_attr( self::icon( $id ) ) . '" aria-hidden="true"></span>' ) . '</a>';
				echo '<span class="fna-media-tile__name">' . esc_html( get_the_title() ) . '</span><span class="fna-media-tile__flags">';
				if ( $img && '' === $alt ) {
					echo '<span class="fna-badge fna-badge--bad">No alt</span>';
				}
				if ( '' === Media::meta( $id, 'credit' ) ) {
					echo '<span class="fna-badge fna-badge--info">No credit</span>';
				}
				echo $used ? '<span class="fna-badge fna-badge--ok">Used ' . (int) $used . '×</span>' : '<span class="fna-badge">Unused</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '</span></li>';
			}
			echo '</ul>';
		} else {
			echo '<table class="fna-table fna-media-table"><thead><tr><th class="fna-media-table__sel"><span class="screen-reader-text">Select</span></th><th>File</th><th>Alt text</th><th>Credit</th><th>Copyright / licence</th><th>Category</th><th>Used in</th></tr></thead><tbody>';
			while ( $q->have_posts() ) {
				$q->the_post();
				$id    = get_the_ID();
				$img   = wp_attachment_is_image( $id );
				$cats  = wp_get_object_terms( $id, Media::TAX, array( 'fields' => 'ids' ) );
				$cat   = ! is_wp_error( $cats ) && $cats ? (int) $cats[0] : 0;
				$used  = Media::used_in( $id );
				$edit  = current_user_can( 'edit_post', $id );
				$dis   = $edit ? '' : ' disabled';
				$meta  = wp_get_attachment_metadata( $id );
				$dims  = $img && ! empty( $meta['width'] ) ? (int) $meta['width'] . '×' . (int) $meta['height'] : strtoupper( (string) pathinfo( (string) get_attached_file( $id ), PATHINFO_EXTENSION ) );
				echo '<tr><td><input type="checkbox" name="sel[]" value="' . (int) $id . '"' . $dis . ' aria-label="Select ' . esc_attr( get_the_title() ) . '"></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td class="fna-media-file"><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . ( $img ? wp_get_attachment_image( $id, array( 60, 60 ), false, array( 'alt' => '' ) ) : '<span class="dashicons dashicons-media-' . esc_attr( self::icon( $id ) ) . '" aria-hidden="true"></span>' ) . '</a><span><strong>' . esc_html( get_the_title() ) . '</strong><small>' . esc_html( $dims . ' · ' . get_the_date( 'j M Y' ) . ' · ' . get_the_author() ) . '</small></span></td>';
				echo '<td>' . ( $img ? '<input type="text" name="m[' . (int) $id . '][alt]" value="' . esc_attr( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) . '" maxlength="250" placeholder="Describe the picture"' . $dis . '>' : '<span class="fna-muted">—</span>' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td><input type="text" name="m[' . (int) $id . '][credit]" value="' . esc_attr( Media::meta( $id, 'credit' ) ) . '" maxlength="200"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td><input type="text" name="m[' . (int) $id . '][copyright]" value="' . esc_attr( Media::meta( $id, 'copyright' ) ) . '" maxlength="200"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput
				echo '<td><select name="m[' . (int) $id . '][cat]"' . $dis . '><option value="0">—</option>'; // phpcs:ignore WordPress.Security.EscapeOutput
				foreach ( $terms as $t ) {
					printf( '<option value="%d" %s>%s</option>', (int) $t->term_id, selected( $cat, (int) $t->term_id, false ), esc_html( $t->name ) );
				}
				echo '</select></td><td>';
				if ( $used ) {
					$links = array();
					foreach ( array_slice( $used, 0, 3 ) as $pid ) {
						$links[] = '<a href="' . esc_url( (string) get_edit_post_link( $pid ) ) . '">' . esc_html( wp_trim_words( get_the_title( $pid ) ? get_the_title( $pid ) : '#' . $pid, 6, '…' ) ) . '</a>';
					}
					echo implode( '<br>', $links ) . ( count( $used ) > 3 ? '<br><small>+' . ( count( $used ) - 3 ) . ' more</small>' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput
				} else {
					echo '<span class="fna-badge">Unused</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<div class="fna-savebar"><button class="fna-btn fna-btn--accent">Save changes</button></div>';
		}
		wp_reset_postdata();
		echo '</section></form>';
		Admin::pager( (int) $q->found_posts, 40, $f['paged'], array_filter( array( 'page' => 'editorialos-media', 'type' => $f['type'], 's' => $f['s'], 'cat' => $f['cat'], 'issue' => $f['issue'], 'view' => 'grid' === $f['view'] ? 'grid' : '' ) ) );
		self::rescan_card( $can );
		self::style();
	}

	private static function icon( $id ) {
		$mime = (string) get_post_mime_type( $id );
		if ( str_starts_with( $mime, 'video' ) ) {
			return 'video';
		}
		if ( str_starts_with( $mime, 'audio' ) ) {
			return 'audio';
		}
		if ( str_contains( $mime, 'pdf' ) || str_starts_with( $mime, 'text' ) ) {
			return 'document';
		}
		return 'default';
	}

	private static function rescan_card( $can ) {
		if ( ! $can ) {
			return;
		}
		$last = (int) get_option( 'editorialos_media_scanned', 0 );
		echo '<section class="fna-card"><div class="fna-card-head"><h2>Where files are used</h2></div><p class="fna-muted">Usage updates whenever a story or page is saved. Rescan to include everything written earlier' . ( $last ? ' (last rescan ' . esc_html( human_time_diff( $last ) ) . ' ago)' : '' ) . '.</p>';
		Admin::action_form( 'editorialos_media_rescan', 'editorialos_media_rescan', array( 'offset' => 0 ) );
		echo '<button class="fna-btn">Rescan usage</button></form></section>';
	}

	private static function style() {
		?>
		<?php \EditorialOS\Newsroom\Assets::style( 'media-library' ); ?>
		<?php \EditorialOS\Newsroom\Assets::script( 'media-select' ); ?>
		<?php
	}
}
