<?php
/**
 * Pure packaging-mass calculation logic for Kartonometr.
 *
 * This class deliberately has no WordPress dependencies so the arithmetic can
 * be unit-tested outside a WordPress installation.
 *
 * @package Kartonometr
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggregates packaging components from orders.
 */
final class Kartonometr_Calculator {

	/** BDO material fractions used by the plugin. */
	const MATERIALS = array(
		'plastic'       => 'Tworzywa sztuczne',
		'aluminium'     => 'Aluminium',
		'steel'         => 'Stal i pozostałe metale',
		'paper'         => 'Papier i tektura',
		'glass'         => 'Szkło',
		'wood'          => 'Drewno',
		'natural'       => 'Materiały naturalne',
		'textile'       => 'Tekstylia',
		'multi_material' => 'Wielomateriałowe',
		'hazardous'     => 'Po środkach niebezpiecznych',
		'other'         => 'Pozostałe',
	);

	/** Packaging types used in Polish BDO reporting. */
	const TYPES = array(
		'unit'      => 'Jednostkowe',
		'grouped'   => 'Zbiorcze',
		'transport' => 'Transportowe',
	);

	/**
	 * Normalize and validate packaging components.
	 *
	 * Each component is an array with material, type and grams keys. Invalid
	 * rows and non-positive masses are discarded. Decimal commas are accepted
	 * because Polish shop owners commonly type masses that way.
	 *
	 * @param mixed $components Raw components.
	 * @return array<int,array{material:string,type:string,grams:float}>
	 */
	public static function normalize_components( $components ) {
		if ( ! is_array( $components ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $components as $component ) {
			if ( ! is_array( $component ) ) {
				continue;
			}
			$material = isset( $component['material'] ) ? (string) $component['material'] : '';
			$type     = isset( $component['type'] ) ? (string) $component['type'] : '';
			$grams    = isset( $component['grams'] ) ? $component['grams'] : 0;
			if ( is_string( $grams ) ) {
				$grams = str_replace( array( ' ', ',' ), array( '', '.' ), $grams );
			}
			$grams = is_numeric( $grams ) ? (float) $grams : 0.0;

			if ( ! isset( self::MATERIALS[ $material ] ) || ! isset( self::TYPES[ $type ] ) || $grams <= 0 ) {
				continue;
			}
			$normalized[] = array(
				'material' => $material,
				'type'     => $type,
				'grams'    => $grams,
			);
		}
		return $normalized;
	}

	/**
	 * Aggregate normalized orders.
	 *
	 * Order shape:
	 * array(
	 *   'items' => array(array('quantity'=>2,'components'=>array(...)), ...),
	 *   'shipping_components' => array(...)
	 * )
	 *
	 * @param array $orders Orders in the normalized shape above.
	 * @return array{
	 *   rows: array<int,array{material:string,type:string,grams:float,kg:float,mg:float}>,
	 *   total_grams: float,total_kg: float,total_mg: float,
	 *   threshold_mg: float,threshold_percent: float,threshold_exceeded: bool,
	 *   orders_count: int,items_count: float,missing_profiles: int
	 * }
	 */
	public static function aggregate( array $orders ) {
		$totals           = array();
		$items_count      = 0.0;
		$missing_profiles = 0;

		foreach ( $orders as $order ) {
			if ( ! is_array( $order ) ) {
				continue;
			}
			$items = isset( $order['items'] ) && is_array( $order['items'] ) ? $order['items'] : array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$quantity = isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ? (float) $item['quantity'] : 0.0;
				if ( $quantity <= 0 ) {
					continue;
				}
				$items_count += $quantity;
				$components   = self::normalize_components( isset( $item['components'] ) ? $item['components'] : array() );
				if ( empty( $components ) ) {
					$missing_profiles++;
					continue;
				}
				foreach ( $components as $component ) {
					self::add( $totals, $component, $quantity );
				}
			}

			$shipping = self::normalize_components( isset( $order['shipping_components'] ) ? $order['shipping_components'] : array() );
			foreach ( $shipping as $component ) {
				self::add( $totals, $component, 1.0 );
			}
		}

		$rows        = array();
		$total_grams = 0.0;
		foreach ( self::MATERIALS as $material => $material_label ) {
			foreach ( self::TYPES as $type => $type_label ) {
				$key = $material . '|' . $type;
				if ( empty( $totals[ $key ] ) ) {
					continue;
				}
				$grams        = (float) $totals[ $key ];
				$total_grams += $grams;
				$rows[]       = array(
					'material' => $material,
					'type'     => $type,
					'grams'    => $grams,
					'kg'       => $grams / 1000,
					'mg'       => $grams / 1000000,
				);
			}
		}

		$total_kg = $total_grams / 1000;
		return array(
			'rows'               => $rows,
			'total_grams'        => $total_grams,
			'total_kg'           => $total_kg,
			'total_mg'           => $total_grams / 1000000,
			'threshold_mg'       => 1.0,
			'threshold_percent'  => min( 100.0, $total_kg / 10 ), // 1000 kg = 100%.
			// Exactly 1 Mg is "not exceeding" 1 Mg, so it is not exceeded.
			'threshold_exceeded' => $total_kg > 1000,
			'orders_count'       => count( $orders ),
			'items_count'        => $items_count,
			'missing_profiles'   => $missing_profiles,
		);
	}

	/**
	 * Add one component multiplied by a quantity to running totals.
	 *
	 * @param array $totals Totals passed by reference.
	 * @param array $component Normalized component.
	 * @param float $quantity Multiplier.
	 */
	private static function add( array &$totals, array $component, $quantity ) {
		$key = $component['material'] . '|' . $component['type'];
		if ( ! isset( $totals[ $key ] ) ) {
			$totals[ $key ] = 0.0;
		}
		$totals[ $key ] += $component['grams'] * $quantity;
	}
}
