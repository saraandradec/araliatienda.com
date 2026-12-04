<?php
/**
 * Datos permitidos para el corte del vinilo y la selección de piezas.
 *
 * @package Aralia
 */

namespace Aralia\Neceser;

defined( 'ABSPATH' ) || exit;

final class Validation {

	/**
	 * Valida sin transformar el texto que se va a cortar, salvo los espacios de los extremos.
	 *
	 * @param array<string,mixed> $input Selección de la clienta.
	 * @param string[]            $colors Colores configurados para el neceser.
	 * @param string[]            $sizes Tamaños disponibles.
	 * @param int                 $limit Máximo configurado de piezas.
	 * @return array{vinyl_text:string,vinyl_color:string,size:string,pieces:list<int>,no_return_ack:true}
	 * @throws \InvalidArgumentException Código de la regla incumplida.
	 */
	public static function selection( array $input, array $colors, array $sizes, int $limit ): array {
		$text = is_string( $input['vinyl_text'] ?? null ) ? trim( $input['vinyl_text'], ' ' ) : '';
		if ( ! preg_match( "/^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ0-9 .&'-]{1,14}$/uD", $text ) || str_contains( $text, '  ' ) ) {
			throw new \InvalidArgumentException( 'invalid_vinyl_text' );
		}
		$color = $input['vinyl_color'] ?? null;
		$size  = $input['size'] ?? null;
		if ( ! is_string( $color ) || ! in_array( $color, $colors, true ) ) {
			throw new \InvalidArgumentException( 'invalid_vinyl_color' );
		}
		if ( ! is_string( $size ) || ! in_array( $size, $sizes, true ) ) {
			throw new \InvalidArgumentException( 'invalid_neceser_size' );
		}
		$pieces = $input['pieces'] ?? array();
		if ( ! is_array( $pieces ) || ! array_is_list( $pieces ) || count( $pieces ) > min( 6, max( 0, $limit ) ) || array_filter( $pieces, static fn( $id ): bool => ! is_int( $id ) || $id < 1 ) ) {
			throw new \InvalidArgumentException( 'invalid_pieces' );
		}
		if ( true !== ( $input['no_return_ack'] ?? null ) ) {
			throw new \InvalidArgumentException( 'no_return_ack_required' );
		}
		return array(
			'vinyl_text'    => $text,
			'vinyl_color'   => $color,
			'size'          => $size,
			'pieces'        => $pieces,
			'no_return_ack' => true,
		);
	}
}
