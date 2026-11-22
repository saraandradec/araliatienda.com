<?php
/**
 * Regla del tono: solo lo piden las piezas que dependen de él (T079, FR-019, SC-003).
 *
 * @package Aralia
 */

namespace Aralia\Tests\Unit;

use Aralia\Tone\ToneRules;
use PHPUnit\Framework\TestCase;

final class ToneRulesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
	}

	public function test_a_piece_that_depends_on_tone_needs_one(): void {
		$this->assertSame(
			ToneRules::REQUIRED,
			ToneRules::evaluate(
				array(
					'tone_dependent' => true,
					'has_tone'       => false,
				)
			)
		);
		$this->assertSame(
			ToneRules::OK,
			ToneRules::evaluate(
				array(
					'tone_dependent' => true,
					'has_tone'       => true,
				)
			)
		);
	}

	public function test_a_piece_that_does_not_depend_on_tone_never_asks_for_it(): void {
		$this->assertSame(
			ToneRules::OK,
			ToneRules::evaluate(
				array(
					'tone_dependent' => false,
					'has_tone'       => false,
				)
			),
			'Labios, Ojos y Pestañas nunca piden tono'
		);
		$this->assertSame(
			ToneRules::OK,
			ToneRules::evaluate(
				array(
					'tone_dependent' => false,
					'has_tone'       => true,
				)
			)
		);
	}

	public function test_missing_facts_do_not_block_a_normal_piece_but_do_block_a_tone_piece(): void {
		$this->assertSame( ToneRules::OK, ToneRules::evaluate( array( 'tone_dependent' => false ) ) );
		$this->assertSame( ToneRules::REQUIRED, ToneRules::evaluate( array( 'tone_dependent' => true ) ), 'Sin dato de tono, una pieza de tono no pasa' );
	}
}
