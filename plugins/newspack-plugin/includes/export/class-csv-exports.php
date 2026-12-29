<?php
/**
 * Newspack CSV exports controller.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

// The export dialog offers the site's user meta keys, so this loads with the
// controller rather than with the WooCommerce-dependent exporters.
require_once __DIR__ . '/class-user-meta-columns.php';

/**
 * Batched CSV exports of WooCommerce Subscriptions and WP users, triggered
 * from the admin list tables and exporting the current filtered view, and of
 * the readers the Audience > Readers screen lists, triggered from that screen.
 *
 * The export is AJAX-stepped (WooCommerce product-exporter style): the
 * browser drives one page per request against wp_ajax_newspack_csv_export,
 * the exporter appends rows to a temp file under
 * uploads/newspack-csv-exports/, and a nonce-protected download streams and
 * deletes the file. A daily cron sweeps abandoned files.
 */
final class CSV_Exports {

	/**
	 * AJAX action driving the stepped export.
	 */
	const AJAX_ACTION = 'newspack_csv_export';

	/**
	 * AJAX action rebuilding the offered user meta key list.
	 */
	const REFRESH_AJAX_ACTION = 'newspack_csv_export_refresh_meta_keys';

	/**
	 * AJAX action deleting the files of an export stopped partway through.
	 */
	const STOP_AJAX_ACTION = 'newspack_csv_export_stop';

	/**
	 * Nonce action for the AJAX steps.
	 */
	const AJAX_NONCE_ACTION = 'newspack-csv-export';

	/**
	 * GET action for the file download.
	 */
	const DOWNLOAD_ACTION = 'newspack_download_csv_export';

	/**
	 * Nonce action for the file download.
	 */
	const DOWNLOAD_NONCE_ACTION = 'newspack-csv-export-download';

	/**
	 * Cron hook sweeping abandoned export files.
	 */
	const CLEANUP_CRON_HOOK = 'newspack_csv_export_cleanup';

	/**
	 * Subdirectory of uploads holding in-progress export files.
	 */
	const EXPORTS_DIR = 'newspack-csv-exports';

	/**
	 * Export types whose button rendered on this screen, so the footer knows
	 * which dialogs to print.
	 *
	 * @var string[]
	 */
	private static $rendered_types = [];

	/**
	 * Field delimiters offered in the export modal, as form value => character.
	 * Posting a key rather than the character keeps a tab intact through form
	 * encoding.
	 */
	const DELIMITERS = [
		'comma'     => ',',
		'semicolon' => ';',
		'tab'       => "\t",
		'pipe'      => '|',
	];

	/**
	 * Date formats offered in the export modal, beyond the default and a
	 * custom PHP format string.
	 */
	const DATE_FORMATS = [ 'Y-m-d H:i:s', 'Y-m-d', 'm/d/Y', 'd/m/Y', 'M j, Y' ];

	/**
	 * Longest custom date format string accepted.
	 */
	const MAX_CUSTOM_DATE_FORMAT_LENGTH = 32;

	/**
	 * The date format a CSV date column is written in unless the export picks
	 * another one.
	 */
	const DEFAULT_DATE_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Timestamp the date-format options are previewed with in the dialog
	 * (2026-03-04 17:01:29 UTC), chosen so day and month can't be confused.
	 */
	const DATE_FORMAT_SAMPLE = 1772643689;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		// Export buttons on the three list tables (HPOS subscriptions, legacy
		// CPT subscriptions, users).
		\add_action( 'woocommerce_order_list_table_extra_tablenav', [ __CLASS__, 'render_subscriptions_button_hpos' ], 10, 2 );
		\add_action( 'manage_posts_extra_tablenav', [ __CLASS__, 'render_subscriptions_button_cpt' ] );
		\add_action( 'manage_users_extra_tablenav', [ __CLASS__, 'render_users_button' ] );

