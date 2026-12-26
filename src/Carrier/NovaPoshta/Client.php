<?php
/**
 * HTTP client of the Nova Poshta API 2.0.
 *
 * @package Parcelpoint
 */

declare( strict_types=1 );

namespace Parcelpoint\Carrier\NovaPoshta;

use Parcelpoint\Carrier\Rejected;
use Parcelpoint\Carrier\Unavailable;
use Parcelpoint\Carrier\Uncertain;
use Parcelpoint\Domain\Scrubber;
use Parcelpoint\Logger;

/**
 * Sends requests and sorts everything that can go wrong into the three kinds of CarrierException.
 */
final class Client {

	public const API_URL   = 'https://api.novaposhta.ua/v2.0/json/';
	public const PRINT_URL = 'https://my.novaposhta.ua/orders/';

	/**
	 * Failures of cURL that happen before anything is sent: no proxy, no DNS, connection refused.
	 */
	private const NOT_SENT = array( 5, 6, 7 );

	/**
	 * Constructor.
	 *
	 * @param string $api_key   API key.
	 * @param string $api_url   Address of the API.
	 * @param string $print_url Address of the label files.
	 * @param Logger $logger    Logger.
	 */
	public function __construct(
		private readonly string $api_key,
		private readonly string $api_url,
		private readonly string $print_url,
		private readonly Logger $logger,
	) {}

	/**
	 * Whether there is a key.
	 */
	public function has_key(): bool {
		return '' !== $this->api_key;
	}

	/**
	 * Calls a method that needs the key.
	 *
	 * @param string               $model      Model name.
	 * @param string               $method     Method name.
	 * @param array<string, mixed> $properties Properties.
	 * @param int                  $timeout    Seconds to wait.
	 *
	 * @throws Rejected When there is no key, or the carrier refuses.
	 */
	public function call( string $model, string $method, array $properties, int $timeout = 20 ): Response {
		if ( ! $this->has_key() ) {
			throw new Rejected( __( 'The API key is missing.', 'parcelpoint' ) );
		}

		// A redirect would carry the key and the personal data to another address.
		return $this->send( $this->api_key, $model, $method, $properties, $timeout, 0 );
	}

	/**
	 * Calls a public method of the directory. It works without a key, so none is sent: the carrier may answer with a
	 * redirect to a cached file.
	 *
	 * @param string               $method     Method name.
	 * @param array<string, mixed> $properties Properties.
	 */
	public function directory( string $method, array $properties ): Response {
		return $this->send( '', 'AddressGeneral', $method, $properties, 30, 3 );
	}

	/**
	 * Downloads a label. The carrier wants the key in the address, which is why the shop fetches the file itself and
	 * never shows this address to a browser.
	 *
	 * @param string $ref Label identifier.
	 *
	 * @throws Rejected When there is no key, or no PDF comes back.
	 */
	public function pdf( string $ref ): string {
		if ( ! $this->has_key() ) {
			throw new Rejected( __( 'The API key is missing.', 'parcelpoint' ) );
		}

		$url  = $this->print_url . 'printMarking100x100/orders[]/' . rawurlencode( $ref ) . '/type/pdf/apiKey/' . rawurlencode( $this->api_key );
		$body = $this->body( wp_remote_get( $url, $this->options( 20, 0 ) ), 'printMarking100x100', microtime( true ) );

		if ( ! str_starts_with( $body, '%PDF-' ) ) {
			throw new Rejected( __( 'The carrier did not return a PDF file.', 'parcelpoint' ) );
		}

		return $body;
	}

	/**
	 * Sends a request and reads the envelope.
	 *
	 * @param string               $key        API key or an empty string.
	 * @param string               $model      Model name.
	 * @param string               $method     Method name.
	 * @param array<string, mixed> $properties Properties.
	 * @param int                  $timeout    Seconds to wait.
	 * @param int                  $redirects  Redirects to follow.
	 *
	 * @throws Rejected    When the carrier refuses.
	 * @throws Unavailable When the carrier wants fewer requests.
	 * @throws Uncertain   When the answer makes no sense.
	 */
	private function send( string $key, string $model, string $method, array $properties, int $timeout, int $redirects ): Response {
		$started = microtime( true );
		$body    = $this->body(
			wp_remote_post(
				$this->api_url,
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => (string) wp_json_encode(
						array(
							'apiKey'           => $key,
							'modelName'        => $model,
							'calledMethod'     => $method,
							'methodProperties' => (object) $properties,
						)
					),
				) + $this->options( $timeout, $redirects )
			),
			$method,
			$started
		);

