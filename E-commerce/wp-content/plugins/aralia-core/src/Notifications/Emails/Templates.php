<?php
/**
 * Plantillas de marca de los correos del pago (T070, FR-062, FR-064, FR-084).
 *
 * @package Aralia
 */

namespace Aralia\Notifications\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Funciones puras: reciben datos ya listos y devuelven asunto, HTML y texto. Una sola acción principal por correo (FR-064), tono cálido y sobrio
 * sin signos de exclamación (FR-084). Todo valor dinámico se escapa aquí.
 */
final class Templates {

	public const KINDS = array( 'received', 'approved', 'declined', 'expired' );

	private const PLUM_DEEP = '#3A0F28';
	private const PLUM      = '#5D2044';
	private const CREAM     = '#F3F7EF';
	private const ROSE      = '#E2B4C4';

	/**
	 * Arma un correo.
	 *
	 * @param string               $kind Uno de KINDS.
	 * @param array<string,mixed>  $vars name, number, total, lines (lista de «pieza × cantidad»), cta_url.
	 * @return array{subject:string,html:string,text:string}|null Null si el tipo no existe o falta el enlace de la acción.
	 */
	public static function render( string $kind, array $vars ): ?array {
		$copy = self::copy( $kind, (string) ( $vars['number'] ?? '' ), (string) ( $vars['piece'] ?? '' ) );
		$url  = (string) ( $vars['cta_url'] ?? '' );
		if ( null === $copy || '' === $url || 0 !== strpos( $url, 'http' ) ) {
			return null;
		}
		$name  = trim( (string) ( $vars['name'] ?? '' ) );
		$hello = '' !== $name ? 'Hola, ' . $name . '.' : 'Hola.';
		$lines = array_values( array_filter( array_map( 'strval', (array) ( $vars['lines'] ?? array() ) ), static fn( $l ) => '' !== trim( $l ) ) );
		$total = (string) ( $vars['total'] ?? '' );

		$list_html = '';
		foreach ( $lines as $line ) {
			$list_html .= '<li style="margin:0 0 4px">' . esc_html( $line ) . '</li>';
		}
		$html = '<!doctype html><html lang="es"><body style="margin:0;background:' . self::CREAM . ';font-family:Georgia,\'Times New Roman\',serif;color:' . self::PLUM_DEEP . '">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" width="100%" style="max-width:560px;background:#ffffff" cellpadding="0" cellspacing="0">'
			. '<tr><td style="background:' . self::PLUM_DEEP . ';color:' . self::CREAM . ';padding:20px 28px;font-size:22px;letter-spacing:1px">Aralía Beauty Store</td></tr>'
			. '<tr><td style="padding:28px">'
			. '<h1 style="margin:0 0 14px;font-size:24px;font-weight:normal;color:' . self::PLUM . '">' . esc_html( $copy['title'] ) . '</h1>'
			. '<p style="margin:0 0 14px;font-size:16px;line-height:1.5">' . esc_html( $hello ) . ' ' . esc_html( $copy['body'] ) . '</p>'
			. ( '' !== $list_html ? '<ul style="margin:0 0 14px;padding-left:18px;font-size:15px">' . $list_html . '</ul>' : '' )
			. ( '' !== $total ? '<p style="margin:0 0 20px;font-size:15px">Total: ' . esc_html( $total ) . '</p>' : '' )
			. '<p style="margin:0 0 8px"><a href="' . esc_url( $url ) . '" style="display:inline-block;background:' . self::PLUM . ';color:#ffffff;text-decoration:none;padding:12px 24px;font-size:16px">' . esc_html( $copy['cta'] ) . '</a></p>'
			. '</td></tr>'
			. '<tr><td style="background:' . self::ROSE . ';padding:14px 28px;font-size:13px">Esta será tu tienda favorita. Todo tu maquillaje, en un solo lugar.</td></tr>'
			. '</table></td></tr></table></body></html>';

		$text = $copy['title'] . "\n\n" . $hello . ' ' . $copy['body'] . "\n"
			. ( array() !== $lines ? "\n- " . implode( "\n- ", $lines ) . "\n" : '' )
			. ( '' !== $total ? "\nTotal: " . $total . "\n" : '' )
			. "\n" . $copy['cta'] . ': ' . $url . "\n\nEsta será tu tienda favorita. Todo tu maquillaje, en un solo lugar.\n";

		return array(
			'subject' => $copy['subject'],
			'html'    => $html,
			'text'    => $text,
		);
	}

	/**
	 * Texto de cada correo.
	 *
	 * @param string $kind   Tipo.
	 * @param string $number Número del pedido.
	 * @param string $piece  Nombre de la pieza (solo `stock_alert_confirm`).
	 * @return array{subject:string,title:string,body:string,cta:string}|null
	 */
	private static function copy( string $kind, string $number, string $piece = '' ): ?array {
		$n = '' !== $number ? ' #' . $number : '';
		switch ( $kind ) {
			case 'stock_alert_confirm':
				return array(
					'subject' => 'Confirma tu aviso',
					'title'   => 'Confirma tu aviso',
					'body'    => '' !== $piece ? 'Para avisarte cuando «' . $piece . '» vuelva, confirma tu correo. Si no fuiste tú, ignora este mensaje y no pasará nada.' : 'Confirma tu correo para que te avisemos cuando la pieza vuelva. Si no fuiste tú, ignora este mensaje.',
					'cta'     => 'Confirmar mi aviso',
				);
			case 'received':
				return array(
					'subject' => 'Recibimos tu pedido' . $n,
					'title'   => 'Recibimos tu pedido',
					'body'    => 'Tus piezas quedan reservadas por 30 minutos mientras confirmas el pago.',
					'cta'     => 'Completar el pago',
				);
			case 'approved':
				return array(
					'subject' => 'Tu pago fue aprobado' . $n,
					'title'   => 'Tu pago fue aprobado',
					'body'    => 'Ya estamos preparando tu pedido. Te escribiremos cuando esté empacado.',
					'cta'     => 'Ver mi pedido',
				);
			case 'declined':
				return array(
					'subject' => 'No pudimos procesar tu pago' . $n,
					'title'   => 'No pudimos procesar tu pago',
					'body'    => 'Tu pedido sigue reservado un poco más. Puedes intentarlo de nuevo con otro medio de pago.',
					'cta'     => 'Intentar con otro medio',
				);
			case 'expired':
				return array(
					'subject' => 'Tu reserva venció' . $n,
					'title'   => 'Tu reserva venció',
					'body'    => 'Liberamos las piezas porque no recibimos el pago a tiempo. Puedes devolverlas a tu carrito y retomar tu compra.',
					'cta'     => 'Volver a mi carrito',
				);
		}
		return null;
	}
}
