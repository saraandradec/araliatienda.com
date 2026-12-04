<?php
/**
 * Reglas de personalización del Neceser Aralía.
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Neceser\Validation;
use PHPUnit\Framework\TestCase;

final class NeceserValidationTest extends TestCase {

	private const SELECTION = array(
		'vinyl_text'    => "Ána & O'Neil",
		'vinyl_color'   => 'dorado',
		'size'          => 'unico',
		'pieces'        => array( 11, 12 ),
		'no_return_ack' => true,
	);

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	public function test_exact_text_and_limits(): void {
		foreach ( array( self::SELECTION['vinyl_text'], str_repeat( 'Ñ', 14 ), 'Mía-2.' ) as $name ) {
			$input = array_replace( self::SELECTION, array( 'vinyl_text' => ' ' . $name . ' ', 'pieces' => range( 1, 6 ) ) );
			$output = Validation::selection( $input, array( 'dorado' ), array( 'unico' ), 6 );
			$this->assertSame( $name, $output['vinyl_text'] );
			$this->assertSame( range( 1, 6 ), $output['pieces'] );
		}
		$empty = array_replace( self::SELECTION, array( 'pieces' => array() ) );
		$this->assertSame( array(), Validation::selection( $empty, array( 'dorado' ), array( 'unico' ), 6 )['pieces'] );
	}

	/** @dataProvider invalid_selections */
	public function test_rejects_invalid_input( array $change, string $error, int $limit = 6 ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( $error );
		Validation::selection( array_replace( self::SELECTION, $change ), array( 'dorado' ), array( 'unico' ), $limit );
	}

	public static function invalid_selections(): array {
		return array(
			array( array( 'vinyl_text' => '   ' ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_text' => str_repeat( 'Á', 15 ) ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_text' => 'Valen💄' ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_text' => '<b>Ana</b>' ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_text' => 'Ana  María' ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_text' => "Ana\n" ), 'invalid_vinyl_text' ),
			array( array( 'vinyl_color' => 'otro' ), 'invalid_vinyl_color' ),
			array( array( 'size' => 'grande' ), 'invalid_neceser_size' ),
			array( array( 'pieces' => range( 1, 7 ) ), 'invalid_pieces', 9 ),
			array( array( 'pieces' => array( 1, 2, 3 ) ), 'invalid_pieces', 2 ),
			array( array( 'pieces' => array( -1 ) ), 'invalid_pieces' ),
			array( array( 'pieces' => array( 1 => 22 ) ), 'invalid_pieces' ),
			array( array( 'no_return_ack' => false ), 'no_return_ack_required' ),
			array( array( 'no_return_ack' => 'false' ), 'no_return_ack_required' ),
		);
	}
}