		\add_action( 'admin_footer', [ __CLASS__, 'render_export_modals' ] );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_enqueue_scripts' ] );
		\add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'ajax_export' ] );
		\add_action( 'wp_ajax_' . self::REFRESH_AJAX_ACTION, [ __CLASS__, 'ajax_refresh_meta_keys' ] );
		\add_action( 'wp_ajax_' . self::STOP_AJAX_ACTION, [ __CLASS__, 'ajax_stop_export' ] );
		\add_action( 'admin_init', [ __CLASS__, 'download_export_file' ] );

		// The cleanup sweep is armed lazily by the first export (see
		// schedule_cleanup()); sites that never export keep a clean cron array.
		\add_action( self::CLEANUP_CRON_HOOK, [ __CLASS__, 'cleanup_stale_files' ] );
		\register_deactivation_hook( NEWSPACK_PLUGIN_FILE, [ __CLASS__, 'cron_deactivate' ] );
		if ( defined( 'NEWSPACK_CRON_DISABLE' ) && is_array( NEWSPACK_CRON_DISABLE ) && in_array( self::CLEANUP_CRON_HOOK, NEWSPACK_CRON_DISABLE, true ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/oauth/class-oauth-transients.php.
			\add_action( 'init', [ __CLASS__, 'cron_deactivate' ] );
		}
	}

	/**
	 * Whether the current user may run an export of the given type.
	 *
	 * The users export additionally requires manage_woocommerce because the
	 * CSV carries WooCommerce billing PII (addresses, phone numbers) that
	 * list_users alone does not imply access to.
	 *
	 * The readers export needs both the Readers screen's capability and the
	 * store's, since it carries what each guards: who the readers are, and
	 * their billing details. It also needs the content gates feature, which
	 * the Readers screen itself depends on.
	 *
	 * @param string $type Export type: 'subscriptions', 'users' or 'readers'.
	 * @return bool
	 */
	public static function current_user_can_export( string $type ): bool {
		if ( 'subscriptions' === $type ) {
			return \current_user_can( 'manage_woocommerce' ) && function_exists( 'wcs_get_subscriptions' );
		}
		if ( 'users' === $type ) {
			// The WooCommerce check matters beyond loading the exporter framework:
			// manage_woocommerce persists on the administrator role after WC is
			// deactivated, which would otherwise render a dead button.
			return class_exists( 'WooCommerce' ) && \current_user_can( 'list_users' ) && \current_user_can( 'manage_woocommerce' );
		}
		if ( 'readers' === $type ) {
			return class_exists( 'WooCommerce' )
				&& function_exists( 'wcs_get_subscriptions' )
				&& Content_Gate::is_newspack_feature_enabled()
				&& \current_user_can( 'manage_woocommerce' )
				&& \current_user_can( Capabilities::MANAGE_ACCESS_CONTROL );
		}
		return false;
	}

	/**
	 * What the export dialogs with the print option offer: the file format
	 * choices (see get_file_format_options()), and what the print notice needs.
	 *
	 * Both the PHP subscriptions dialog and the Readers screen's React dialog
	 * read this, so the two can't drift apart.
	 *
	 * `printProducts` says whether any product is print. While none is, it also
	 * lists the shipping products nobody marked, for the notice both dialogs
	 * show in that state.
	 * It costs a query over the store's products, so it is computed only when
	 * this is called, and only the screens that render one of those dialogs
	 * call it: the subscriptions list, and the Readers screen for a user who
	 * may export (Subscribers_Wizard::get_script_data()). The users list's
	 * dialog has no print option and takes get_file_format_options() alone.
	 *
	 * @return array{delimiters: array<string,string>, dateFormats: array<string,string>, printProducts: array{hasAny: bool, unmarked: array{items: array<int, array{id: int, name: string, editUrl: string}>, total: int}}}
	 */
	public static function get_modal_options(): array {
		$has_any = ! empty( Print_Products::get_print_product_ids() );
		return self::get_file_format_options() + [
			'printProducts' => [
				'hasAny'   => $has_any,
				'unmarked' => $has_any
					? [
						'items' => [],
						'total' => 0,
					]
					: Print_Products::get_unmarked_shipping_products(),
			],
		];
	}

	/**
	 * The delimiter and date-format choices every export dialog offers.
	 *
	 * Keys are what the form posts (and what sanitize_export_config()
	 * accepts); values are the labels to show.
	 *
	 * @return array{delimiters: array<string,string>, dateFormats: array<string,string>}
	 */
	private static function get_file_format_options(): array {
		$delimiter_labels = [
			'comma'     => \__( 'Comma', 'newspack-plugin' ),
			'semicolon' => \__( 'Semicolon', 'newspack-plugin' ),
			'tab'       => \__( 'Tab', 'newspack-plugin' ),
			'pipe'      => \__( 'Pipe', 'newspack-plugin' ),
		];

		$delimiters = [];
		foreach ( array_keys( self::DELIMITERS ) as $key ) {
			$delimiters[ $key ] = $delimiter_labels[ $key ] ?? $key;
		}

		$date_formats = [];
		foreach ( self::DATE_FORMATS as $format ) {
			$date_formats[ $format ] = sprintf(
				/* translators: 1: a sample date, 2: the PHP date format producing it. */
				\__( '%1$s (%2$s)', 'newspack-plugin' ),
				gmdate( $format, self::DATE_FORMAT_SAMPLE ),
				$format
			);
		}

		return [
			'delimiters'  => $delimiters,
			'dateFormats' => $date_formats,
		];
	}

	/**
	 * Sanitize the export options posted from the export modal.
	 *
	 * Everything the exporters read from the config passes through here, so a
	 * value that fails validation is dropped rather than reaching a query or a
	 * date() call.
	 *
	 * The readers export keeps only the delimiter, the date format and "Print
	 * subscriptions only": the Readers screen's own filters choose its rows,
	 * and the screen has no print filter.
	 *
	 * @param array  $raw  Raw config params.
	 * @param string $type Export type: 'subscriptions', 'users' or 'readers'.
	 * @return array Sanitized config.
	 */
	public static function sanitize_export_config( array $raw, string $type ): array {
		// Both surfaces post this. It is what separates "the admin cleared the
		// selection" from "no selection was ever made": an unchecked checkbox
		// group posts nothing at all, so without it an emptied dialog would be
		// indistinguishable from a bare button press and would silently fall
		// back to the list's own filter.
		$config = [ 'selection_submitted' => ! empty( $raw['selection_submitted'] ) ];

		foreach ( [ 'date_from', 'date_to' ] as $key ) {
			$date = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? trim( $raw[ $key ] ) : '';
			if ( self::is_valid_date( $date ) ) {
				$config[ $key ] = $date;
			}
		}
		// A reversed range would silently export nothing; read it as the range
		// the admin meant.
		if ( ! empty( $config['date_from'] ) && ! empty( $config['date_to'] ) && $config['date_from'] > $config['date_to'] ) {
			[ $config['date_from'], $config['date_to'] ] = [ $config['date_to'], $config['date_from'] ];
		}

		$delimiter_key = isset( $raw['delimiter'] ) && is_string( $raw['delimiter'] ) ? \sanitize_key( $raw['delimiter'] ) : '';
		if ( isset( self::DELIMITERS[ $delimiter_key ] ) ) {
			$config['delimiter'] = self::DELIMITERS[ $delimiter_key ];
		}

		$config['date_format'] = self::sanitize_date_format( $raw );

		// "Print subscriptions only", offered by both exports of subscription rows.
		if ( 'subscriptions' === $type || 'readers' === $type ) {
			$config['print_only'] = ! empty( $raw['print_only'] );
		}
		if ( 'readers' === $type ) {
			return array_intersect_key( $config, array_flip( [ 'delimiter', 'date_format', 'print_only' ] ) );
		}
		if ( 'users' === $type ) {
			$config['meta_keys'] = User_Meta_Columns::sanitize_keys( self::collect_meta_keys( $raw ) );
			$config['roles']     = self::sanitize_roles( $raw['roles'] ?? [] );
		}
		if ( 'subscriptions' === $type ) {
			$config['statuses']   = self::sanitize_statuses( $raw['statuses'] ?? [] );
			$config['per_member']            = ! empty( $raw['per_member'] );
			$config['include_complimentary'] = ! empty( $raw['include_complimentary'] );
		}

		return $config;
	}

	/**
	 * The meta keys an export asked for: the ones picked from the list, plus
	 * the ones typed into the field the dialog shows when the list is capped.
	 *
	 * Typed keys are only a way to name a key the list is too short to carry;
	 * what may actually be exported is still settled by
	 * User_Meta_Columns::sanitize_keys().
	 *
	 * @param array $raw Raw config params.
	 * @return array Requested meta keys.
	 */
	private static function collect_meta_keys( array $raw ): array {
		$keys = isset( $raw['meta_keys'] ) && is_array( $raw['meta_keys'] ) ? $raw['meta_keys'] : [];
		if ( empty( $raw['meta_keys_extra'] ) || ! is_string( $raw['meta_keys_extra'] ) ) {
			return $keys;
		}
		$typed = preg_split( '/[,\r\n]+/', $raw['meta_keys_extra'] );
		$typed = array_filter( array_map( 'trim', is_array( $typed ) ? $typed : [] ), 'strlen' );
		return array_merge( $keys, array_values( $typed ) );
	}

	/**
	 * Whether a string is a real calendar date in Y-m-d form.
	 *
	 * @param string $date Candidate date.
	 * @return bool
	 */
	private static function is_valid_date( string $date ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches ) ) {
			return false;
		}
		return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
	}

	/**
	 * Resolve the date format for an export: one of the offered formats, a
	 * custom PHP format string, or the default.
	 *
	 * @param array $raw Raw config params.
	 * @return string PHP date format string.
	 */
	private static function sanitize_date_format( array $raw ): string {
		$format = isset( $raw['date_format'] ) && is_string( $raw['date_format'] ) ? trim( $raw['date_format'] ) : '';
		if ( 'custom' === $format ) {
			$custom = isset( $raw['date_format_custom'] ) && is_string( $raw['date_format_custom'] )
				? \sanitize_text_field( $raw['date_format_custom'] )
				: '';
			// Cut by characters, not bytes: the input's maxlength counts
			// characters too, and a byte cut can split a multibyte separator
			// and put invalid UTF-8 into every date cell.
			$custom = mb_substr( $custom, 0, self::MAX_CUSTOM_DATE_FORMAT_LENGTH );
			return '' !== $custom ? $custom : self::DEFAULT_DATE_FORMAT;
		}
		return in_array( $format, self::DATE_FORMATS, true ) ? $format : self::DEFAULT_DATE_FORMAT;
	}

	/**
	 * Sanitize the selected roles against the roles the site actually has.
	 *
	 * @param mixed $roles Raw roles param.
	 * @return string[]
	 */
	private static function sanitize_roles( $roles ): array {
		if ( ! is_array( $roles ) ) {
			return [];
		}
		$known = array_keys( \wp_roles()->get_names() );
		return array_values( array_intersect( array_map( '\sanitize_key', array_filter( $roles, 'is_scalar' ) ), $known ) );
	}

	/**
	 * Sanitize the selected subscription statuses against the registered ones.
	 *
	 * @param mixed $statuses Raw statuses param.
	 * @return string[]
	 */
	private static function sanitize_statuses( $statuses ): array {
		if ( ! is_array( $statuses ) || ! function_exists( 'wcs_get_subscription_statuses' ) ) {
			return [];
		}
		$known     = array_keys( \wcs_get_subscription_statuses() );
		$sanitized = [];
		foreach ( $statuses as $status ) {
			if ( ! is_scalar( $status ) ) {
				continue;
			}
			$status = \wcs_sanitize_subscription_status_key( (string) $status );
			if ( in_array( $status, $known, true ) ) {
				$sanitized[] = $status;
			}
		}
		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Generate a temp filename for an export run. The random suffix makes the
	 * in-progress file path unguessable; the type prefix binds the filename to
	 * its export type (see validate_export_filename()).
	 *
	 * @param string $type Export type: 'subscriptions', 'users' or 'readers'.
	 * @return string
	 */
	public static function generate_export_filename( string $type ): string {
		return sprintf( 'newspack-%s-export-%s-%s.csv', $type, gmdate( 'Y-m-d' ), \wp_generate_password( 12, false, false ) );
	}

	/**
	 * Whether a client-supplied filename belongs to the given export type.
	 *
	 * Capability checks are per-type, so a filename must not be allowed to
	 * cross types (e.g. a subscriptions-capable user replaying a users-export
	 * filename through the subscriptions download path).
	 *
	 * @param string $filename Sanitized filename.
	 * @param string $type     Export type: 'subscriptions', 'users' or 'readers'.
	 * @return bool
	 */
	public static function validate_export_filename( string $filename, string $type ): bool {
		return 0 === strpos( $filename, "newspack-{$type}-export-" );
	}

	/**
	 * Load WooCommerce's batch exporter abstract and the Newspack exporter
	 * classes. WC only loads the abstracts on demand, so this must run inside
	 * the AJAX/download/CLI handlers, never at plugin boot.
	 *
	 * @return bool False when WooCommerce (or its export framework) is unavailable.
	 */
	public static function load_exporter_dependencies(): bool {
		if ( ! defined( 'WC_ABSPATH' ) ) {
			return false;
		}
		if ( ! class_exists( 'WC_CSV_Batch_Exporter', false ) ) {
			$abstract = WC_ABSPATH . 'includes/export/abstract-wc-csv-batch-exporter.php';
			// Guards against WC restructuring the export framework: degrade to
			// a clear error instead of a fatal.
			if ( ! file_exists( $abstract ) ) {
				return false;
			}
			require_once $abstract;
		}
		require_once __DIR__ . '/class-subscription-rows-exporter.php';
		require_once __DIR__ . '/class-subscriptions-csv-exporter.php';
		require_once __DIR__ . '/class-readers-csv-exporter.php';
		require_once __DIR__ . '/class-users-csv-exporter.php';
		return true;
	}

	/**
	 * Get an exporter instance for a type.
	 *
	 * @param string $type Export type: 'subscriptions', 'users' or 'readers'.
	 * @return CSV_Batch_Exporter|null
	 */
	public static function get_exporter( string $type ): ?CSV_Batch_Exporter {
		if ( ! self::load_exporter_dependencies() ) {
			return null;
		}
		if ( 'subscriptions' === $type ) {
			return new Subscriptions_CSV_Exporter();
		}
		if ( 'users' === $type ) {
			return new Users_CSV_Exporter();
		}
		if ( 'readers' === $type ) {
			return new Readers_CSV_Exporter();
		}
		return null;
	}

	/**
	 * Render the export button on the HPOS subscriptions list.
	 *
	 * @param string $order_type Order type of the list table.
	 * @param string $which      'top' or 'bottom'.
	 */
	public static function render_subscriptions_button_hpos( $order_type, $which ) {
		if ( 'shop_subscription' !== $order_type || 'top' !== $which ) {
			return;
		}
		if ( ! self::current_user_can_export( 'subscriptions' ) ) {
			return;
		}
		self::render_export_button( 'subscriptions' );
	}

	/**
	 * Render the export button on the legacy CPT subscriptions list.
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	public static function render_subscriptions_button_cpt( $which ) {
		if ( 'top' !== $which || 'shop_subscription' !== ( $GLOBALS['typenow'] ?? '' ) ) {
			return;
		}
		if ( ! self::current_user_can_export( 'subscriptions' ) ) {
			return;
		}
		self::render_export_button( 'subscriptions' );
	}

	/**
	 * Render the export button on the users list.
	 *
	 * @param string $which 'top' or 'bottom'.
	 */
	public static function render_users_button( $which ) {
		if ( 'top' !== $which || ! self::current_user_can_export( 'users' ) ) {
			return;
		}
		self::render_export_button( 'users' );
	}

	/**
	 * Render an export button with its status element.
	 *
	 * The export follows the list's current filters; list sorting is not
	 * carried over (rows are ordered by ID for stable pagination). It is a
	 * point-in-time snapshot: rows added while it runs land past the moving
	 * window, and rows that leave the filtered set mid-run trigger the
	 * incomplete-export notice in ajax_export().
	 *
	 * @param string $type Export type: 'subscriptions' or 'users'.
	 */
	private static function render_export_button( string $type ) {
		printf(
			'<div class="alignleft actions newspack-csv-export-wrap"><button type="button" class="button newspack-csv-export" data-export="%1$s" aria-haspopup="dialog">%2$s</button><span class="newspack-csv-export__status" hidden></span><span class="newspack-csv-export__announce screen-reader-text" role="status"></span></div>',
			\esc_attr( $type ),
			\esc_html__( 'Export CSV', 'newspack-plugin' )
		);
		self::$rendered_types[] = $type;
	}

	/**
	 * Print the export dialogs for the buttons this screen rendered.
	 *
	 * They belong in the footer rather than beside their button: every list
	 * table sits inside its own <form>, and a nested <form> is dropped by the
	 * HTML parser, leaving a dialog with no fields to submit.
	 */
	public static function render_export_modals() {
		foreach ( array_unique( self::$rendered_types ) as $type ) {
			self::render_export_modal( $type );
		}
	}

	/**
	 * Render the export options dialog for a list table.
	 *
	 * The controls are prefilled from the filters already applied to the list,
	 * so the dialog narrows an existing view rather than starting from scratch.
	 *
	 * @param string $type Export type: 'subscriptions' or 'users'.
	 */
	private static function render_export_modal( string $type ) {
		$id     = 'newspack-csv-export-modal-' . $type;
		$config = self::get_prefilled_config( $type );

		$modal_options = 'subscriptions' === $type ? self::get_modal_options() : self::get_file_format_options();
		?>
		<dialog class="newspack-csv-export-modal" id="<?php echo \esc_attr( $id ); ?>" aria-labelledby="<?php echo \esc_attr( $id ); ?>-title" aria-describedby="<?php echo \esc_attr( $id ); ?>-desc">
			<form method="dialog" class="newspack-csv-export-modal__form">
				<h2 id="<?php echo \esc_attr( $id ); ?>-title">
					<?php echo 'users' === $type ? \esc_html__( 'Export users', 'newspack-plugin' ) : \esc_html__( 'Export subscriptions', 'newspack-plugin' ); ?>
				</h2>
				<p class="description" id="<?php echo \esc_attr( $id ); ?>-desc"><?php \esc_html_e( 'A point-in-time snapshot of the rows these options select. List sorting is not applied.', 'newspack-plugin' ); ?></p>

				<?php // Tells the server the options below were actually submitted; see sanitize_export_config(). ?>
				<input type="hidden" name="selection_submitted" value="1">

				<fieldset class="newspack-csv-export-modal__field newspack-csv-export-modal__field--dates">
					<legend><?php echo 'users' === $type ? \esc_html__( 'Registered', 'newspack-plugin' ) : \esc_html__( 'Created', 'newspack-plugin' ); ?></legend>
					<label for="<?php echo \esc_attr( $id ); ?>-date-from"><?php echo \esc_html_x( 'from', 'start of a date range', 'newspack-plugin' ); ?></label>
					<input type="date" id="<?php echo \esc_attr( $id ); ?>-date-from" name="date_from" value="<?php echo \esc_attr( $config['date_from'] ); ?>">
					<label for="<?php echo \esc_attr( $id ); ?>-date-to"><?php echo \esc_html_x( 'to', 'end of a date range', 'newspack-plugin' ); ?></label>
					<input type="date" id="<?php echo \esc_attr( $id ); ?>-date-to" name="date_to" value="<?php echo \esc_attr( $config['date_to'] ); ?>">
				</fieldset>

				<?php if ( 'users' === $type ) : ?>
					<fieldset class="newspack-csv-export-modal__field" aria-describedby="<?php echo \esc_attr( $id ); ?>-roles-desc">
						<legend><?php \esc_html_e( 'Roles', 'newspack-plugin' ); ?></legend>
						<p class="description" id="<?php echo \esc_attr( $id ); ?>-roles-desc">
							<?php
							echo $config['filter_unrepresented']
								? \esc_html__( 'Leave all unchecked to keep the current list filter. This view has no checkbox here.', 'newspack-plugin' )
								: \esc_html__( 'Leave all unchecked to export every role.', 'newspack-plugin' );
							?>
						</p>
						<div class="newspack-csv-export-modal__checkboxes">
							<?php foreach ( \wp_roles()->get_names() as $role => $label ) : ?>
								<label>
									<input type="checkbox" name="roles[]" value="<?php echo \esc_attr( $role ); ?>" <?php \checked( in_array( $role, $config['roles'], true ) ); ?>>
									<?php echo \esc_html( \translate_user_role( $label ) ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
					<?php $meta_keys = User_Meta_Columns::get_available_keys(); ?>
					<?php if ( ! empty( $meta_keys ) ) : ?>
						<div class="newspack-csv-export-modal__field">
							<label for="<?php echo \esc_attr( $id ); ?>-meta-keys"><?php \esc_html_e( 'Extra user meta', 'newspack-plugin' ); ?></label>
							<p class="description" id="<?php echo \esc_attr( $id ); ?>-meta-keys-desc">
								<?php \esc_html_e( 'Adds one column per key, headed by the key itself. Registration fields collected by Memberships or a form plugin live here.', 'newspack-plugin' ); ?>
							</p>
							<select
								id="<?php echo \esc_attr( $id ); ?>-meta-keys"
								class="newspack-csv-export-modal__meta-keys"
								name="meta_keys[]"
								aria-describedby="<?php echo \esc_attr( $id ); ?>-meta-keys-desc"
								multiple
								size="6"
							>
								<?php foreach ( $meta_keys as $meta_key ) : ?>
									<option value="<?php echo \esc_attr( $meta_key ); ?>"><?php echo \esc_html( $meta_key ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="newspack-csv-export-modal__meta-keys-actions">
								<button type="button" class="button button-secondary newspack-csv-export-modal__meta-keys-refresh">
									<?php \esc_html_e( 'Refresh list', 'newspack-plugin' ); ?>
								</button>
								<span class="newspack-csv-export-modal__meta-keys-refresh-status" role="status" aria-live="polite"></span>
							</p>
							<p
								class="description newspack-csv-export-modal__meta-keys-extra-desc"
								id="<?php echo \esc_attr( $id ); ?>-meta-keys-extra-desc"
							>
								<?php echo \esc_html( self::get_meta_keys_hint( User_Meta_Columns::keys_were_capped() ) ); ?>
							</p>
							<input
								type="text"
								id="<?php echo \esc_attr( $id ); ?>-meta-keys-extra"
								class="newspack-csv-export-modal__meta-keys-extra"
								name="meta_keys_extra"
								aria-describedby="<?php echo \esc_attr( $id ); ?>-meta-keys-extra-desc"
								value=""
							>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( 'subscriptions' === $type && function_exists( 'wcs_get_subscription_statuses' ) ) : ?>
					<fieldset class="newspack-csv-export-modal__field" aria-describedby="<?php echo \esc_attr( $id ); ?>-statuses-desc">
						<legend><?php \esc_html_e( 'Statuses', 'newspack-plugin' ); ?></legend>
						<p class="description" id="<?php echo \esc_attr( $id ); ?>-statuses-desc">
							<?php
							echo $config['filter_unrepresented']
								? \esc_html__( 'Leave all unchecked to keep the current list filter. This view has no checkbox here.', 'newspack-plugin' )
								: \esc_html__( 'Leave all unchecked to export every status.', 'newspack-plugin' );
							?>
						</p>
						<div class="newspack-csv-export-modal__checkboxes">
							<?php foreach ( \wcs_get_subscription_statuses() as $status => $label ) : ?>
								<label>
									<input type="checkbox" name="statuses[]" value="<?php echo \esc_attr( $status ); ?>" <?php \checked( in_array( $status, $config['statuses'], true ) ); ?>>
									<?php echo \esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>
				<?php endif; ?>

				<?php if ( 'subscriptions' === $type ) : ?>
					<div class="newspack-csv-export-modal__field">
						<label>
							<input type="checkbox" name="per_member" value="1" aria-describedby="<?php echo \esc_attr( $id ); ?>-per-member-desc">
							<?php \esc_html_e( 'One row per member', 'newspack-plugin' ); ?>
						</label>
						<p class="description" id="<?php echo \esc_attr( $id ); ?>-per-member-desc">
							<?php \esc_html_e( 'Adds a row for each member of a group subscription, after the owner\'s row. A gift is listed under its recipient instead of its buyer. Each row names the reader, whether they own the subscription, received it as a gift, or belong to its group, and the group\'s name. Rows follow the status selection: choose Active and Pending Cancellation to list only readers who have access now.', 'newspack-plugin' ); ?>
						</p>
					</div>
					<div class="newspack-csv-export-modal__field">
						<label>
							<input type="checkbox" name="include_complimentary" value="1" aria-describedby="<?php echo \esc_attr( $id ); ?>-include-complimentary-desc">
							<?php \esc_html_e( 'Include complimentary subscriptions', 'newspack-plugin' ); ?>
						</label>
						<p class="description" id="<?php echo \esc_attr( $id ); ?>-include-complimentary-desc">
							<?php \esc_html_e( 'Complimentary subscriptions grant access an admin gave for free. They are left out unless this is checked or the list is filtered to show them.', 'newspack-plugin' ); ?>
						</p>
					</div>
					<?php
					// While nothing is marked, the checkbox is also described by the warning that it exports an empty file.
					$print_only_described_by = $id . '-print-only-desc' . ( $modal_options['printProducts']['hasAny'] ? '' : ' ' . $id . '-print-only-warning' );
					?>
					<div class="newspack-csv-export-modal__field">
						<label>
							<input type="checkbox" name="print_only" value="1" aria-describedby="<?php echo \esc_attr( $print_only_described_by ); ?>">
							<?php \esc_html_e( 'Print subscriptions only', 'newspack-plugin' ); ?>
						</label>
						<p class="description" id="<?php echo \esc_attr( $id ); ?>-print-only-desc">
							<?php \esc_html_e( 'Print rows come from subscription products marked “Includes print delivery”.', 'newspack-plugin' ); ?>
						</p>
						<?php
						if ( ! $modal_options['printProducts']['hasAny'] ) {
							self::render_print_products_notice( $modal_options['printProducts']['unmarked'], $id . '-print-only-warning' );
						}
						?>
					</div>
				<?php endif; ?>

				<div class="newspack-csv-export-modal__field">
					<label for="<?php echo \esc_attr( $id ); ?>-delimiter"><?php \esc_html_e( 'Separate fields by', 'newspack-plugin' ); ?></label>
					<select id="<?php echo \esc_attr( $id ); ?>-delimiter" name="delimiter">
						<?php foreach ( $modal_options['delimiters'] as $key => $label ) : ?>
							<option value="<?php echo \esc_attr( $key ); ?>"><?php echo \esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>

				<div class="newspack-csv-export-modal__field">
					<label for="<?php echo \esc_attr( $id ); ?>-date-format"><?php \esc_html_e( 'Date format', 'newspack-plugin' ); ?></label>
					<select id="<?php echo \esc_attr( $id ); ?>-date-format" name="date_format" class="newspack-csv-export-modal__date-format">
						<?php foreach ( $modal_options['dateFormats'] as $format => $label ) : ?>
							<option value="<?php echo \esc_attr( $format ); ?>">
								<?php echo \esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
						<option value="custom"><?php \esc_html_e( 'Custom…', 'newspack-plugin' ); ?></option>
					</select>
					<div class="newspack-csv-export-modal__date-format-custom" hidden>
						<label for="<?php echo \esc_attr( $id ); ?>-date-format-custom"><?php \esc_html_e( 'Custom date format', 'newspack-plugin' ); ?></label>
						<input
							type="text"
							id="<?php echo \esc_attr( $id ); ?>-date-format-custom"
							name="date_format_custom"
							maxlength="<?php echo \esc_attr( (string) self::MAX_CUSTOM_DATE_FORMAT_LENGTH ); ?>"
							placeholder="<?php \esc_attr_e( 'PHP date format, e.g. d/m/Y', 'newspack-plugin' ); ?>"
						>
					</div>
				</div>

				<?php // Cancel closes the dialog from JS rather than submitting, which leaves Export as the form's only submit button and therefore what Enter fires from any field. ?>
				<div class="newspack-csv-export-modal__actions">
					<button type="button" class="button newspack-csv-export-modal__cancel"><?php \esc_html_e( 'Cancel', 'newspack-plugin' ); ?></button>
					<button type="submit" class="button button-primary" value="export"><?php \esc_html_e( 'Export', 'newspack-plugin' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
	}

	/**
	 * Print the notice the subscriptions dialog shows while no product is
	 * marked print: what that means for "Print subscriptions only", then the
	 * shipping products nobody marked, each linked to its editor. The Readers
	 * screen's dialog shows the same notice (ExportReadersFlow).
	 *
	 * @param array  $unmarked   From Print_Products::get_unmarked_shipping_products().
	 * @param string $warning_id ID for the warning sentence, which the "Print
	 *                           subscriptions only" checkbox names as a description.
	 */
	private static function render_print_products_notice( array $unmarked, string $warning_id ): void {
		$more = $unmarked['total'] - count( $unmarked['items'] );
		?>
		<div class="notice notice-warning inline newspack-csv-export-modal__print-notice">
			<p id="<?php echo \esc_attr( $warning_id ); ?>"><?php \esc_html_e( 'No subscription product is marked “Includes print delivery” yet, so “Print subscriptions only” exports an empty file.', 'newspack-plugin' ); ?></p>
			<?php if ( ! empty( $unmarked['items'] ) ) : ?>
				<p><?php \esc_html_e( 'These subscription products ship but aren’t marked:', 'newspack-plugin' ); ?></p>
				<ul>
					<?php foreach ( $unmarked['items'] as $product ) : ?>
						<li><a href="<?php echo \esc_url( $product['editUrl'] ); ?>"><?php echo \esc_html( $product['name'] ); ?></a></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $more > 0 ) : ?>
					<p>
						<?php
						echo \esc_html(
							sprintf(
								/* translators: %s: how many more products aren't marked, past the ones listed. */
								\_n( 'and %s more', 'and %s more', $more, 'newspack-plugin' ),
								\number_format_i18n( $more )
							)
						);
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Read the list's current filters into the export dialog's initial state.
	 *
	 * @param string $type Export type: 'subscriptions' or 'users'.
	 * @return array {
	 *     @type string   $date_from Y-m-d, or ''.
	 *     @type string   $date_to   Y-m-d, or ''.
	 *     @type string[] $roles     Preselected roles.
	 *     @type string[] $statuses  Preselected subscription statuses.
	 *     @type bool     $filter_unrepresented Whether the list's current filter
	 *                                          has no control in the dialog, so
	 *                                          clearing the group cannot lift it.
	 * }
	 */
	private static function get_prefilled_config( string $type ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$prefilled = [
			'date_from'            => '',
			'date_to'              => '',
			'roles'                => [],
			'statuses'             => [],
			'filter_unrepresented' => false,
		];

		if ( 'users' === $type && ! empty( $_GET['role'] ) && is_string( $_GET['role'] ) ) {
			$role               = \sanitize_key( \wp_unslash( $_GET['role'] ) );
			$prefilled['roles'] = self::sanitize_roles( [ $role ] );
			// Core's role-less `?role=none` view has no checkbox of its own, so
			// clearing the group cannot express it and the export keeps the
			// list's filter instead. The dialog says so rather than promising
			// something it does not do (see Users_CSV_Exporter::build_query_args()).
			$prefilled['filter_unrepresented'] = empty( $prefilled['roles'] );
		}

		if ( 'subscriptions' === $type ) {
			$status = '';
			foreach ( [ 'post_status', 'status' ] as $param ) {
				if ( ! empty( $_GET[ $param ] ) && is_string( $_GET[ $param ] ) ) {
					$status = \sanitize_key( \wp_unslash( $_GET[ $param ] ) );
					break;
				}
			}
			if ( '' !== $status && 'all' !== $status ) {
				$prefilled['statuses'] = self::sanitize_statuses( [ $status ] );
				// The Trash tab has no checkbox, same as `?role=none` above.
				$prefilled['filter_unrepresented'] = empty( $prefilled['statuses'] );
			}
			// The list's month filter is the closest thing it has to a date
			// range; carry it in as one so the dialog opens on the same view.
			$month = isset( $_GET['m'] ) && is_string( $_GET['m'] ) ? \sanitize_key( \wp_unslash( $_GET['m'] ) ) : '';
			if ( preg_match( '/^(\d{4})(\d{2})$/', $month, $matches ) ) {
				$prefilled['date_from'] = sprintf( '%s-%s-01', $matches[1], $matches[2] );
				$prefilled['date_to']   = sprintf( '%s-%s-%s', $matches[1], $matches[2], gmdate( 't', gmmktime( 0, 0, 0, (int) $matches[2], 1, (int) $matches[1] ) ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $prefilled;
	}

	/**
	 * Enqueue the export script on the three list-table screens.
	 */
	public static function admin_enqueue_scripts() {
		$screen = \get_current_screen();
		if ( ! $screen ) {
			return;
		}
		// Enqueue only where the matching export button actually renders.
		$screen_ids = [];
		if ( self::current_user_can_export( 'users' ) ) {
			$screen_ids[] = 'users';
		}
		if ( self::current_user_can_export( 'subscriptions' ) && function_exists( 'wcs_get_page_screen_id' ) ) {
			$screen_ids[] = 'edit-shop_subscription';
			$screen_ids[] = \wcs_get_page_screen_id( 'shop_subscription' );
		}
		if ( ! in_array( $screen->id, $screen_ids, true ) ) {
			return;
		}
		\wp_enqueue_script(
			'newspack-csv-export',
			Newspack::plugin_url() . '/dist/csv-export.js',
			[],
			Newspack::asset_version( 'csv-export' ),
			true
		);
		\wp_enqueue_style(
			'newspack-csv-export',
			Newspack::plugin_url() . '/dist/csv-export.css',
			[],
			Newspack::asset_version( 'csv-export' )
		);
		\wp_localize_script(
			'newspack-csv-export',
			'newspackCsvExport',
			[
				'ajaxUrl'       => \admin_url( 'admin-ajax.php' ),
				'action'        => self::AJAX_ACTION,
				'refreshAction' => self::REFRESH_AJAX_ACTION,
				'nonce'         => \wp_create_nonce( self::AJAX_NONCE_ACTION ),
				'labels'        => [
					'exporting'    => __( 'Exporting…', 'newspack-plugin' ),
					'done'         => __( 'Export complete, downloading…', 'newspack-plugin' ),
					'error'        => __( 'Export failed. Please try again.', 'newspack-plugin' ),
					'refreshing'   => __( 'Refreshing…', 'newspack-plugin' ),
					'refreshed'    => __( 'List updated.', 'newspack-plugin' ),
					'refreshError' => __( 'Could not refresh the list.', 'newspack-plugin' ),
				],
			]
		);
	}

	/**
	 * The line under the meta key picker.
	 *
	 * Shared with the refresh handler, so a site that crosses the cap between
	 * page load and a refresh cannot end up with a caption describing the list
	 * it used to have.
	 *
	 * @param bool $capped Whether the cap cut the offered list short.
	 * @return string
	 */
	private static function get_meta_keys_hint( bool $capped ): string {
		if ( $capped ) {
			return sprintf(
				/* translators: %d: the most keys the list holds. */
				__( 'This site stores more keys than the list holds, so it stops at %d. Type any key the list does not show, separated by commas.', 'newspack-plugin' ),
				(int) User_Meta_Columns::MAX_KEYS
			);
		}
		return __( 'Type any key the list does not show, separated by commas. A key first stored in the last few hours is listed once the list is refreshed.', 'newspack-plugin' );
	}

	/**
	 * AJAX handler: rebuild the cached key list and return it.
	 *
	 * The list is cached for KEYS_TTL, so a key first stored since it was built
	 * is absent from it until that expires. Naming such a key still exports it,
	 * so this is what puts a newly collected registration field in the picker
	 * rather than what makes it exportable.
	 */
	public static function ajax_refresh_meta_keys() {
		\check_ajax_referer( self::AJAX_NONCE_ACTION, 'security' );

		if ( ! self::current_user_can_export( 'users' ) ) {
			\wp_send_json_error(
				[ 'message' => __( 'You do not have permission to export this data.', 'newspack-plugin' ) ],
				403
			);
		}

		$list = User_Meta_Columns::refresh_available_keys();
		\wp_send_json_success(
			[
				'keys'        => $list['keys'],
				'description' => self::get_meta_keys_hint( $list['capped'] ),
			]
		);
	}

	/**
	 * AJAX handler: process one page of the export.
	 */
	public static function ajax_export() {
		\check_ajax_referer( self::AJAX_NONCE_ACTION, 'security' );

		$type = isset( $_POST['export'] ) ? \sanitize_key( \wp_unslash( $_POST['export'] ) ) : '';
		if ( ! self::current_user_can_export( $type ) ) {
			\wp_send_json_error(
				[ 'message' => __( 'You do not have permission to export this data.', 'newspack-plugin' ) ],
				403
			);
		}

		$exporter = self::get_exporter( $type );
		if ( ! $exporter ) {
			\wp_send_json_error(
				[ 'message' => __( 'CSV export requires WooCommerce with its export framework available.', 'newspack-plugin' ) ]
			);
		}

		$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 1;

		// The server names the file on step 1 (random suffix = unguessable
		// path); subsequent steps echo it back. is_string() guards keep
		// array-shaped params (filename[]=x) on the graceful-error path, and
		// the type-prefix check keeps a filename bound to its export type.
		$posted_filename = isset( $_POST['filename'] ) && is_string( $_POST['filename'] )
			? \sanitize_file_name( \wp_unslash( $_POST['filename'] ) )
			: '';
		if ( $step > 1 && '' !== $posted_filename && self::validate_export_filename( $posted_filename, $type ) ) {
			$filename = $posted_filename;
		} else {
			$step     = 1;
			$filename = self::generate_export_filename( $type );
		}
		$exporter->set_filename( $filename );

		$list_params = [];
		if ( ! empty( $_POST['list_args'] ) && is_string( $_POST['list_args'] ) ) {
			\wp_parse_str( ltrim( \wp_unslash( $_POST['list_args'] ), '?' ), $list_params ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$list_params = \wc_clean( $list_params );
		}
		if ( 'readers' === $type ) {
			// The Readers screen's route bounds and checks these filters, and the
			// export takes the same ones, so it holds them to the same rules and
			// reads them in the same shape.
			$list_params = Subscribers_Wizard::prepare_list_params( $list_params );
			if ( \is_wp_error( $list_params ) ) {
				\wp_send_json_error( [ 'message' => $list_params->get_error_message() ], 400 );
			}
		}
		$exporter->set_list_params( $list_params );

		// The options chosen in the export dialog, posted on every step so the
		// column set, delimiter and date format stay identical across the run.
		$config_params = [];
		if ( ! empty( $_POST['export_config'] ) && is_string( $_POST['export_config'] ) ) {
			\wp_parse_str( ltrim( \wp_unslash( $_POST['export_config'] ), '?' ), $config_params ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$exporter->set_export_config( self::sanitize_export_config( $config_params, $type ) );

		// First export on the site arms the daily stale-file sweep.
		self::schedule_cleanup();

		$exporter->set_page( $step );
		$exporter->generate_file();

		$percent = $exporter->get_percent_complete();
		// The run's total is pinned to page 1 (see CSV_Batch_Exporter::
		// pin_total_rows()), so a result set that shrinks mid-run ends on an
		// empty page rather than a percentage that quietly overshoots 100.
		// Finish on either, and say so when the run stopped short — which is
		// ended_short(), not a percentage below 100: the percentage is back at
		// exactly 100 whenever the shrinkage was smaller than a page.
		$ended_short = $exporter->ended_short();
		if ( $percent >= 100 || $ended_short ) {
			// An unwritable uploads dir fails silently in the WC exporter;
			// surface it instead of serving an empty CSV.
			$file_path = $exporter->get_export_file_path();
			if ( $exporter->expects_written_rows() && ( ! file_exists( $file_path ) || 0 === filesize( $file_path ) ) ) {
				\wp_send_json_error(
					[ 'message' => __( 'The export file could not be written. Please check uploads directory permissions.', 'newspack-plugin' ) ]
				);
			}
			// The run is over: drop its pinned total rather than leaving the
			// transient to expire on its own.
			$exporter->clear_pinned_total();
			$exporter->ensure_headers_row_file();
			\wp_send_json_success(
				[
					'step'       => 'done',
					'percentage' => 100,
					'filename'   => $filename,
					'notice'     => $ended_short
						? __( 'Rows were removed or changed while the export was running, so this file may be incomplete. Run the export again for a fresh snapshot.', 'newspack-plugin' )
						: '',
					'url'        => \add_query_arg(
						[
							'action'   => self::DOWNLOAD_ACTION,
							'nonce'    => \wp_create_nonce( self::DOWNLOAD_NONCE_ACTION ),
							'export'   => $type,
							'filename' => rawurlencode( $filename ),
						],
						\admin_url()
					),
				]
			);
		}
		\wp_send_json_success(
			[
				'step'       => $step + 1,
				'percentage' => $percent,
				'filename'   => $filename,
			]
		);
	}

	/**
	 * AJAX handler: delete what a stopped export wrote.
	 *
	 * The browser calls this once the step in flight has answered or failed,
	 * because a step still running would write its files again after the delete.
	 * A step that outlives a failed request can still do that, and the daily
	 * sweep removes those files.
	 */
	public static function ajax_stop_export() {
		\check_ajax_referer( self::AJAX_NONCE_ACTION, 'security' );

		$type = isset( $_POST['export'] ) ? \sanitize_key( \wp_unslash( $_POST['export'] ) ) : '';
		if ( ! self::current_user_can_export( $type ) ) {
			\wp_send_json_error(
				[ 'message' => __( 'You do not have permission to export this data.', 'newspack-plugin' ) ],
				403
			);
		}

		$exporter = self::get_exporter( $type );
		if ( ! $exporter ) {
			\wp_send_json_error(
				[ 'message' => __( 'CSV export requires WooCommerce with its export framework available.', 'newspack-plugin' ) ]
			);
		}

		// sanitize_file_name() keeps the path inside the exports directory, and
		// the prefix check binds the file to the capability-checked type.
		$filename = isset( $_POST['filename'] ) && is_string( $_POST['filename'] )
			? \sanitize_file_name( \wp_unslash( $_POST['filename'] ) )
			: '';
		if ( ! self::validate_export_filename( $filename, $type ) ) {
			\wp_send_json_error( [ 'message' => __( 'Invalid export file.', 'newspack-plugin' ) ], 400 );
		}

		$exporter->set_filename( $filename );
		$exporter->discard_run();
		\wp_send_json_success();
	}

	/**
	 * Serve a completed export file (and delete it once sent).
	 *
	 * Unlike WC core's product-export download, this re-checks capabilities
	 * in addition to the nonce.
	 */
	public static function download_export_file() {
		if ( ! isset( $_GET['action'] ) || self::DOWNLOAD_ACTION !== $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! \wp_verify_nonce( \sanitize_key( \wp_unslash( $_GET['nonce'] ?? '' ) ), self::DOWNLOAD_NONCE_ACTION ) ) {
			\wp_die( \esc_html__( 'Invalid download link.', 'newspack-plugin' ), '', 403 );
		}

		$type = isset( $_GET['export'] ) ? \sanitize_key( \wp_unslash( $_GET['export'] ) ) : '';
		if ( ! self::current_user_can_export( $type ) ) {
			\wp_die( \esc_html__( 'You do not have permission to download this export.', 'newspack-plugin' ), '', 403 );
		}

		$exporter = self::get_exporter( $type );
		if ( ! $exporter ) {
			\wp_die( \esc_html__( 'CSV export requires WooCommerce with its export framework available.', 'newspack-plugin' ), '', 500 );
		}
		if ( empty( $_GET['filename'] ) || ! is_string( $_GET['filename'] ) ) {
			\wp_die( \esc_html__( 'Invalid download link.', 'newspack-plugin' ), '', 403 );
		}
		// set_filename() runs sanitize_file_name(), killing any path traversal;
		// the prefix check binds the filename to the capability-checked type.
		$filename = \sanitize_file_name( \wp_unslash( $_GET['filename'] ) );
		if ( ! self::validate_export_filename( $filename, $type ) ) {
			\wp_die( \esc_html__( 'Invalid download link.', 'newspack-plugin' ), '', 403 );
		}
		$exporter->set_filename( $filename );
		// A served export is deleted on send; a replayed link would otherwise
		// quietly download a headers-only CSV. The headers row is checked too:
		// this exporter carries no export config, so it cannot regenerate a
		// missing header row with the column set and delimiter the run used.
		if ( ! file_exists( $exporter->get_export_file_path() ) || ! file_exists( $exporter->get_headers_row_file_path_public() ) ) {
			\wp_die( \esc_html__( 'This download link has expired. Please run the export again.', 'newspack-plugin' ), '', 410 );
		}
		// Streamed rather than WC's export(), which loads the whole file into
		// memory and can OOM on a large PII export (see stream_export()).
		$exporter->stream_export();
	}

	/**
	 * Schedule the daily sweep of abandoned export files. Called from the
	 * export entry points (not boot), so only sites that actually export
	 * carry the recurring event.
	 */
	public static function schedule_cleanup() {
		if ( defined( 'NEWSPACK_CRON_DISABLE' ) && is_array( NEWSPACK_CRON_DISABLE ) && in_array( self::CLEANUP_CRON_HOOK, NEWSPACK_CRON_DISABLE, true ) ) { // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in plugins/newspack-plugin/includes/oauth/class-oauth-transients.php.
			return;
		}
		if ( ! \wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
			\wp_schedule_event( time(), 'daily', self::CLEANUP_CRON_HOOK );
		}
	}

	/**
	 * Unschedule the cleanup sweep (plugin deactivation / NEWSPACK_CRON_DISABLE).
	 */
	public static function cron_deactivate() {
		\wp_clear_scheduled_hook( self::CLEANUP_CRON_HOOK );
	}

	/**
	 * Delete export files older than a day (abandoned mid-export or never
	 * downloaded). Completed downloads are deleted at send time; this is the
	 * safety net for the rest.
	 */
	public static function cleanup_stale_files() {
		$upload_dir = \wp_upload_dir();
		$dir        = \trailingslashit( $upload_dir['basedir'] ) . self::EXPORTS_DIR;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = glob( \trailingslashit( $dir ) . '*.csv*' );
		if ( ! $files ) {
			return;
		}
		foreach ( $files as $file ) {
			$modified = filemtime( $file );
			if ( false !== $modified && time() - $modified > DAY_IN_SECONDS ) {
				@unlink( $file ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_unlink
			}
		}
	}
}
CSV_Exports::init();
