<?php
/**
 * WordPress/WooCommerce admin integration for Kartonometr.
 *
 * All data stays in the shop's own WordPress database. The plugin makes no
 * external requests and sends no usage statistics anywhere.
 *
 * @package Kartonometr
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens, product packaging profiles and report generation.
 */
final class Kartonometr_Admin {

	const OPTION_SETTINGS   = 'kartonometr_settings';
	const META_COMPONENTS   = '_kartonometr_components';
	const CAPABILITY        = 'manage_woocommerce';
	const DEFAULT_STATUSES  = array( 'processing', 'completed' );

	/** @var string Admin page hook suffix. */
	private $page_hook = '';

	/**
	 * Register admin hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_kartonometr_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_kartonometr_export_csv', array( $this, 'handle_export_csv' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_product_meta_box' ) );
		add_action( 'save_post_product', array( $this, 'save_product_components' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_components' ), 10, 2 );
	}

	/**
	 * Add the Kartonometr page under the WooCommerce menu.
	 */
	public function register_menu() {
		$this->page_hook = add_submenu_page(
			'woocommerce',
			__( 'Kartonometr — ewidencja opakowań', 'kartonometr-packaging-records' ),
			__( 'Kartonometr', 'kartonometr-packaging-records' ),
			self::CAPABILITY,
			'kartonometr',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Load the small admin stylesheet/script only where they are used.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_product = $screen && 'product' === $screen->id;
		if ( $hook_suffix !== $this->page_hook && ! $is_product ) {
			return;
		}
		wp_enqueue_style( 'kartonometr-admin', KARTONOMETR_PLUGIN_URL . 'assets/admin.css', array(), KARTONOMETR_VERSION );
		wp_enqueue_script( 'kartonometr-admin', KARTONOMETR_PLUGIN_URL . 'assets/admin.js', array(), KARTONOMETR_VERSION, true );
	}

	/**
	 * Whether WooCommerce order APIs are available.
	 *
	 * @return bool
	 */
	private function woocommerce_available() {
		return function_exists( 'wc_get_orders' ) && function_exists( 'wc_get_order_statuses' );
	}

	/**
	 * Read plugin settings with defaults.
	 *
	 * @return array{shipping_components:array}
	 */
	private function settings() {
		$settings = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		return array(
			'shipping_components' => Kartonometr_Calculator::normalize_components(
				isset( $settings['shipping_components'] ) ? $settings['shipping_components'] : array()
			),
		);
	}

	/**
	 * Sanitize components submitted from an admin form.
	 *
	 * Callers pass the already-unslashed form value. Non-scalar fields are
	 * discarded instead of being passed to string sanitizers.
	 *
	 * @param mixed $raw Unslashed form value.
	 * @return array
	 */
	private function sanitize_components_from_request( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$components = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$components[] = array(
				'material' => isset( $row['material'] ) && is_scalar( $row['material'] ) ? sanitize_key( (string) $row['material'] ) : '',
				'type'     => isset( $row['type'] ) && is_scalar( $row['type'] ) ? sanitize_key( (string) $row['type'] ) : '',
				'grams'    => isset( $row['grams'] ) && is_scalar( $row['grams'] ) ? sanitize_text_field( (string) $row['grams'] ) : '',
			);
		}
		return Kartonometr_Calculator::normalize_components( $components );
	}