		$answer = json_decode( $body, true );

		if ( ! is_array( $answer ) || ! isset( $answer['success'] ) ) {
			$this->logger->error( $method, 'The answer is not valid.', $started );
			throw new Uncertain( __( 'The carrier sent an answer that cannot be read.', 'parcelpoint' ) );
		}

		if ( true === $answer['success'] ) {
			$this->logger->debug( $method, $started );
			$total = is_array( $answer['info'] ?? null ) ? ( $answer['info']['totalCount'] ?? null ) : null;

			return new Response(
				array_values( array_filter( (array) ( $answer['data'] ?? array() ), 'is_array' ) ),
				is_numeric( $total ) ? (int) $total : null
			);
		}

		$codes   = self::strings( $answer['errorCodes'] ?? array() );
		$message = Scrubber::clean( implode( ' ', self::strings( $answer['errors'] ?? array() ) ), $this->api_key );
		$this->logger->error( $method, implode( ',', $codes ) . ' ' . $message, $started );

		if ( 1 === preg_match( '/too? many requests/i', $message ) ) {
			throw new Unavailable( $message, $codes );
		}

		throw new Rejected( '' === $message ? __( 'The carrier refused without giving a reason.', 'parcelpoint' ) : $message, $codes );
	}

	/**
	 * Body of a successful answer.
	 *
	 * @param array<string, mixed>|\WP_Error $response Result of the WordPress HTTP API.
	 * @param string                         $method   Method name for the log.
	 * @param float                          $started  Start time.
	 *
	 * @throws Rejected    On a 4xx other than 408.
	 * @throws Unavailable When the request was not sent, or on a 429.
	 * @throws Uncertain   In all other cases.
	 */
	private function body( array|\WP_Error $response, string $method, float $started ): string {
		if ( is_wp_error( $response ) ) {
			$message = Scrubber::clean( $response->get_error_message(), $this->api_key );
			$this->logger->error( $method, $message, $started );

			if ( self::was_not_sent( $response ) ) {
				throw new Unavailable( __( 'The carrier cannot be reached.', 'parcelpoint' ) );
			}

			throw new Uncertain( __( 'The carrier did not answer in time.', 'parcelpoint' ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 200 === $status ) {
			return wp_remote_retrieve_body( $response );
		}

		$this->logger->error( $method, "HTTP $status", $started );
		/* translators: %d: HTTP status code. */
		$message = sprintf( __( 'The carrier answered with HTTP status %d.', 'parcelpoint' ), $status );

		throw match ( true ) {
			429 === $status                  => new Unavailable( $message ),
			// 408 comes from a proxy that gave up waiting.
			$status >= 400 && $status < 500 && 408 !== $status => new Rejected( $message ),
			default                          => new Uncertain( $message ),
		};
	}

	/**
	 * Whether it is certain that the request never left. When in doubt, no.
	 *
	 * @param \WP_Error $error Error of the WordPress HTTP API.
	 */
	private static function was_not_sent( \WP_Error $error ): bool {
		if ( in_array( $error->get_error_code(), array( 'http_request_not_executed', 'http_failure' ), true ) ) {
			return true;
		}

		return 1 === preg_match( '/^cURL error (\d+):/', $error->get_error_message(), $match ) && in_array( (int) $match[1], self::NOT_SENT, true );
	}

	/**
	 * Options for the WordPress HTTP API.
	 *
	 * @param int $timeout   Seconds to wait.
	 * @param int $redirects Redirects to follow.
	 *
	 * @return array{timeout: int, redirection: int, reject_unsafe_urls: bool}
	 */
	private function options( int $timeout, int $redirects ): array {
		return array(
			'timeout'            => $timeout,
			'redirection'        => $redirects,
			// The stand-in for tests runs on this computer, which WordPress would refuse.
			'reject_unsafe_urls' => self::API_URL === $this->api_url,
		);
	}

	/**
	 * Texts from a part of the answer that should be a list of them.
	 *
	 * @param mixed $value Part of the answer.
	 *
	 * @return list<string>
	 */
	private static function strings( mixed $value ): array {
		return array_map( 'strval', array_values( array_filter( (array) $value, 'is_scalar' ) ) );
	}
}
