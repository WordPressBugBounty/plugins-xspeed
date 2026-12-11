<?php
/**
 * \WP_CLI\Utils functions for the MCP CLI bridge.
 *
 * Commands print lists with \WP_CLI\Utils\format_items(). WP-CLI defines it;
 * a web (MCP or Hub) request does not, so those commands failed with an
 * undefined function (#1077). Each function is defined only when it does not
 * exist yet, so under a real WP-CLI run this file adds nothing.
 *
 * @package XSpeed
 */

namespace WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\format_items' ) ) {

	/**
	 * Print a list of rows in the format WP-CLI's --format takes: table,
	 * csv, json, yaml, count or ids.
	 *
	 * @param string          $format Output format.
	 * @param array|\Iterator $items  Rows, as arrays or objects (ids: scalars).
	 * @param string[]|string $fields Fields to show, as a list or a comma-separated string.
	 * @return void
	 */
	function format_items( $format, $items, $fields ) {
		$fields = is_string( $fields ) ? array_map( 'trim', explode( ',', $fields ) ) : array_values( (array) $fields );
		$items  = is_array( $items ) ? $items : iterator_to_array( $items, false );

		if ( 'count' === $format ) {
			\WP_CLI::log( (string) count( $items ) );
			return;
		}
		if ( 'ids' === $format ) {
			\WP_CLI::log( implode( ' ', array_map( 'strval', $items ) ) );
			return;
		}

		$rows = array();
		foreach ( $items as $item ) {
			$item = is_object( $item ) ? get_object_vars( $item ) : (array) $item;
			$row  = array();
			foreach ( $fields as $field ) {
				$row[ $field ] = $item[ $field ] ?? null;
			}
			$rows[] = $row;
		}

		switch ( $format ) {
			case 'json':
				\WP_CLI::log( (string) wp_json_encode( $rows ) );
				return;
			case 'csv':
				\WP_CLI::log( shim_csv_line( $fields ) );
				foreach ( $rows as $row ) {
					\WP_CLI::log( shim_csv_line( array_map( __NAMESPACE__ . '\\shim_cell', $row ) ) );
				}
				return;
			case 'yaml':
				\WP_CLI::log( '---' );
				foreach ( $rows as $row ) {
					$prefix = '- ';
					foreach ( $row as $field => $value ) {
						\WP_CLI::log( $prefix . $field . ': ' . shim_cell( $value ) );
						$prefix = '  ';
					}
				}
				return;
			default:
				if ( empty( $rows ) ) {
					return;
				}
				$widths = array();
				foreach ( $fields as $field ) {
					$widths[ $field ] = mb_strlen( (string) $field );
					foreach ( $rows as $row ) {
						$widths[ $field ] = max( $widths[ $field ], mb_strlen( shim_cell( $row[ $field ] ) ) );
					}
				}
				$rule = '+';
				foreach ( $widths as $width ) {
					$rule .= str_repeat( '-', $width + 2 ) . '+';
				}
				\WP_CLI::log( $rule );
				\WP_CLI::log( shim_table_line( array_combine( $fields, $fields ), $widths ) );
				\WP_CLI::log( $rule );
				foreach ( $rows as $row ) {
					\WP_CLI::log( shim_table_line( $row, $widths ) );
				}
				\WP_CLI::log( $rule );
		}
	}

	/**
	 * One value as text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	function shim_cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		return (string) wp_json_encode( $value );
	}

	/**
	 * One table line, each cell padded to its column.
	 *
	 * @param array $row    Values by field.
	 * @param int[] $widths Widths by field.
	 * @return string
	 */
	function shim_table_line( array $row, array $widths ) {
		$line = '|';
		foreach ( $widths as $field => $width ) {
			$cell  = shim_cell( $row[ $field ] ?? null );
			$line .= ' ' . $cell . str_repeat( ' ', $width - mb_strlen( $cell ) ) . ' |';
		}
		return $line;
	}

	/**
	 * One CSV line, quoted the way fputcsv() quotes.
	 *
	 * @param string[] $values Values.
	 * @return string
	 */
	function shim_csv_line( array $values ) {
		$out = array();
		foreach ( $values as $value ) {
			$value = (string) $value;
			$out[] = false !== strpbrk( $value, "\",\r\n" )
				? '"' . str_replace( '"', '""', $value ) . '"'
				: $value;
		}
		return implode( ',', $out );
	}
}