	/**
	 * Save the default shipping-packaging profile.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'kartonometr-packaging-records' ) );
		}
		check_admin_referer( 'kartonometr_save_settings' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_components_from_request().
		$raw = isset( $_POST['kartonometr_shipping'] ) ? wp_unslash( $_POST['kartonometr_shipping'] ) : array();
		update_option(
			self::OPTION_SETTINGS,
			array( 'shipping_components' => $this->sanitize_components_from_request( $raw ) )
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'kartonometr',
					'tab'            => 'ustawienia',
					'kartonometr_saved'   => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Validate report parameters from the request.
	 *
	 * @param array $source Request array ($_GET or $_POST, already unslashed values are re-sanitized).
	 * @return array{year:int,statuses:array<int,string>}
	 */
	private function report_params( array $source ) {
		$current_year = (int) current_time( 'Y' );
		$year         = isset( $source['kartonometr_year'] ) && is_scalar( $source['kartonometr_year'] ) ? (int) $source['kartonometr_year'] : $current_year;
		if ( $year < 2000 || $year > $current_year + 1 ) {
			$year = $current_year;
		}

		$allowed  = array();
		if ( $this->woocommerce_available() ) {
			foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
				$allowed[] = preg_replace( '/^wc-/', '', $status );
			}
		}
		$statuses = array();
		if ( isset( $source['kartonometr_statuses'] ) && is_array( $source['kartonometr_statuses'] ) ) {
			foreach ( $source['kartonometr_statuses'] as $status ) {
				if ( ! is_scalar( $status ) ) {
					continue;
				}
				$status = sanitize_key( (string) $status );
				if ( in_array( $status, $allowed, true ) ) {
					$statuses[] = $status;
				}
			}
		}
		if ( empty( $statuses ) ) {
			$statuses = self::DEFAULT_STATUSES;
		}
		return array(
			'year'     => $year,
			'statuses' => array_values( array_unique( $statuses ) ),
		);
	}

	/**
	 * Packaging components for a product or variation.
	 *
	 * A variation profile, when set, replaces the parent product profile.
	 *
	 * @param int $product_id Product ID.
	 * @param int $variation_id Variation ID, 0 for simple products.
	 * @return array
	 */
	private function components_for_item( $product_id, $variation_id ) {
		if ( $variation_id > 0 ) {
			$variation = Kartonometr_Calculator::normalize_components( get_post_meta( $variation_id, self::META_COMPONENTS, true ) );
			if ( ! empty( $variation ) ) {
				return $variation;
			}
		}
		if ( $product_id > 0 ) {
			return Kartonometr_Calculator::normalize_components( get_post_meta( $product_id, self::META_COMPONENTS, true ) );
		}
		return array();
	}

	/**
	 * Build the report for a year. Works for historical years too (backfill):
	 * orders are read on demand through the WooCommerce API, which is
	 * storage-agnostic (HPOS and legacy tables alike). There is no order
	 * limit; results are paginated internally.
	 *
	 * @param int   $year Calendar year.
	 * @param array $statuses Order statuses without the wc- prefix.
	 * @return array Calculator result.
	 */
	private function build_report( $year, array $statuses ) {
		$shipping = $this->settings()['shipping_components'];
		$orders   = array();
		$page     = 1;

		do {
			$batch = wc_get_orders(
				array(
					'limit'        => 100,
					'page'         => $page,
					'status'       => $statuses,
					'date_created' => $year . '-01-01 00:00:00...' . $year . '-12-31 23:59:59',
					'orderby'      => 'date',
					'order'        => 'ASC',
					'return'       => 'objects',
				)
			);
			if ( ! is_array( $batch ) ) {
				break;
			}
			foreach ( $batch as $order ) {
				if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
					continue;
				}
				$items = array();
				foreach ( $order->get_items() as $item ) {
					if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
						continue;
					}
					$items[] = array(
						'quantity'   => method_exists( $item, 'get_quantity' ) ? $item->get_quantity() : 0,
						'components' => $this->components_for_item(
							(int) $item->get_product_id(),
							method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0
						),
					);
				}
				$orders[] = array(
					'items'               => $items,
					'shipping_components' => $shipping,
				);
			}
			$page++;
		} while ( count( $batch ) === 100 );

		return Kartonometr_Calculator::aggregate( $orders );
	}

	/**
	 * Export the report as a CSV file (semicolon-separated, Polish Excel).
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'kartonometr-packaging-records' ) );
		}
		check_admin_referer( 'kartonometr_export_csv' );
		if ( ! $this->woocommerce_available() ) {
			wp_die( esc_html__( 'WooCommerce nie jest aktywne.', 'kartonometr-packaging-records' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated in report_params().
		$params = $this->report_params( isset( $_GET ) ? wp_unslash( $_GET ) : array() );
		$report = $this->build_report( $params['year'], $params['statuses'] );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="kartonometr-' . $params['year'] . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the CSV download, not writing a file.
		if ( false === $out ) {
			wp_die( esc_html__( 'Nie udało się wygenerować pliku CSV.', 'kartonometr-packaging-records' ) );
		}
		echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel.
		fputcsv( $out, array( 'Rok', 'Rodzaj opakowania', 'Materiał (frakcja BDO)', 'Masa [kg]', 'Masa [Mg]' ), ';' );
		foreach ( $report['rows'] as $row ) {
			fputcsv(
				$out,
				array(
					$params['year'],
					Kartonometr_Calculator::TYPES[ $row['type'] ],
					Kartonometr_Calculator::MATERIALS[ $row['material'] ],
					number_format( $row['kg'], 3, ',', '' ),
					number_format( $row['mg'], 6, ',', '' ),
				),
				';'
			);
		}
		fputcsv(
			$out,
			array(
				$params['year'],
				'RAZEM',
				'',
				number_format( $report['total_kg'], 3, ',', '' ),
				number_format( $report['total_mg'], 6, ',', '' ),
			),
			';'
		);
		exit;
	}

	/**
	 * Render the Kartonometr admin page.
	 */
	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'kartonometr-packaging-records' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch.
		$tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'raport'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar check above, sanitized with sanitize_key().
		if ( ! in_array( $tab, array( 'raport', 'ustawienia', 'pomoc' ), true ) ) {
			$tab = 'raport';
		}
		?>
		<div class="wrap kartonometr-wrap">
			<h1><?php esc_html_e( 'Kartonometr — ewidencja opakowań BDO', 'kartonometr-packaging-records' ); ?></h1>
			<nav class="nav-tab-wrapper">
				<?php
				$tabs = array(
					'raport'     => __( 'Raport roczny', 'kartonometr-packaging-records' ),
					'ustawienia' => __( 'Opakowanie wysyłkowe', 'kartonometr-packaging-records' ),
					'pomoc'      => __( 'Jak zacząć', 'kartonometr-packaging-records' ),
				);
				foreach ( $tabs as $slug => $label ) {
					printf(
						'<a class="nav-tab %s" href="%s">%s</a>',
						$slug === $tab ? 'nav-tab-active' : '',
						esc_url( add_query_arg( array( 'page' => 'kartonometr', 'tab' => $slug ), admin_url( 'admin.php' ) ) ),
						esc_html( $label )
					);
				}
				?>
			</nav>
			<?php
			if ( ! $this->woocommerce_available() ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Kartonometr wymaga aktywnego WooCommerce.', 'kartonometr-packaging-records' ) . '</p></div>';
			} elseif ( 'ustawienia' === $tab ) {
				$this->render_settings_tab();
			} elseif ( 'pomoc' === $tab ) {
				$this->render_help_tab();
			} else {
				$this->render_report_tab();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Render editable packaging-component rows.
	 *
	 * @param string $field_name Form field name prefix.
	 * @param array  $components Current components.
	 */
	private function render_component_rows( $field_name, array $components ) {
		if ( empty( $components ) ) {
			$components = array(
				array(
					'material' => 'paper',
					'type'     => 'transport',
					'grams'    => '',
				),
			);
		}
		?>
		<table class="widefat striped kartonometr-components">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Materiał (frakcja BDO)', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Rodzaj opakowania', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Masa [g]', 'kartonometr-packaging-records' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $components as $index => $component ) : ?>
					<tr class="kartonometr-component-row">
						<td>
							<select name="<?php echo esc_attr( $field_name . '[' . $index . '][material]' ); ?>">
								<?php foreach ( Kartonometr_Calculator::MATERIALS as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $component['material'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<select name="<?php echo esc_attr( $field_name . '[' . $index . '][type]' ); ?>">
								<?php foreach ( Kartonometr_Calculator::TYPES as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $component['type'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
						<td>
							<input type="text" inputmode="decimal" class="small-text"
								name="<?php echo esc_attr( $field_name . '[' . $index . '][grams]' ); ?>"
								value="<?php echo esc_attr( '' === $component['grams'] ? '' : str_replace( '.', ',', (string) $component['grams'] ) ); ?>"
								placeholder="np. 120,5">
						</td>
						<td><button type="button" class="button kartonometr-remove-row"><?php esc_html_e( 'Usuń', 'kartonometr-packaging-records' ); ?></button></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button kartonometr-add-row" data-field="<?php echo esc_attr( $field_name ); ?>"><?php esc_html_e( 'Dodaj składnik opakowania', 'kartonometr-packaging-records' ); ?></button></p>
		<?php
	}

	/**
	 * Render the shipping-packaging settings tab.
	 */
	private function render_settings_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( isset( $_GET['kartonometr_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Zapisano profil opakowania wysyłkowego.', 'kartonometr-packaging-records' ) . '</p></div>';
		}
		?>
		<p><?php esc_html_e( 'Domyślne opakowanie wysyłkowe doliczane raz do każdego zamówienia: karton, wypełniacz, taśma, folia. Opakowania samych produktów ustawisz w edycji każdego produktu, w sekcji „Kartonometr — opakowanie produktu”.', 'kartonometr-packaging-records' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="kartonometr_save_settings">
			<?php wp_nonce_field( 'kartonometr_save_settings' ); ?>
			<?php $this->render_component_rows( 'kartonometr_shipping', $this->settings()['shipping_components'] ); ?>
			<?php submit_button( __( 'Zapisz profil wysyłkowy', 'kartonometr-packaging-records' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the annual report tab.
	 */
	private function render_report_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filters.
		$params = $this->report_params( isset( $_GET ) ? wp_unslash( $_GET ) : array() );
		$report = $this->build_report( $params['year'], $params['statuses'] );
		$statuses = wc_get_order_statuses();
		?>
		<form method="get" class="kartonometr-filters">
			<input type="hidden" name="page" value="kartonometr">
			<label>
				<?php esc_html_e( 'Rok (możesz policzyć też lata wstecz):', 'kartonometr-packaging-records' ); ?>
				<input type="number" name="kartonometr_year" min="2000" max="<?php echo esc_attr( (int) current_time( 'Y' ) + 1 ); ?>" value="<?php echo esc_attr( $params['year'] ); ?>">
			</label>
			<fieldset>
				<legend><?php esc_html_e( 'Statusy zamówień liczone do ewidencji:', 'kartonometr-packaging-records' ); ?></legend>
				<?php foreach ( $statuses as $key => $label ) : ?>
					<?php $status = preg_replace( '/^wc-/', '', $key ); ?>
					<label class="kartonometr-status">
						<input type="checkbox" name="kartonometr_statuses[]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $params['statuses'], true ) ); ?>>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<?php submit_button( __( 'Policz raport', 'kartonometr-packaging-records' ), 'primary', '', false ); ?>
			<?php
			$csv_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'          => 'kartonometr_export_csv',
						'kartonometr_year'     => $params['year'],
						'kartonometr_statuses' => $params['statuses'],
					),
					admin_url( 'admin-post.php' )
				),
				'kartonometr_export_csv'
			);
			?>
			<a class="button" href="<?php echo esc_url( $csv_url ); ?>"><?php esc_html_e( 'Eksportuj CSV', 'kartonometr-packaging-records' ); ?></a>
		</form>

		<div class="kartonometr-summary">
			<p>
				<strong><?php esc_html_e( 'Zamówienia policzone:', 'kartonometr-packaging-records' ); ?></strong> <?php echo esc_html( number_format_i18n( $report['orders_count'] ) ); ?>
				&nbsp;|&nbsp;
				<strong><?php esc_html_e( 'Łączna masa opakowań:', 'kartonometr-packaging-records' ); ?></strong>
				<?php echo esc_html( number_format_i18n( $report['total_kg'], 3 ) ); ?> kg
				(<?php echo esc_html( number_format_i18n( $report['total_mg'], 6 ) ); ?> Mg)
			</p>
			<p><strong><?php esc_html_e( 'Próg 1 Mg:', 'kartonometr-packaging-records' ); ?></strong>
				<?php
				if ( $report['threshold_exceeded'] ) {
					esc_html_e( 'przekroczony — łączna masa opakowań w tym roku przekracza 1 Mg.', 'kartonometr-packaging-records' );
				} else {
					printf(
						/* translators: %s: percentage of the 1 Mg threshold. */
						esc_html__( 'wykorzystano %s%% progu.', 'kartonometr-packaging-records' ),
						esc_html( number_format_i18n( $report['threshold_percent'], 1 ) )
					);
				}
				?>
			</p>
			<div class="kartonometr-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( round( $report['threshold_percent'] ) ); ?>">
				<span style="width: <?php echo esc_attr( $report['threshold_percent'] ); ?>%"></span>
			</div>
			<?php if ( $report['missing_profiles'] > 0 ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						printf(
							/* translators: %d: number of order lines without a packaging profile. */
							esc_html__( 'Uwaga: %d pozycji zamówień nie ma profilu opakowania produktu, więc ich opakowanie jednostkowe nie zostało policzone. Uzupełnij profile w edycji produktów.', 'kartonometr-packaging-records' ),
							(int) $report['missing_profiles']
						);
						?>
					</p>
				</div>
			<?php endif; ?>
		</div>

		<h2><?php esc_html_e( 'Raport BDO — wartości pole po polu', 'kartonometr-packaging-records' ); ?></h2>
		<p><?php esc_html_e( 'Przepisz poniższe wiersze do sprawozdania o produktach i opakowaniach w BDO: dla każdego wiersza wybierz rodzaj opakowania i materiał, a masę wprowadzoną wpisz w Mg. Kartonometr liczy wyłącznie z profili opakowań i zamówień w Twoim sklepie; przed złożeniem sprawozdania zweryfikuj dane i aktualne przepisy — wtyczka nie jest poradą prawną.', 'kartonometr-packaging-records' ); ?></p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Lp.', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Rodzaj opakowania', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Materiał (frakcja BDO)', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Masa [kg]', 'kartonometr-packaging-records' ); ?></th>
					<th><?php esc_html_e( 'Masa wprowadzona [Mg]', 'kartonometr-packaging-records' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $report['rows'] ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'Brak danych. Ustaw profil opakowania wysyłkowego i profile produktów, a potem policz raport ponownie.', 'kartonometr-packaging-records' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $report['rows'] as $index => $row ) : ?>
					<tr>
						<td><?php echo esc_html( $index + 1 ); ?></td>
						<td><?php echo esc_html( Kartonometr_Calculator::TYPES[ $row['type'] ] ); ?></td>
						<td><?php echo esc_html( Kartonometr_Calculator::MATERIALS[ $row['material'] ] ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['kg'], 3 ) ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $row['mg'], 6 ) ); ?></strong></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description">
			<?php esc_html_e( 'Terminy: opłata roczna BDO do końca lutego za dany rok (nie płacisz jej w roku opłaty rejestrowej), sprawozdanie do 15 marca za rok poprzedni. Łączna masa opakowań nieprzekraczająca 1 Mg może zwalniać m.in. z poziomów recyklingu i opłaty produktowej, ale wymaga dokumentów pomocy de minimis złożonych do 15 marca i nie zwalnia automatycznie ze wszystkich obowiązków — sprawdź swoją sytuację w aktualnych przepisach.', 'kartonometr-packaging-records' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the getting-started tab.
	 */
	private function render_help_tab() {
		?>
		<ol class="kartonometr-help">
			<li><?php esc_html_e( 'W zakładce „Opakowanie wysyłkowe” wpisz karton, wypełniacz i taśmę doliczane do każdego zamówienia.', 'kartonometr-packaging-records' ); ?></li>
			<li><?php esc_html_e( 'W edycji każdego produktu, w sekcji „Kartonometr — opakowanie produktu”, wpisz opakowanie jednostkowe (i zbiorcze, jeśli występuje). Dla wariantów możesz ustawić osobną masę w sekcji wariantu; pusty profil wariantu dziedziczy profil produktu.', 'kartonometr-packaging-records' ); ?></li>
			<li><?php esc_html_e( 'W zakładce „Raport roczny” wybierz rok — także miniony, np. do sprawozdania za poprzedni rok — i statusy zamówień. Domyślnie liczone są zamówienia w realizacji i zrealizowane; anulowane i zwrócone nie są doliczane, dopóki sam ich nie zaznaczysz.', 'kartonometr-packaging-records' ); ?></li>
			<li><?php esc_html_e( 'Przepisz wiersze raportu do formularza BDO albo pobierz CSV dla księgowości.', 'kartonometr-packaging-records' ); ?></li>
		</ol>
		<p><?php esc_html_e( 'Wszystkie dane zostają w Twoim sklepie. Kartonometr nie wysyła zamówień ani statystyk na zewnątrz i nie wymaga konta.', 'kartonometr-packaging-records' ); ?></p>
		<div class="kartonometr-pro">
			<h2><?php esc_html_e( 'Kartonometr PRO (249 zł netto/rok)', 'kartonometr-packaging-records' ); ?></h2>
			<p><?php esc_html_e( 'Wersja darmowa liczy ewidencję bez limitu zamówień. Osobna wtyczka PRO doda: przypomnienia terminów BDO, prognozę przekroczenia progu 1 Mg, checklistę GPSR, historię profili opakowań, masowy import profili i wsparcie. PRO nie jest jeszcze dostępna i nie jest potrzebna do liczenia ewidencji w wersji darmowej.', 'kartonometr-packaging-records' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Register the product packaging meta box.
	 */
	public function register_product_meta_box() {
		add_meta_box(
			'kartonometr-product-packaging',
			__( 'Kartonometr — opakowanie produktu', 'kartonometr-packaging-records' ),
			array( $this, 'render_product_meta_box' ),
			'product',
			'normal',
			'default'
		);
	}

	/**
	 * Render the product packaging meta box.
	 *
	 * @param WP_Post $post Product post.
	 */
	public function render_product_meta_box( $post ) {
		wp_nonce_field( 'kartonometr_product_components', 'kartonometr_product_nonce' );
		echo '<p>' . esc_html__( 'Składniki opakowania jednej sztuki produktu, np. pudełko jednostkowe i folia. Masa w gramach; możesz użyć przecinka dziesiętnego.', 'kartonometr-packaging-records' ) . '</p>';
		$this->render_component_rows(
			'kartonometr_components',
			Kartonometr_Calculator::normalize_components( get_post_meta( $post->ID, self::META_COMPONENTS, true ) )
		);
	}

	/**
	 * Save product packaging components.
	 *
	 * @param int $post_id Product ID.
	 */
	public function save_product_components( $post_id ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['kartonometr_product_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kartonometr_product_nonce'] ) ), 'kartonometr_product_components' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in sanitize_components_from_request().
		$raw        = isset( $_POST['kartonometr_components'] ) ? wp_unslash( $_POST['kartonometr_components'] ) : array();
		$components = $this->sanitize_components_from_request( $raw );
		if ( empty( $components ) ) {
			delete_post_meta( $post_id, self::META_COMPONENTS );
		} else {
			update_post_meta( $post_id, self::META_COMPONENTS, $components );
		}
	}

	/**
	 * Render a single-component override inside a product variation.
	 *
	 * @param int     $loop Variation loop index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation Variation post.
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$components = Kartonometr_Calculator::normalize_components( get_post_meta( $variation->ID, self::META_COMPONENTS, true ) );
		$first      = isset( $components[0] ) ? $components[0] : array(
			'material' => 'paper',
			'type'     => 'unit',
			'grams'    => '',
		);
		?>
		<div class="kartonometr-variation">
			<p class="form-row form-row-full">
				<label><?php esc_html_e( 'Kartonometr — opakowanie tego wariantu (puste = profil produktu)', 'kartonometr-packaging-records' ); ?></label>
			</p>
			<p class="form-row form-row-first">
				<label><?php esc_html_e( 'Materiał', 'kartonometr-packaging-records' ); ?></label>
				<select name="kartonometr_variation_material[<?php echo esc_attr( $loop ); ?>]">
					<?php foreach ( Kartonometr_Calculator::MATERIALS as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $first['material'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="form-row form-row-last">
				<label><?php esc_html_e( 'Rodzaj i masa [g]', 'kartonometr-packaging-records' ); ?></label>
				<select name="kartonometr_variation_type[<?php echo esc_attr( $loop ); ?>]">
					<?php foreach ( Kartonometr_Calculator::TYPES as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $first['type'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" inputmode="decimal" class="short"
					name="kartonometr_variation_grams[<?php echo esc_attr( $loop ); ?>]"
					value="<?php echo esc_attr( '' === $first['grams'] ? '' : str_replace( '.', ',', (string) $first['grams'] ) ); ?>"
					placeholder="np. 85,5">
			</p>
		</div>
		<?php
	}

	/**
	 * Save the variation packaging override. WooCommerce verifies its own
	 * nonce and capability before firing this hook.
	 *
	 * @param int $variation_id Variation ID.
	 * @param int $loop Variation loop index.
	 */
	public function save_variation_components( $variation_id, $loop ) {
		if ( ! current_user_can( 'edit_product', $variation_id ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the variation save nonce.
		$material = isset( $_POST['kartonometr_variation_material'][ $loop ] ) && is_scalar( $_POST['kartonometr_variation_material'][ $loop ] ) ? sanitize_key( wp_unslash( $_POST['kartonometr_variation_material'][ $loop ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar check, sanitized with sanitize_key().
		$type     = isset( $_POST['kartonometr_variation_type'][ $loop ] ) && is_scalar( $_POST['kartonometr_variation_type'][ $loop ] ) ? sanitize_key( wp_unslash( $_POST['kartonometr_variation_type'][ $loop ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar check, sanitized with sanitize_key().
		$grams    = isset( $_POST['kartonometr_variation_grams'][ $loop ] ) && is_scalar( $_POST['kartonometr_variation_grams'][ $loop ] ) ? sanitize_text_field( wp_unslash( $_POST['kartonometr_variation_grams'][ $loop ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- scalar check, sanitized with sanitize_text_field().
		// phpcs:enable
		$components = Kartonometr_Calculator::normalize_components(
			array(
				array(
					'material' => $material,
					'type'     => $type,
					'grams'    => $grams,
				),
			)
		);
		if ( empty( $components ) ) {
			delete_post_meta( $variation_id, self::META_COMPONENTS );
		} else {
			update_post_meta( $variation_id, self::META_COMPONENTS, $components );
		}
	}
}
